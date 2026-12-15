<?php

declare(strict_types=1);

namespace Semitexa\Storage\Driver;

use Semitexa\Core\Environment;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Storage\Contract\StorageObjectStoreInterface;
use Semitexa\Storage\Exception\StorageException;
use Semitexa\Storage\Value\StoredObjectDescriptor;
use Semitexa\Storage\Value\StoredObjectMetadata;
use Semitexa\Core\Http\Client\CurlHttpClient;
use Semitexa\Core\Http\Client\HttpCallOptions;
use Semitexa\Core\Http\Client\HttpClientInterface;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\RetryPolicy;
use Semitexa\Core\Http\Exception\HttpTransportException;

class S3Driver implements StorageObjectStoreInterface
{
    private readonly string $bucket;
    private readonly string $region;
    private readonly string $endpoint;
    private readonly string $key;
    private readonly string $secret;
    private readonly bool $pathStyle;
    private readonly HttpClientInterface $http;

    /** The bucket answered once: a HEAD 404 after that is a missing object. */
    private bool $bucketSeen = false;

    public function __construct(
        ?string $bucket = null,
        ?string $region = null,
        ?string $endpoint = null,
        ?string $key = null,
        #[\SensitiveParameter] ?string $secret = null,
        ?HttpClientInterface $http = null,
        ?bool $pathStyle = null,
    ) {
        $this->http = $http ?? new CurlHttpClient();
        $this->bucket = $bucket ?? Environment::getEnvValue('STORAGE_S3_BUCKET', '');
        $this->region = $region ?? Environment::getEnvValue('STORAGE_S3_REGION', 'us-east-1');
        $this->endpoint = $endpoint ?? Environment::getEnvValue('STORAGE_S3_ENDPOINT', "https://s3.{$this->region}.amazonaws.com");
        $this->key = $key ?? Environment::getEnvValue('STORAGE_S3_KEY', '');
        $this->secret = $secret ?? Environment::getEnvValue('STORAGE_S3_SECRET', '');
        $this->pathStyle = $pathStyle ?? self::pathStyleFor($this->endpoint, $this->bucket);

        // Unset, the driver built anyway: url() gave '…amazonaws.com//key',
        // and every request was refused with a 403 that read as "no such
        // file" under STORAGE_S3_MISSING_IS_FORBIDDEN=1.
        $missing = [];
        $settings = ['bucket' => [$bucket, $this->bucket], 'key' => [$key, $this->key], 'secret' => [$secret, $this->secret]];
        foreach ($settings as $name => [$given, $resolved]) {
            if (trim($resolved) === '') {
                $missing[] = $given === null ? self::ENV[$name] : "the {$name} argument";
            }
        }
        if ($missing !== []) {
            throw StorageException::s3NotConfigured($missing);
        }
    }

    /** The variable each required setting is read from when no argument is given. */
    private const ENV = ['bucket' => 'STORAGE_S3_BUCKET', 'key' => 'STORAGE_S3_KEY', 'secret' => 'STORAGE_S3_SECRET'];

    /**
     * The STORAGE_S3_* variables a driver built from the environment needs and
     * finds empty; what the doctor reports. Never their values.
     *
     * @return list<string>
     */
    public static function missingEnvironment(): array
    {
        $missing = [];
        foreach (self::ENV as $variable) {
            if (trim((string) Environment::getEnvValue($variable, '')) === '') {
                $missing[] = $variable;
            }
        }

        return $missing;
    }

