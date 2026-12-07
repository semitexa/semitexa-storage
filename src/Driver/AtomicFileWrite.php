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
 * - A replaced object keeps its permissions.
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
        $temp = dirname($target) . '/.semitexa-put-' . bin2hex(random_bytes(8)) . '.tmp';
        $written = @file_put_contents($temp, $contents);
        // A replaced object keeps its mode, as the in-place write did: a 0600
        // file must not come back 0644 (Fable's review of storage#24).
        $mode = is_file($target) ? @fileperms($target) : false;
        if ($mode !== false) {
            @chmod($temp, $mode & 0777);
        }
        if ($written !== strlen($contents) || !@rename($temp, $target)) {
            @unlink($temp);

            throw StorageException::writeFailed($key, self::FAILED);
        }
    }
}
