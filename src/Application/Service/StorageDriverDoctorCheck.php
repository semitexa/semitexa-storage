<?php

declare(strict_types=1);

namespace Semitexa\Storage\Application\Service;

use Semitexa\Core\Attribute\AsDoctorCheck;
use Semitexa\Core\Contract\DoctorCheckInterface;
use Semitexa\Core\Support\DoctorResult;
use Semitexa\Storage\Driver\S3Driver;
use Semitexa\Storage\StorageManager;

/**
 * Whether STORAGE_DRIVER names a driver, and for s3 whether its bucket, key
 * and secret are set and the bucket answers a HEAD. An unknown driver or an empty setting is refused at the
 * first storage call, which can be a page rendering a media URL; this says it
 * before any traffic does.
 */
#[AsDoctorCheck(name: 'storage.driver', package: 'semitexa/storage')]
final class StorageDriverDoctorCheck implements DoctorCheckInterface
{
    public function run(): DoctorResult
    {
        $driver = StorageManager::configuredDriver();
        $missing = $driver === 's3' ? S3Driver::missingEnvironment() : [];
        if ($driver !== 's3' || $missing !== []) {
            return self::verdict($driver, $missing);
        }
        // A wrong bucket name read as "every file is missing" (NoSuchBucket).
        try {
            return self::verdict('s3', [], (new S3Driver())->bucketStatus());
        } catch (\Throwable $e) {
            return self::verdict('s3', [], 0, $e->getMessage());
        }
    }

    /**
     * @param list<string> $missingS3 the empty STORAGE_S3_* variables
     * @param int|null $bucketStatus the bucket's answer to a HEAD; 0 when no answer came
     */
    public static function verdict(string $driver, array $missingS3 = [], ?int $bucketStatus = null, string $failure = ''): DoctorResult
    {
        return match ($driver) {
            'local', '' => DoctorResult::pass('Files are stored on this server\'s disk (var/uploads).'),
            's3' => $missingS3 === []
                ? self::bucketVerdict($bucketStatus, $failure)
                : DoctorResult::fail(
                    'STORAGE_DRIVER=s3, but ' . implode(', ', $missingS3) . (count($missingS3) === 1 ? ' is' : ' are') . ' empty: every storage call fails.',
                    'Set ' . implode(', ', $missingS3) . ' in .env (or use STORAGE_DRIVER=local).',
                ),
            default => DoctorResult::fail(
                "STORAGE_DRIVER={$driver} is not a storage driver: every storage call fails.",
                'Set STORAGE_DRIVER to local or s3.',
            ),
        };
    }

    private static function bucketVerdict(?int $status, string $failure): DoctorResult
    {
        return match (true) {
            $status === null, $status >= 200 && $status < 300 => DoctorResult::pass('Files are stored in the S3 bucket.'),
            $status === 404 => DoctorResult::fail(
                'The S3 bucket STORAGE_S3_BUCKET names does not exist: every file reads as missing.',
                'Check STORAGE_S3_BUCKET, and STORAGE_S3_ENDPOINT / STORAGE_S3_REGION.',
            ),
            $status === 0 => DoctorResult::fail(
                "The S3 bucket did not answer: {$failure}",
                'Check STORAGE_S3_ENDPOINT and that this server reaches it.',
            ),
            // An object-only policy (no s3:ListBucket) refuses HeadBucket and
            // still serves objects: said, not failed.
            $status === 403 => DoctorResult::warn(
                'The S3 bucket refused a HEAD (HTTP 403): whether it exists could not be checked.',
                'HeadBucket needs s3:ListBucket; without it a wrong STORAGE_S3_BUCKET reads as missing objects.',
            ),
            default => DoctorResult::fail(
                "The S3 bucket answered a HEAD with HTTP {$status}.",
                'Check STORAGE_S3_ENDPOINT and the store\'s status.',
            ),
        };
    }
}
