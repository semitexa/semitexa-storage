<?php

declare(strict_types=1);

namespace Semitexa\Storage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\DoctorStatus;
use Semitexa\Storage\Application\Service\StorageDriverDoctorCheck;
use Semitexa\Storage\Driver\S3Driver;
use Semitexa\Storage\Exception\StorageException;

/**
 * A 404 for the bucket read as a missing object: with a wrong
 * STORAGE_S3_BUCKET every get() was null and every exists() false, and the
 * search went to who deleted the files (idea-s3-no-such-bucket-is-not-a-missing-object).
 */
final class S3DriverNoSuchBucketTest extends TestCase
{
    private const NO_SUCH_BUCKET = '<?xml version="1.0" encoding="UTF-8"?><Error><Code>NoSuchBucket</Code><Message>The specified bucket does not exist</Message><BucketName>media-prod</BucketName></Error>';

    private const NO_SUCH_KEY = '<?xml version="1.0" encoding="UTF-8"?><Error><Code>NoSuchKey</Code><Message>The specified key does not exist.</Message><Key>in/a.png</Key></Error>';

    #[Test]
    public function a_get_answered_no_such_bucket_throws_naming_the_bucket_and_the_setting(): void
    {
        $driver = new BucketAwareS3Driver(objectStatus: 404, objectBody: self::NO_SUCH_BUCKET, bucketStatus: 404);

        $message = self::refusal(static fn () => $driver->get('in/a.png'));

        self::assertStringContainsString("The S3 bucket 'media-prod' does not exist", $message);
        self::assertStringContainsString('STORAGE_S3_BUCKET', $message);
        self::assertStringNotContainsString('in/a.png', $message, 'the key is not the problem');
        self::assertStringNotContainsString('sekret', $message);
        self::assertStringNotContainsString('AKIAEXAMPLE', $message);
        self::assertSame(['GET in/a.png'], $driver->requests, 'the body said it: the bucket is not asked');
    }

    #[Test]
    public function a_stream_read_answered_no_such_bucket_throws(): void
    {
        $driver = new BucketAwareS3Driver(objectStatus: 404, objectBody: self::NO_SUCH_BUCKET, bucketStatus: 404);

        self::assertStringContainsString("The S3 bucket 'media-prod' does not exist", self::refusal(static fn () => $driver->readStream('in/a.png')));
    }

    #[Test]
    public function a_stream_read_whose_error_body_is_not_in_the_stream_throws_too(): void
    {
        // CurlHttpClient hands only a 2xx body to the stream; an error body comes back as the body.
        $driver = new BucketAwareS3Driver(objectStatus: 404, objectBody: self::NO_SUCH_BUCKET, bucketStatus: 404);
        $driver->errorBodyToSink = false;

        self::assertStringContainsString("The S3 bucket 'media-prod' does not exist", self::refusal(static fn () => $driver->readStream('in/a.png')));
    }

    #[Test]
    public function a_bucket_probe_that_says_nothing_is_asked_again_at_the_next_miss(): void
    {
        // A 503 says nothing about the bucket: the miss stands as before, and is not taken as proof.
        $driver = new BucketAwareS3Driver(objectStatus: 404, objectBody: '', bucketStatus: 503);
        self::assertFalse($driver->exists('in/a.png'));

        $driver->bucketStatus = 404;
        self::assertStringContainsString("The S3 bucket 'media-prod' does not exist", self::refusal(static fn () => $driver->exists('in/b.png')));
        self::assertSame(['HEAD in/a.png', 'HEAD bucket', 'HEAD in/b.png', 'HEAD bucket'], $driver->requests);
    }

    #[Test]
    public function a_bucket_probe_that_cannot_connect_names_the_bucket(): void
    {
        $driver = new BucketAwareS3Driver(objectStatus: 404, objectBody: '', bucketStatus: 0);

        $message = self::refusal(static fn () => $driver->exists('in/a.png'));

        self::assertStringContainsString("The S3 bucket 'media-prod' could not be asked whether it exists", $message);
        self::assertStringContainsString('connection refused', $message);
    }

    #[Test]
    public function a_head_404_with_no_bucket_behind_it_throws(): void
    {
        foreach (['exists', 'stat', 'describe', 'delete'] as $call) {
            $driver = new BucketAwareS3Driver(objectStatus: 404, objectBody: '', bucketStatus: 404);

            $message = self::refusal(static fn () => $driver->{$call}('in/a.png'));

            self::assertStringContainsString("The S3 bucket 'media-prod' does not exist", $message, $call);
            self::assertSame(['HEAD in/a.png', 'HEAD bucket'], $driver->requests, $call);
        }
    }

    #[Test]
    public function a_missing_key_in_a_bucket_that_is_there_is_still_a_missing_object(): void
    {
        $driver = new BucketAwareS3Driver(objectStatus: 404, objectBody: self::NO_SUCH_KEY, bucketStatus: 200);

        self::assertNull($driver->get('in/a.png'));
        self::assertNull($driver->readStream('in/a.png'));
        self::assertFalse($driver->exists('in/a.png'));
        self::assertNull($driver->stat('in/b.png'));
        self::assertFalse($driver->delete('in/c.png'));
        // The bucket is asked once, at the first HEAD miss, and not again.
        self::assertSame(['GET in/a.png', 'GET in/a.png', 'HEAD in/a.png', 'HEAD bucket', 'HEAD in/b.png', 'HEAD in/c.png'], $driver->requests);
    }

