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
 * and secret are set. An unknown driver or an empty setting is refused at the
 * first storage call, which can be a page rendering a media URL; this says it
 * before any traffic does.
 */
#[AsDoctorCheck(name: 'storage.driver', package: 'semitexa/storage')]
final class StorageDriverDoctorCheck implements DoctorCheckInterface
{
    public function run(): DoctorResult
    {
        $driver = StorageManager::configuredDriver();

        return self::verdict($driver, $driver === 's3' ? S3Driver::missingEnvironment() : []);
    }

    /** @param list<string> $missingS3 the empty STORAGE_S3_* variables */
    public static function verdict(string $driver, array $missingS3 = []): DoctorResult
    {
        return match ($driver) {
            'local', '' => DoctorResult::pass('Files are stored on this server\'s disk (var/uploads).'),
            's3' => $missingS3 === []
                ? DoctorResult::pass('Files are stored in the S3 bucket.')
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
}
