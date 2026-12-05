<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The filesystem operations the legacy storage migration performs.
 *
 * Each one runs with PHP's warnings captured and reports a failure with the operation and the path, so a caller never
 * sees a bare false. Used by the migration and by the fallback transfer, which share these and nothing else.
 */
final class ABJ_404_Solution_LegacyFilesystem {

    /** The bytes one slice of a copy moves before the deadline is read again. */
    public const SLICE_BYTES = 1048576;

    /**
     * @template T
     * @param callable():T $operation
     * @template F of bool
     * @param F $onWarning what a warning answers
     * @return T|F
     */
    public static function run(callable $operation, string $description, string $path, bool $onWarning = false) {
        $result = ABJ_404_Solution_FileSystemService::captureFilesystemWarnings($operation);
        if ($result['warning'] !== null) {
            self::report($description, $path, $result['warning']);
            return $onWarning;
        }
        return $result['result'];
    }

    public static function report(string $operation, string $path, string $cause): void {
        abj404_logPhpFallback('logger-internal', 'Legacy file storage could not ' . $operation . ' at ' . $path
            . ' (' . $cause . ').');
    }

    /** A symlink is a foreign entry, including a link with no target. Null means the path could not be inspected. */
    public static function isDirectory(string $path): ?bool {
        $path = rtrim($path, '/\\');
        $result = ABJ_404_Solution_FileSystemService::captureFilesystemWarnings(
            static fn() => !is_link($path) && is_dir($path)
        );
        if ($result['warning'] !== null) {
            self::report('inspect directory', $path, $result['warning']);
            return null;
        }
        return $result['result'];
    }

    public static function isFile(string $path): bool {
        return self::run(static fn() => !is_link($path) && is_file($path), 'inspect file', $path);
    }

    public static function exists(string $path): bool {
        clearstatcache(true, $path);
        return self::run(static fn() => is_link($path) || file_exists($path), 'inspect destination', $path, true);
    }

    public static function modified(string $path): ?int {
        clearstatcache(true, $path);
        $mtime = self::run(static fn() => filemtime($path), 'read modification time', $path);
        return is_int($mtime) ? $mtime : null;
    }

    /** Give a file the modification time of the bytes it holds, which a copy would otherwise lose. */
    public static function setModified(string $path, int $time): bool {
        return self::run(static fn() => touch($path, $time), 'set modification time', $path);
    }

    public static function size(string $path): ?int {
        clearstatcache(true, $path);
        $size = self::run(static fn() => filesize($path), 'read file size', $path);
        return is_int($size) ? $size : null;
    }

    public static function unlink(string $path): bool {
        return self::run(static fn() => unlink($path), 'remove owned file', $path);
    }

    /** Renaming over an existing name replaces it silently, so a caller that must not do that checks the name first. */
    public static function rename(string $from, string $to): bool {
        return self::run(static fn() => rename($from, $to), 'take legacy file', $from);
    }

    public static function sameInode(string $source, string $destination): bool {
        clearstatcache(true, $source);
        clearstatcache(true, $destination);
        $from = self::run(static fn() => lstat($source), 'verify legacy inode', $source);
        $to = self::run(static fn() => lstat($destination), 'verify destination inode', $destination);
        return is_array($from) && is_array($to) && $from['ino'] !== 0
            && $from['ino'] === $to['ino'] && $from['dev'] === $to['dev'];
    }

    /**
     * Append the bytes of the source that the copy does not hold yet, one slice at a time, until it holds all of them or
     * the deadline passes. The copy is the progress: a later call carries on from its size, so a log of any size costs
     * one slice per look at the clock and a repeat never starts over.
     *
     * @return 'complete'|'unfinished'|'failed' Unfinished means more remains, or the source grew while it was copied.
     */
    public static function copyInSlices(string $source, string $part, float $deadline): string {
        $total = self::size($source);
        $held = self::exists($part) ? self::size($part) : 0;
        if ($total === null || $held === null || ($held > $total && !self::unlink($part))) {
            return 'failed';
        }
        $held = $held > $total ? 0 : $held;
        $in = self::run(static fn() => fopen($source, 'rb'), 'open legacy file', $source);
        $out = is_resource($in)
            ? self::run(static fn() => fopen($part, $held === 0 ? 'wb' : 'ab'), 'open file copy', $part) : false;
        $status = is_resource($in) && is_resource($out) && self::run(static fn() => fseek($in, $held) === 0,
                'seek legacy file', $source)
            ? self::appendSlices($in, $out, $source, $part, $deadline) : 'failed';
        foreach (array($in, $out) as $handle) {
            if (is_resource($handle) && !self::run(static fn() => fclose($handle), 'close file copy', $part)) {
                $status = 'failed';
            }
        }
        if ($status !== 'reached-end') {
            return $status;
        }
        $copied = self::size($part);
        $current = self::size($source);
        if ($copied === null || $current === null || $copied > $current) {
            return 'failed';
        }
        return $copied === $current ? 'complete' : 'unfinished';
    }

    /**
     * @param resource $in
     * @param resource $out
     * @return 'reached-end'|'unfinished'|'failed'
     */
    private static function appendSlices($in, $out, string $source, string $part, float $deadline): string {
        while (ABJ_404_Solution_ServiceLocator::clock()->nowFloat() < $deadline) {
            $slice = self::run(static fn() => fread($in, self::SLICE_BYTES), 'read legacy file', $source);
            if (!is_string($slice)) {
                return 'failed';
            }
            if ($slice === '') {
                return 'reached-end';
            }
            $written = self::run(static fn() => fwrite($out, $slice), 'write file copy', $part);
            if ($written !== strlen($slice)) {
                self::report('write file copy', $part, 'wrote ' . var_export($written, true) . ' of ' . strlen($slice) . ' bytes');
                return 'failed';
            }
        }
        return 'unfinished';
    }
}
