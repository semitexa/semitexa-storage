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
 * - Replacing an object, the temp file is 0600 from its creation and then
 *   takes the object's mode; a new object is created as a direct write would
 *   create it (umask, default ACL).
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
        $dir = dirname($target);
        $mode = is_file($target) ? @fileperms($target) : false;
        // A replaced object: tempnam() makes the temp file 0600 before a byte
        // is in it (CodeRabbit), and it takes the object's own mode once full
        // (a 0600 file must not come back 0644, Fable). A new object: the temp
        // file is created as a direct write would create it, umask and the
        // directory's default ACL deciding (CodeRabbit), and no mode is
        // computed: it is no more open while it fills than once in place.
        $temp = $mode === false ? self::createdAsADirectWrite($dir) : self::privateTemp($dir);
        if ($temp === null) {
            throw StorageException::writeFailed($key, self::FAILED);
        }
        $written = @file_put_contents($temp, $contents);
        if ($written !== strlen($contents) || ($mode !== false && !@chmod($temp, $mode & 0777)) || !@rename($temp, $target)) {
            @unlink($temp);

            throw StorageException::writeFailed($key, self::FAILED);
        }
    }

    private static function createdAsADirectWrite(string $dir): ?string
    {
        $temp = $dir . '/.semitexa-put-' . bin2hex(random_bytes(8)) . '.tmp';
        // 'x': created here or not at all, never an existing file reused.
        $handle = @fopen($temp, 'x');
        if ($handle === false) {
            return null;
        }
        fclose($handle);

        return $temp;
    }

    /**
     * tempnam() falls back to the system temp dir when $dir is not writable:
     * that file is refused, the rename must stay in place.
     */
    private static function privateTemp(string $dir): ?string
    {
        $temp = @tempnam($dir, '.semitexa-put-');
        if ($temp !== false && dirname($temp) === (realpath($dir) ?: $dir)) {
            return $temp;
        }
        if ($temp !== false) {
            @unlink($temp);
        }

        return null;
    }
}