    /**
     * The bucket in the path (`host/bucket/key`) rather than the host name
     * (`bucket.host/key`). STORAGE_S3_PATH_STYLE=1 or 0 decides; unset, an
     * endpoint whose host cannot carry a bucket name in front of it — an IP
     * address, `localhost`, a one-word name such as a compose service — is
     * path style: a self-hosted store there has no bucket DNS, and every
     * request failed to resolve `bucket.minio`. So is a bucket name with a dot
     * (`assets.example.com`), as the AWS SDKs do: as a host name it is one
     * level too deep for `*.s3.<region>.amazonaws.com`, and TLS refused it.
     */
    /**
     * The whole transfer, which is all the limit curl and its coroutine hook
     * share (neither can say "stalled" apart from "slow"): 30 s cut a healthy
     * download of a large object off mid-way. An upload or a download has
     * STORAGE_S3_TRANSFER_TIMEOUT (600 s), an upload more as its body is
     * larger (at 128 KiB/s); a HEAD or DELETE has 30 s. A server that stalls
     * mid-transfer holds the call that long.
     */
    private static function timeoutFor(string $method, int $bodyBytes): float
    {
        if (!in_array($method, ['GET', 'PUT'], true)) {
            return 30.0;
        }
        $configured = (int) Environment::getEnvValue('STORAGE_S3_TRANSFER_TIMEOUT', '600');
        $transfer = max(30, $configured > 0 ? $configured : 600);

        return (float) max($transfer, intdiv($bodyBytes, 131_072));
    }

    private static function pathStyleFor(string $endpoint, string $bucket = ''): bool
    {
        $flag = strtolower(trim((string) Environment::getEnvValue('STORAGE_S3_PATH_STYLE', '')));
        if ($flag !== '') {
            return in_array($flag, ['1', 'true', 'yes', 'on'], true);
        }
        $host = trim((string) parse_url($endpoint, PHP_URL_HOST), '[]');

        return $host === 'localhost' || !str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false
            || str_contains($bucket, '.');
    }

    public function put(string $path, string $contents, string $mimeType): void
    {
        $response = $this->request('PUT', $path, $contents, [
            // Empty, the hook sends application/x-www-form-urlencoded in its
            // place, and the signature (made over '') no longer matched.
            'Content-Type' => trim($mimeType) !== '' ? $mimeType : 'application/octet-stream',
        ]);
        $status = $response['status'];
        // Any non-2xx (403 AccessDenied, 500, SignatureDoesNotMatch, or a 0
        // synthesised from a transport failure) means the object never landed.
        // The old code discarded this status and returned as if the put
        // succeeded — silent data loss.
        if ($status < HttpStatus::Ok->value || $status >= HttpStatus::MultipleChoices->value) {
            throw StorageException::writeFailed($path, "S3 PUT returned HTTP {$status}");
        }
    }

    public function get(string $path): ?string
    {
        $response = $this->request('GET', $path);
        return $this->isPresent($response['status'], 'GET', $path, $response['body']) ? $response['body'] : null;
    }

    public function delete(string $path): bool
    {
        // S3 answers 204 whether or not the object was there, so the DELETE
        // alone cannot say whether this call removed something; it reported
        // true for a missing key where LocalDriver says false. Asked first, so
        // the answer means one thing across drivers (two calls race as any
        // check-then-act does; the object is gone either way).
        // Only a definite 404 skips the DELETE: a 403 read as missing under
        // STORAGE_S3_MISSING_IS_FORBIDDEN may hide an object that is there.
        $head = $this->request('HEAD', $path)['status'];
        if ($head === HttpStatus::NotFound->value) {
            $this->assertBucketAfterHeadMiss();

            return false;
        }
        // An object that answered says the bucket is there, whatever the DELETE answers.
        if ($head >= HttpStatus::Ok->value && $head < HttpStatus::MultipleChoices->value) {
            $this->bucketSeen = true;
        }
        $response = $this->request('DELETE', $path);

        return $this->isPresent($response['status'], 'DELETE', $path);
    }

    public function exists(string $path): bool
    {
        $response = $this->request('HEAD', $path);
        return $this->isPresent($response['status'], 'HEAD', $path);
    }