    #[Test]
    public function a_bucket_these_credentials_may_not_head_leaves_a_head_404_a_missing_object(): void
    {
        // HeadBucket needs s3:ListBucket, which an object-only policy lacks.
        $driver = new BucketAwareS3Driver(objectStatus: 404, objectBody: '', bucketStatus: 403);

        self::assertFalse($driver->exists('in/a.png'));
        self::assertFalse($driver->exists('in/b.png'));
        self::assertSame(['HEAD in/a.png', 'HEAD bucket', 'HEAD in/b.png'], $driver->requests);
    }

    #[Test]
    public function an_object_that_answered_says_the_bucket_is_there(): void
    {
        $driver = new BucketAwareS3Driver(objectStatus: 200, objectBody: 'x', bucketStatus: 404);
        self::assertTrue($driver->exists('in/a.png'));

        $driver->objectStatus = 404;
        self::assertFalse($driver->exists('in/b.png'));
        self::assertSame(['HEAD in/a.png', 'HEAD in/b.png'], $driver->requests);
    }

    #[Test]
    public function a_delete_whose_head_answered_says_the_bucket_is_there_though_the_delete_failed(): void
    {
        $driver = new BucketAwareS3Driver(objectStatus: 200, objectBody: '', bucketStatus: 0);
        $driver->deleteStatus = 403;
        self::assertStringContainsString('failed with HTTP 403', self::refusal(static fn () => $driver->delete('in/a.png')));

        // The bucket answered through the object: a later miss is a miss, no probe that could fail.
        $driver->objectStatus = 404;
        self::assertFalse($driver->exists('in/b.png'));
        self::assertSame(['HEAD in/a.png', 'DELETE in/a.png', 'HEAD in/b.png'], $driver->requests);
    }

    #[Test]
    public function the_doctor_fails_on_a_bucket_that_is_not_there(): void
    {
        self::assertSame(DoctorStatus::Pass, StorageDriverDoctorCheck::verdict('s3', [], 200)->status);

        $missing = StorageDriverDoctorCheck::verdict('s3', [], 404);
        self::assertSame(DoctorStatus::Fail, $missing->status);
        self::assertStringContainsString('does not exist', $missing->message);
        self::assertStringContainsString('STORAGE_S3_BUCKET', (string) $missing->hint);

        // An object-only policy refuses HeadBucket and still works: a warning.
        $refused = StorageDriverDoctorCheck::verdict('s3', [], 403);
        self::assertSame(DoctorStatus::Warn, $refused->status);
        self::assertStringContainsString('403', $refused->message);

        self::assertSame(DoctorStatus::Fail, StorageDriverDoctorCheck::verdict('s3', [], 500)->status);

        $down = StorageDriverDoctorCheck::verdict('s3', [], 0, 'Could not resolve host');
        self::assertSame(DoctorStatus::Fail, $down->status);
        self::assertStringContainsString('Could not resolve host', $down->message);
    }

    private static function refusal(\Closure $call): string
    {
        try {
            $call();
        } catch (StorageException $e) {
            return $e->getMessage();
        }
        self::fail('no StorageException');
    }
}

final class BucketAwareS3Driver extends S3Driver
{
    /** @var list<string> */
    public array $requests = [];

    public bool $errorBodyToSink = true;

    public int $deleteStatus = 204;

    public function __construct(
        public int $objectStatus,
        private readonly string $objectBody,
        public int $bucketStatus,
    ) {
        parent::__construct(bucket: 'media-prod', region: 'us-east-1', endpoint: 'https://s3.example.invalid', key: 'AKIAEXAMPLE', secret: 'sekret');
    }

    protected function executeHttp(string $url, string $method, array $curlHeaders, string $body, array &$responseHeaders): array
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $responseHeaders = [];
        if ($path === '/') {
            $this->requests[] = "{$method} bucket";
            if ($this->bucketStatus === 0) {
                return ['body' => false, 'errno' => 7, 'error' => 'connection refused', 'status' => 0];
            }

            return ['body' => '', 'errno' => 0, 'error' => '', 'status' => $this->bucketStatus];
        }
        $this->requests[] = $method . ' ' . ltrim($path, '/');
        $answer = $method === 'HEAD' ? '' : $this->objectBody;
        $responseHeaders = ['content-length' => (string) strlen($answer)];

        return ['body' => $answer, 'errno' => 0, 'error' => '', 'status' => $method === 'DELETE' ? $this->deleteStatus : $this->objectStatus];
    }

    protected function executeHttpInto(string $url, string $method, array $curlHeaders, $sink, array &$responseHeaders): array
    {
        // The error body goes to the stream as an object's would.
        $result = $this->executeHttp($url, $method, $curlHeaders, '', $responseHeaders);
        if ($this->errorBodyToSink || ($result['status'] >= 200 && $result['status'] < 300)) {
            fwrite($sink, (string) $result['body']);
            $result['body'] = '';
        }

        return $result;
    }
}
