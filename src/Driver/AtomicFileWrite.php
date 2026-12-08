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
 * - The temp file is 0600 while it fills, then takes the replaced object's
 *   mode, or for a new object the mode it was created with (umask, default
 *   ACL), as a direct write would have.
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
        // The temp file is 0600 while it fills, so no other local user reads a
        // part of it, even of a write that fails (CodeRabbit). Then it takes
        // its final mode: a replaced object's own (a 0600 file must not come
        // back 0644, Fable), or for a new object the mode it was created with,
        // empty, as a direct write creates it, umask and the directory's
        // default ACL deciding (CodeRabbit): read back, never computed.
        if ($mode === false) {
            [$temp, $mode] = self::newObjectTemp($dir) ?? [null, false];
        } else {
            $temp = self::privateTemp($dir);
        }
        if ($temp === null || $mode === false) {
            throw StorageException::writeFailed($key, self::FAILED);
        }
        $written = @file_put_contents($temp, $contents);
        if ($written !== strlen($contents) || !@chmod($temp, $mode & 0777) || !@rename($temp, $target)) {
            @unlink($temp);

            throw StorageException::writeFailed($key, self::FAILED);
        }
    }

    /**
     * A new object's temp file, 0600 from its creation (tempnam), with the
     * mode a direct write would have given the object: read from an empty
     * probe file created as a direct write creates it, then removed. Only the
     * probe is ever open to others, and it never holds a byte (CodeRabbit:
     * a 0644 file chmod-ed after creation could be opened in between, and
     * the descriptor reads what is written later).
     *
     * @return array{0: string, 1: int}|null
     */
    private static function newObjectTemp(string $dir): ?array
    {
        $probe = self::createdAsADirectWrite($dir);
        if ($probe === null) {
            return null;
        }
        $mode = @fileperms($probe);
        @unlink($probe);
        $temp = $mode === false ? null : self::privateTemp($dir);
        if ($temp === null || $mode === false) {
            return null;
        }

        return [$temp, $mode];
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
        // 0600 whatever the umask: under one that clears owner write (0222)
        // tempnam() leaves it 0400, and the write into it fails (CodeRabbit).
        if ($temp !== false && dirname($temp) === (realpath($dir) ?: $dir) && @chmod($temp, 0600)) {
            return $temp;
        }
        if ($temp !== false) {
            @unlink($temp);
        }

        return null;
    }
}