    /**
     * What a response status means for an object: present, absent, or neither.
     *
     * Only 404 is absence by default. A 403, a 429 and a 5xx are the store
     * telling us it could not answer, and reporting those as "not found" is how
     * an outage or a revoked credential comes to look like a deleted file — the
     * caller stops retrying and goes looking for who removed the object.
     *
     * EXCEPT that S3 answers 403 for a MISSING key when the principal has no
     * `s3:ListBucket` — the common object-level-only policy — so on such a
     * bucket the two are genuinely indistinguishable from the status alone, and
     * strictness turns every ordinary miss into an exception. Deployments in
     * that shape set STORAGE_S3_MISSING_IS_FORBIDDEN=1 and get the old,
     * lenient reading of 403 back. It is opt-in rather than the default because
     * the alternative is silence about real failures; the exception message
     * names the flag so nobody has to find this comment first.
     *
     * That escape applies to GET and HEAD alone. DeleteObject answers 204 for a
     * key that was never there, so nothing about a DELETE 403 is ambiguous.
     */
    private function isPresent(int $status, string $method, string $path, string $body = ''): bool
    {
        if ($status >= HttpStatus::Ok->value && $status < HttpStatus::MultipleChoices->value) {
            $this->bucketSeen = true;

            return true;
        }

        if ($status === HttpStatus::NotFound->value) {
            // A 404 for the bucket is not a missing object: with a wrong
            // STORAGE_S3_BUCKET every key read as absent. A GET's body says
            // which; a HEAD has none, so the bucket is asked once.
            if (preg_match('#<Code>NoSuchBucket</Code>#', $body) === 1) {
                throw StorageException::s3BucketMissing($this->bucket);
            }
            if ($method === 'HEAD') {
                $this->assertBucketAfterHeadMiss();
            }

            return false;
        }

        // READS only. DeleteObject answers 204 for a key that is not there, so
        // a 403 on DELETE is a genuine authorization failure and never the
        // ListBucket ambiguity — routing it through this branch would hide a
        // revoked delete permission as an ordinary absent object.
        if ($status === HttpStatus::Forbidden->value
            && in_array($method, ['GET', 'HEAD'], true)
            && self::forbiddenMeansMissing()
        ) {
            return false;
        }

        throw StorageException::requestFailed('S3', $method, $path, $status, self::hintFor($status));
    }

    /**
     * A failed GET's body, which the client may have written to the stream
     * as it would an object's.
     *
     * @param array{status: int, body: string, headers: array<string, string>} $response
     * @param resource $stream
     */
    private function errorBody(array $response, $stream): string
    {
        if ($response['status'] < HttpStatus::MultipleChoices->value || $response['body'] !== '') {
            return $response['body'];
        }
        rewind($stream);

        return (string) stream_get_contents($stream, 4096);
    }

    /** A HEAD 404 has no body: whether the bucket is there, asked once per driver until it answers. */
    private function assertBucketAfterHeadMiss(): void
    {
        if ($this->bucketSeen) {
            return;
        }
        $status = $this->bucketStatus();
        if ($status === HttpStatus::NotFound->value) {
            throw StorageException::s3BucketMissing($this->bucket);
        }
        // Only an answer about the bucket ends the probing: a 429, a 5xx or a
        // redirect says nothing, and the next HEAD miss asks again.
        if (($status >= HttpStatus::Ok->value && $status < HttpStatus::MultipleChoices->value)
            || $status === HttpStatus::Forbidden->value
        ) {
            $this->bucketSeen = true;
        }
    }

    /** HEAD on the bucket itself: 200 when it is there and readable, 404 when it is not, 403 when these credentials may not. */
    public function bucketStatus(): int
    {
        try {
            return $this->request('HEAD', '')['status'];
        } catch (StorageException $e) {
            // Its key is '': say it was the bucket that was asked.
            throw new StorageException("The S3 bucket '{$this->bucket}' could not be asked whether it exists: {$e->getMessage()}", 0, $e);
        }
    }

    private static function forbiddenMeansMissing(): bool
    {
        $flag = Environment::getEnvValue('STORAGE_S3_MISSING_IS_FORBIDDEN', '');

        return is_string($flag) && in_array(strtolower(trim($flag)), ['1', 'true', 'yes', 'on'], true);
    }

