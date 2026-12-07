<?php

declare(strict_types=1);

namespace Semitexa\Storage\Tests\Unit;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Storage\Driver\LocalDriver;
use Semitexa\Storage\Exception\StorageException;

/**
 * LocalDriver::put() truncated the object in place, so a write that failed
 * half-way (disk full, a file-size limit) left neither the old contents nor the
 * new: the old file was gone and readers saw a part of the new one
 * (tk-local-storage-write-not-atomic). It now writes a temp file beside the
 * object and renames it into place only once the whole content is written.
 *
 * A full disk is reproduced the way the probe did it: a file-size limit
 * (RLIMIT_FSIZE) with SIGXFSZ ignored, so the write fails with EFBIG instead of
 * killing the process. In a separate process, since the limit is per process.
 */
final class LocalDriverAtomicPutTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/semitexa-storage-atomic-' . bin2hex(random_bytes(6));
        mkdir($this->base, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->base);
    }

    #[Test]
    #[RunInSeparateProcess]
    public function a_write_that_fails_half_way_keeps_the_old_contents(): void
    {
        $driver = new LocalDriver($this->base);
        $driver->put('docs/report.txt', 'old contents', 'text/plain');

        pcntl_signal(SIGXFSZ, SIG_IGN);
        $hard = posix_getrlimit()['hard filesize'] ?? 'unlimited';
        $hard = is_numeric($hard) ? (int) $hard : POSIX_RLIMIT_INFINITY;
        self::assertTrue(posix_setrlimit(POSIX_RLIMIT_FSIZE, 4096, $hard), 'the file-size limit could not be set');
        try {
            $driver->put('docs/report.txt', str_repeat('n', 65536), 'text/plain');
            self::fail('A write past the file-size limit was reported as stored.');
        } catch (StorageException $e) {
            self::assertStringContainsString('docs/report.txt', $e->getMessage());
        } finally {
            posix_setrlimit(POSIX_RLIMIT_FSIZE, $hard, $hard);
        }

        self::assertSame('old contents', $driver->get('docs/report.txt'));
        self::assertSame(['report.txt'], array_values(array_diff(scandir($this->base . '/docs'), ['.', '..'])), 'the temp file was left behind');
    }

    #[Test]
    public function a_write_replaces_the_object_and_leaves_no_temp_file(): void
    {
        $driver = new LocalDriver($this->base);
        $driver->put('docs/report.txt', 'first', 'text/plain');
        $driver->put('docs/report.txt', 'second', 'text/plain');

        self::assertSame('second', $driver->get('docs/report.txt'));
        self::assertSame(['report.txt'], array_values(array_diff(scandir($this->base . '/docs'), ['.', '..'])));
    }

    #[Test]
    public function a_directory_in_the_object_slot_fails_and_leaves_no_temp_file(): void
    {
        mkdir($this->base . '/docs/report.txt', 0755, true);
        $driver = new LocalDriver($this->base);

        try {
            $driver->put('docs/report.txt', 'payload', 'text/plain');
            self::fail('A directory in the object slot was overwritten.');
        } catch (StorageException) {
        }

        self::assertSame(['report.txt'], array_values(array_diff(scandir($this->base . '/docs'), ['.', '..'])));
        self::assertTrue(is_dir($this->base . '/docs/report.txt'));
    }
}
