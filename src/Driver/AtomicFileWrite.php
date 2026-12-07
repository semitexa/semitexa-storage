<?php

declare(strict_types=1);

namespace Semitexa\Storage\Driver;

use Semitexa\Storage\Exception\StorageException;

/**
 * Writes a file whole or not at all (tk-local-storage-write-not-atomic): the
 * contents go to a temp file beside the target and are renamed over it once
 * all of them are written. Truncating in place lost the old file on a write
 * that failed half-way (disk full) and let readers see part of the new one.
 * Same directory, so the rename stays on one filesystem and is atomic.
 *
 * - A leaf symlink (one LocalDriver::confine() accepted) is written through, as
 *   the direct write did: the temp file goes beside its target and replaces
 *   that, so the link stays.
 * - A path naming a directory fails before anything is written: its temp file
 *   would otherwise land in the directory's PARENT, outside the storage root
 *   when the key is '' and the directory is the root.
 * - The temp file is 0600 from its creation; the object then gets the mode
 *   it had, or a new file's default.
 * - The temp name holds no part of the key, so a key at the filesystem's
 *   name-length limit still fits.
 */
final class AtomicFileWrite
{
    private const FAILED = 'file_put_contents failed (disk full, permissions, or path is a directory)';

    public static function put(string $key, string $path, string $contents): void
    {
        $target = is_link($path) ? (realpath($path) ?: $path) : $path;
        if (is_dir($target)) {
            throw StorageException::writeFailed($key, self::FAILED);
        }
        // tempnam() creates the file 0600 before a byte is in it, so no other
        // local user can open it while it fills (CodeRabbit, storage#24). It
        // falls back to the system temp dir when the directory is not
        // writable: that file is refused, the rename must stay in place.
        $dir = dirname($target);
        $temp = @tempnam($dir, '.semitexa-put-');
        if ($temp === false || dirname($temp) !== (realpath($dir) ?: $dir)) {
            if ($temp !== false) {
                @unlink($temp);
            }

            throw StorageException::writeFailed($key, self::FAILED);
        }
        $written = @file_put_contents($temp, $contents);
        // The final mode only once the contents are in: a replaced object keeps
        // its own (a 0600 file must not come back 0644, Fable's review), a new
        // one gets what a direct write gave it.
        $mode = is_file($target) ? @fileperms($target) : false;
        $mode = $mode !== false ? $mode & 0777 : 0666 & ~self::processUmask();
        if ($written !== strlen($contents) || !@chmod($temp, $mode) || !@rename($temp, $target)) {
            @unlink($temp);

            throw StorageException::writeFailed($key, self::FAILED);
        }
    }

    /**
     * The process umask, read without setting it: umask() with no argument
     * sets 077 for an instant, which another thread of a ZTS build would feel
     * (CodeRabbit, storage#24). Linux says it in /proc/self/status; elsewhere
     * umask() it is, which a non-thread-safe PHP, the one Semitexa ships,
     * cannot race.
     */
    private static function processUmask(): int
    {
        $status = @file_get_contents('/proc/self/status');
        if (is_string($status) && preg_match('/^Umask:\s+([0-7]+)$/m', $status, $match) === 1) {
            return (int) octdec($match[1]);
        }

        return umask();
    }
}