    private static function hintFor(int $status): ?string
    {
        return $status === HttpStatus::Forbidden->value
            ? 'a bucket policy without s3:ListBucket answers 403 for a missing key too; '
                . 'set STORAGE_S3_MISSING_IS_FORBIDDEN=1 to read 403 as absent'
            : null;
    }

    public function url(string $path): string
    {
        return rtrim($this->endpoint, '/') . '/' . $this->bucket . self::encodeObjectPath($path);
    }

    /**
     * Percent-encode an object key for use as a URL path / SigV4 canonical URI.
     *
     * AWS SigV4 requires each path SEGMENT to be URI-encoded per RFC 3986
     * (unreserved chars A-Za-z0-9-_.~ left alone, everything else escaped),
     * while the '/' segment separators themselves stay literal. rawurlencode()
     * matches that RFC 3986 unreserved set exactly, so it is applied per
     * segment rather than to the whole path (which would also escape '/').
     *
     * Without this, a key containing a space or non-ASCII character produced
     * an unescaped URL that curl rejected ("Malformed input") and a public
     * url() link that browsers/clients could not fetch. S3 does NOT
     * double-encode the path for the canonical request (that only applies to
     * the canonical query string), so this single encoding is reused as-is
     * for the request URL, the SigV4 canonical URI, and url() — keeping the
     * signature and the actual request path in agreement.
     */
    private static function encodeObjectPath(string $path): string
    {
        $normalized = '/' . ltrim($path, '/');
        // libcurl folds `a/../b` before sending and the hook does not: one
        // key signed one path and sent another (403 in the CLI only).
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new StorageException("An object key may not hold a '.' or '..' segment: '{$path}'.");
            }
        }

        return implode('/', array_map(
            static fn (string $segment): string => rawurlencode($segment),
            explode('/', $normalized),
        ));
    }

    public function stat(string $path): ?StoredObjectMetadata
    {
        $response = $this->requestWithHeaders('HEAD', $path);
        if (!$this->isPresent($response['status'], 'HEAD', $path)) {
            return null;
        }

        $headers = $response['headers'];

        $lastModified = isset($headers['last-modified'])
            ? \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $headers['last-modified']) ?: null
            : null;

        return new StoredObjectMetadata(
            path: $path,
            exists: true,
            size: isset($headers['content-length']) ? (int) $headers['content-length'] : null,
            mimeType: $headers['content-type'] ?? null,
            lastModifiedAt: $lastModified,
            etag: isset($headers['etag']) ? trim($headers['etag'], '"') : null,
        );
    }

    /**
     * @return resource|null
     */
    public function readStream(string $path)
    {
        // Written as it arrives into a temp stream, which spills to disk past
        // 2 MiB: an object used to be read whole into a string first.
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw StorageException::transportFailed('GET', $path, 'no temp stream to read into');
        }
        try {
            $response = $this->requestWithHeaders('GET', $path, '', [], $stream);
            if (!$this->isPresent($response['status'], 'GET', $path, $this->errorBody($response, $stream))) {
                fclose($stream);

                return null;
            }
            // A body cut short on its way to the stream must not read as the
            // object: the store said how long it is.
            $length = $response['headers']['content-length'] ?? null;
            if ($length !== null && ctype_digit($length) && (int) $length !== ftell($stream)) {
                throw StorageException::transportFailed('GET', $path, sprintf('%d of %s bytes arrived', (int) ftell($stream), $length));
            }
        } catch (\Throwable $e) {
            fclose($stream);
            throw $e;
        }

        rewind($stream);

        return $stream;
    }

    public function describe(string $path): ?StoredObjectDescriptor
    {
        $metadata = $this->stat($path);
        if ($metadata === null) {
            return null;
        }

        return new StoredObjectDescriptor(
            driver: 's3',
            path: $path,
            url: $this->url($path),
            size: $metadata->size,
            mimeType: $metadata->mimeType,
            etag: $metadata->etag,
        );
    }

    /**
     * @param array<string, string> $extraHeaders
     * @return array{status: int, body: string}
     */
    private function request(string $method, string $path, string $body = '', array $extraHeaders = []): array
    {
        $result = $this->requestWithHeaders($method, $path, $body, $extraHeaders);
        return ['status' => $result['status'], 'body' => $result['body']];
    }

    /**
     * @param array<string, string> $extraHeaders
     * @param resource|null $sink a successful response's body is written here, not returned
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    protected function requestWithHeaders(string $method, string $path, string $body = '', array $extraHeaders = [], $sink = null): array
    {
        // Encoded once and reused for the request URL below AND the canonical
        // request's URI (see encodeObjectPath()) so the signature matches what
        // is actually sent.
        $key = $path;
        $path = self::encodeObjectPath($path);
        $host = parse_url($this->endpoint, PHP_URL_HOST);
        $scheme = parse_url($this->endpoint, PHP_URL_SCHEME) ?: 'https';
        $port = parse_url($this->endpoint, PHP_URL_PORT);

        if ($this->pathStyle) {
            $path = '/' . rawurlencode($this->bucket) . $path;
            $hostHeader = (string) $host;
        } else {
            $hostHeader = $this->bucket . '.' . $host;
        }
        // An endpoint behind a path (https://gateway/s3) lost it here while
        // url() kept it: every request went to the gateway's root. It is part
        // of the URI that is signed too.
        $path = rtrim((string) parse_url($this->endpoint, PHP_URL_PATH), '/') . $path;
        // Only the scheme's own default port goes unsaid: http://host:443
        // used to be sent to port 80.
        if ($port && $port !== ($scheme === 'http' ? 80 : 443)) {
            $hostHeader .= ':' . $port;
        }

        // One clock read: two could straddle midnight UTC and sign with
        // a date that is not the timestamp's.
        $now = time();
        $datetime = gmdate('Ymd\THis\Z', $now);
        $date = gmdate('Ymd', $now);
        $payloadHash = hash('sha256', $body);

        $headers = array_merge([
            'Host' => $hostHeader,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $datetime,
        ], $extraHeaders);

        if ($body !== '' && isset($extraHeaders['Content-Type'])) {
            $headers['Content-Type'] = $extraHeaders['Content-Type'];
        }

        // Canonical request
        ksort($headers);
        $signedHeaderKeys = [];
        $canonicalHeaders = '';
        foreach ($headers as $k => $v) {
            $lk = strtolower($k);
            $signedHeaderKeys[] = $lk;
            // SigV4 folds inner runs of spaces too, as S3 reads the header.
            $canonicalHeaders .= $lk . ':' . (string) preg_replace('/ {2,}/', ' ', trim($v)) . "\n";
        }
        $signedHeaders = implode(';', $signedHeaderKeys);

        $canonicalRequest = implode("\n", [
            $method,
            $path,
            '', // query string
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $scope = "{$date}/{$this->region}/s3/aws4_request";
        $stringToSign = "AWS4-HMAC-SHA256\n{$datetime}\n{$scope}\n" . hash('sha256', $canonicalRequest);

        $signingKey = hash_hmac('sha256', 'aws4_request',
            hash_hmac('sha256', 's3',
                hash_hmac('sha256', $this->region,
                    hash_hmac('sha256', $date, 'AWS4' . $this->secret, true),
                    true),
                true),
            true);

        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        $headers['Authorization'] = "AWS4-HMAC-SHA256 Credential={$this->key}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $url = $scheme . '://' . $hostHeader . $path;

        $curlHeaders = [];
        foreach ($headers as $k => $v) {
            $curlHeaders[] = "{$k}: {$v}";
        }

        $responseHeaders = [];
        $transport = $sink === null
            ? $this->executeHttp($url, $method, $curlHeaders, $body, $responseHeaders)
            : $this->executeHttpInto($url, $method, $curlHeaders, $sink, $responseHeaders);

        // A transport failure (DNS, TLS, connection refused, timeout) comes
        // back as body false and status 0. Surfacing it is essential: on a
        // read it is otherwise indistinguishable from a legitimate 404, and on
        // a write it silently drops the object. A real HTTP status (incl. 404)
        // is NOT a transport failure and flows through untouched.
        if ($transport['body'] === false || $transport['errno'] !== 0) {
            throw StorageException::transportFailed(
                $method,
                $key,
                $transport['error'] !== '' ? $transport['error'] : "curl error {$transport['errno']}",
            );
        }

        return [
            'status' => $transport['status'],
            'body' => is_string($transport['body']) ? $transport['body'] : '',
            'headers' => $responseHeaders,
        ];
    }

    /**
     * The raw HTTP exchange, isolated so the signed-request assembly above stays
     * transport-agnostic and testable. Populates $responseHeaders by reference.
     *
     * @param list<string>                $curlHeaders
     * @param array<string, string>       $responseHeaders
     * @return array{body: string|false, errno: int, error: string, status: int}
     */
    protected function executeHttp(string $url, string $method, array $curlHeaders, string $body, array &$responseHeaders): array
    {
        return $this->exchange($url, $method, $curlHeaders, $body, $responseHeaders, null);
    }

    /**
     * executeHttp() for a body read as it arrives: a successful response's
     * body is written to $sink and 'body' is empty; an error's body comes
     * back as usual.
     *
     * @param list<string>          $curlHeaders
     * @param resource              $sink
     * @param array<string, string> $responseHeaders
     * @return array{body: string|false, errno: int, error: string, status: int}
     */
    protected function executeHttpInto(string $url, string $method, array $curlHeaders, $sink, array &$responseHeaders): array
    {
        $short = false;
        $result = $this->exchange($url, $method, $curlHeaders, '', $responseHeaders, static function (string $chunk) use ($sink, &$short): void {
            if (!$short && fwrite($sink, $chunk) !== strlen($chunk)) {
                $short = true;
            }
        });
        if ($short) {
            // A full disk under the temp stream: the object would come back cut.
            return ['body' => false, 'errno' => -1, 'error' => 'the object could not be written to a temp stream', 'status' => 0];
        }

        return $result;
    }

    /**
     * @param list<string>                $curlHeaders
     * @param array<string, string>       $responseHeaders
     * @param (\Closure(string): void)|null $onChunk
     * @return array{body: string|false, errno: int, error: string, status: int}
     */
    private function exchange(string $url, string $method, array $curlHeaders, string $body, array &$responseHeaders, ?\Closure $onChunk): array
    {
        $headers = [];
        foreach ($curlHeaders as $line) {
            [$name, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
            $headers[$name] = [$value];
        }

        try {
            $request = new HttpRequest($method, $url, $headers, $body);
        } catch (\InvalidArgumentException $e) {
            // A header value with a line break (a client-supplied MIME type):
            // a storage failure for the caller, not an InvalidArgumentException.
            return ['body' => false, 'errno' => -1, 'error' => $e->getMessage(), 'status' => 0];
        }

        try {
            // A signed request stays valid for 15 minutes, so resending one is
            // safe; a repeated PUT writes the same object again. An object comes
            // back as stored: no size cap (the driver never had one) and no
            // inflating of an object kept with its own Content-Encoding. A
            // stream that has handed bytes on is not resent (the client's rule).
            $response = $this->http->send($request, new HttpCallOptions(
                timeout: self::timeoutFor($method, strlen($body)),
                maxResponseBytes: PHP_INT_MAX,
                decodeContent: false,
                retry: RetryPolicy::idempotent(2),
                onChunk: $onChunk,
            ));
        } catch (HttpTransportException $e) {
            return ['body' => false, 'errno' => -1, 'error' => $e->detail, 'status' => 0];
        }

        foreach ($response->headers as $name => $values) {
            // A name with no value (the response type allows one) says
            // nothing: reading its last value was an undefined-key warning.
            if ($values !== []) {
                $responseHeaders[$name] = $values[array_key_last($values)];
            }
        }

        return ['body' => $response->body, 'errno' => 0, 'error' => '', 'status' => $response->status];
    }
}
