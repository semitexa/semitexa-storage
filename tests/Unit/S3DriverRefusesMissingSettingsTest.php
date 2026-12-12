<?php

declare(strict_types=1);

namespace Semitexa\Storage\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Storage\Application\Service\StorageDriverDoctorCheck;
use Semitexa\Storage\Driver\S3Driver;
use Semitexa\Storage\Exception\StorageException;

/**
 * With no STORAGE_S3_* set the driver built anyway: url() gave
 * 'https://s3.us-east-1.amazonaws.com//avatars/1.png', every request was a
 * 403, and under STORAGE_S3_MISSING_IS_FORBIDDEN=1 a missing credential read
 * as a missing file. Now the constructor refuses, naming what is empty, and
 * the doctor says it before any traffic.
 */
final class S3DriverRefusesMissingSettingsTest extends TestCase
{
    private const VARIABLES = ['STORAGE_S3_BUCKET', 'STORAGE_S3_KEY', 'STORAGE_S3_SECRET'];

    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $variable) {
            $this->saved[$variable] = getenv($variable);
            putenv("{$variable}=");
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $variable => $value) {
            putenv($value === false ? $variable : "{$variable}={$value}");
        }
    }

    /** @return iterable<string, array{array<string, string>, list<string>}> */
    public static function emptySettings(): iterable
    {
        $all = ['STORAGE_S3_BUCKET' => 'b', 'STORAGE_S3_KEY' => 'k', 'STORAGE_S3_SECRET' => 'very-secret-value'];
        yield 'no bucket' => [['STORAGE_S3_BUCKET' => ''] + $all, ['STORAGE_S3_BUCKET']];
        yield 'no key' => [['STORAGE_S3_KEY' => ''] + $all, ['STORAGE_S3_KEY']];
        yield 'no secret' => [['STORAGE_S3_SECRET' => '  '] + $all, ['STORAGE_S3_SECRET']];
        yield 'none of them' => [[], self::VARIABLES];
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $missing
     */
    #[Test]
    #[DataProvider('emptySettings')]
    public function the_driver_refuses_naming_each_empty_variable(array $env, array $missing): void
    {
        foreach ($env as $variable => $value) {
            putenv("{$variable}={$value}");
        }

        try {
            new S3Driver();
            self::fail('the driver built without ' . implode(', ', $missing));
        } catch (StorageException $refused) {
            $verb = count($missing) === 1 ? 'is' : 'are';
            self::assertStringStartsWith(
                'The S3 storage driver is not configured: ' . implode(', ', $missing) . " {$verb} empty.",
                $refused->getMessage(),
            );
            self::assertStringNotContainsString('very-secret-value', $refused->getMessage());
        }

        self::assertSame($missing, S3Driver::missingEnvironment());
        $verdict = StorageDriverDoctorCheck::verdict('s3', S3Driver::missingEnvironment());
        self::assertSame('fail', $verdict->status->value);
        self::assertStringContainsString($missing[0], $verdict->message);
        self::assertNotNull($verdict->hint);
        self::assertStringContainsString($missing[0], $verdict->hint);
        self::assertStringNotContainsString('very-secret-value', $verdict->message . $verdict->hint);
    }

    #[Test]
    public function an_empty_argument_is_named_as_the_argument(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('the secret argument is empty');

        new S3Driver(bucket: 'b', key: 'k', secret: '');
    }

    #[Test]
    public function every_setting_given_builds_the_driver_and_the_doctor_passes(): void
    {
        putenv('STORAGE_S3_BUCKET=b');
        putenv('STORAGE_S3_KEY=k');
        putenv('STORAGE_S3_SECRET=s');

        $url = (new S3Driver())->url('avatars/1.png');
        self::assertStringEndsWith('/avatars/1.png', $url);
        self::assertStringNotContainsString('//avatars', $url);
        // verify:accept-test-change the empty list is the claim here: every STORAGE_S3_* variable is set
        self::assertSame([], S3Driver::missingEnvironment());
        self::assertSame('pass', StorageDriverDoctorCheck::verdict('s3', [])->status->value);
    }
}
