<?php

declare(strict_types=1);

namespace Semitexa\Storage\Exception;

/**
 * Raised when a storage operation fails in a way the caller must not mistake
 * for success (a write that never landed) or for a legitimate "not found" (a
 * transport failure that is indistinguishable from a 404 unless surfaced).
 *
 * The drivers previously returned `void`/`null` on these failures, so a full
 * disk, an S3 403, or a DNS/TLS/timeout error looked exactly like a successful
 * put or an absent object. Failing loudly is the point of this type.
 */
final class StorageException extends \RuntimeException
{
    public static function unknownDriver(string $driver): self
    {
        return new self("STORAGE_DRIVER={$driver} is not a storage driver: use local or s3.");
    }

    /**
     * The S3 driver lacks a bucket, a key or a secret. Names the variables (or
     * constructor arguments), never a value.
     *
     * @param non-empty-list<string> $missing
     */
    public static function s3NotConfigured(array $missing): self
    {
        $names = implode(', ', $missing);
        $verb = count($missing) === 1 ? 'is' : 'are';

        return new self("The S3 storage driver is not configured: {$names} {$verb} empty. Set the bucket, the access key and the secret (STORAGE_S3_BUCKET, STORAGE_S3_KEY, STORAGE_S3_SECRET), or use STORAGE_DRIVER=local.");
    }

    /**
     * S3 answered NoSuchBucket: the bucket the driver names is not there.
     * Every key would otherwise read as a missing object. Names the bucket
     * and the setting, never the key or the secret.
     */
    public static function s3BucketMissing(string $bucket): self
    {
        return new self("The S3 bucket '{$bucket}' does not exist (NoSuchBucket): every object would read as missing. Check STORAGE_S3_BUCKET, and STORAGE_S3_ENDPOINT / STORAGE_S3_REGION.");
    }

    public static function writeFailed(string $path, string $reason): self
    {
        return new self("Storage write failed for '{$path}': {$reason}");
    }

    public static function transportFailed(string $method, string $path, string $reason): self
    {
        return new self("Storage transport failed on {$method} '{$path}': {$reason}");
    }

    /**
     * A remote store answered, and the answer was neither success nor a plain
     * "not there". Carries the operation and the status so a caller can tell an
     * outage from a deletion and decide whether retrying makes sense.
     *
     * The response BODY is deliberately not included: on S3 it carries bucket
     * policy detail, request ids and occasionally signed material, and this
     * message reaches logs.
     */
    public static function requestFailed(string $driver, string $method, string $path, int $status, ?string $hint = null): self
    {
        $message = "{$driver} {$method} '{$path}' failed with HTTP {$status}";

        return new self($hint === null ? $message : $message . ' — ' . $hint);
    }
}
