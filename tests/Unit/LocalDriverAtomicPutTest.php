<?php

declare(strict_types=1);

namespace Semitexa\Storage\Tests\Unit;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Storage\Driver\AtomicFileWrite;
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
    public function the_root_key_writes_nothing_anywhere(): void
    {
        $root = $this->base . '/root';
        mkdir($root);
        $before = scandir($this->base);

        try {
            (new LocalDriver($root))->put('', 'secret-contents', 'text/plain');
            self::fail('A put on the root key was reported as stored.');
        } catch (StorageException) {
        }

        // Nothing beside the root (its parent) and nothing in it.
        self::assertSame($before, scandir($this->base));
        self::assertSame([], array_values(array_diff(scandir($root), ['.', '..'])));
    }

    #[Test]
    public function the_root_key_is_refused_before_the_root_exists(): void
    {
        $root = $this->base . '/not-yet';
        foreach (['', 'a/..'] as $key) {
            try {
                (new LocalDriver($root))->put($key, 'secret-contents', 'text/plain');
                self::fail("put('{$key}') on a missing root was reported as stored.");
            } catch (StorageException $e) {
                self::assertStringContainsString('storage root itself', $e->getMessage());
            }
        }

        self::assertSame([], array_values(array_diff(scandir($this->base), ['.', '..'])), 'something was written beside the root');
    }

    #[Test]
    public function a_replaced_object_keeps_its_permissions(): void
    {
        $driver = new LocalDriver($this->base);
        $driver->put('private.txt', 'one', 'text/plain');
        chmod($this->base . '/private.txt', 0600);

        $driver->put('private.txt', 'two', 'text/plain');

        clearstatcache();
        self::assertSame(0600, fileperms($this->base . '/private.txt') & 0777);
    }

    #[Test]
    public function a_new_object_gets_the_mode_a_direct_write_gave_it(): void
    {
        // The mode a direct write gives in this directory, whatever decides it
        // (umask, a default ACL): no mode is computed for a new object.
        file_put_contents($this->base . '/direct.txt', 'x');
        (new LocalDriver($this->base))->put('fresh.txt', 'x', 'text/plain');

        clearstatcache();
        self::assertSame(fileperms($this->base . '/direct.txt') & 0777, fileperms($this->base . '/fresh.txt') & 0777);
        self::assertSame(['.meta', 'direct.txt', 'fresh.txt'], array_values(array_diff(scandir($this->base), ['.', '..'])));
    }

    #[Test]
    public function a_write_succeeds_under_a_umask_that_clears_owner_write(): void
    {
        // Proves the fix only as a non-root user (the suite runs as 1000):
        // root writes into a 0400 file anyway.
        $previous = umask(0222);
        try {
            (new LocalDriver($this->base))->put('locked.txt', 'one', 'text/plain');
            (new LocalDriver($this->base))->put('locked.txt', 'two', 'text/plain');
        } finally {
            umask($previous);
        }

        self::assertSame('two', file_get_contents($this->base . '/locked.txt'));
    }

    #[Test]
    public function a_new_objects_temp_file_is_private_while_it_fills(): void
    {
        // CodeRabbit, storage#24: with umask 0022 the temp file was 0644
        // while the bytes went in, readable by another local user even when
        // the write then failed. It is 0600 before a byte is written, and
        // keeps the mode a direct write gives for the rename.
        $direct = $this->base . '/direct.bin';
        file_put_contents($direct, 'x');
        clearstatcache();
        $directMode = fileperms($direct) & 0777;

        $make = new \ReflectionMethod(AtomicFileWrite::class, 'newObjectTemp');
        $made = $make->invoke(null, $this->base);
        self::assertIsArray($made);
        [$temp, $mode] = $made;
        try {
            clearstatcache();
            self::assertSame(0600, fileperms($temp) & 0777, 'private while it fills');
            self::assertSame($directMode, $mode & 0777, 'the mode a direct write gives');
            self::assertSame(0, filesize($temp));
            // The probe the mode was read from is gone: the only file left is
            // the temp file, which tempnam() created 0600 (never narrowed later).
            self::assertSame([$temp], glob($this->base . '/.semitexa-put-*'));
        } finally {
            @unlink($temp);
        }
    }

    #[Test]
    public function a_write_through_a_leaf_symlink_updates_its_target_and_keeps_the_link(): void
    {
        $driver = new LocalDriver($this->base);
        $driver->put('real.txt', 'old', 'text/plain');
        symlink($this->base . '/real.txt', $this->base . '/alias.txt');

        $driver->put('alias.txt', 'new', 'text/plain');

        self::assertTrue(is_link($this->base . '/alias.txt'));
        self::assertSame('new', file_get_contents($this->base . '/real.txt'));
    }

    #[Test]
    public function a_key_at_the_name_length_limit_can_be_replaced(): void
    {
        $name = str_repeat('k', 240) . '.txt';
        $driver = new LocalDriver($this->base);
        $driver->put($name, 'first', 'text/plain');
        $driver->put($name, 'second', 'text/plain');

        self::assertSame('second', $driver->get($name));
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
