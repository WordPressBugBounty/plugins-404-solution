<?php
/** Stream the configured logs while preserving physical line positions. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ErrorException;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cursor;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/**
 * Iterate over the active log and the retained history without decoding whole files.
 *
 * @internal
 * @phpstan-type Snapshot array{path: ?string, handle: resource|null, stat: array|null, pending: list<string>}
 */
final class LogReader
{
    /** How often a read or append retries when rotation moves the active file under it. */
    public const MAX_ACTIVE_ATTEMPTS = 3;

    private const BLOCK_BYTES = 8192;

    private LogSection $section;

    /** Resolve retained archive names according to the writer's configuration. */
    public function __construct(LogSection $section)
    {
        $this->section = $section;
    }

    /**
     * Yield the newest retained entries in chronological order.
     *
     * @param Snapshot $snapshot
     */
    public function tail(array $snapshot, int $count): iterable
    {
        if ($count < 1) {
            return;
        }
        $lines = array_reverse(array_slice(self::pendingPhysicalLines($snapshot['pending']), -$count));
        if ($snapshot['handle'] !== null && count($lines) < $count) {
            foreach (self::backwardBlocks($snapshot['handle'], $snapshot['stat']['size']) as $line) {
                $lines[] = $line;
                if (count($lines) === $count) {
                    break;
                }
            }
        }
        $active = $snapshot['path'];
        $snapshotCount = count($lines);
        if ($active !== null && $snapshotCount < $count) {
            foreach ($this->archives($active) as $path) {
                foreach (self::backward($path) as $line) {
                    $lines[] = $line;
                    if (count($lines) === $count) {
                        break 2;
                    }
                }
            }
            // A rotation can make the active file we just read visible in an archive slot.
            if ($snapshot['stat'] !== null && !self::matchesActive($active, $snapshot['stat'], $warning)) {
                if ($warning !== null) {
                    Diagnostic::write(self::readFailure('stat', $warning));
                }
                $lines = array_slice($lines, 0, $snapshotCount);
            }
        }
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            yield LogEntry::fromLine($lines[$i]);
        }
    }

    /**
     * Yield entries after an active-file physical line, followed by pending fallback.
     *
     * @param Snapshot $snapshot
     */
    public function entries(array $snapshot, Cursor $cursor): iterable
    {
        $skip = max(0, $cursor->line());
        if ($snapshot['handle'] !== null) {
            foreach (self::forward($snapshot['handle'], $snapshot['stat']['size']) as $line) {
                if ($skip > 0) {
                    $skip--;
                } else {
                    yield LogEntry::fromLine($line);
                }
            }
        }
        foreach (array_slice(self::pendingPhysicalLines($snapshot['pending']), $skip) as $line) {
            yield LogEntry::fromLine($line);
        }
    }

    /** @return list<string> The bounded option buffer as it will appear after draining. */
    private static function pendingPhysicalLines(array $pending): array
    {
        $lines = [];
        foreach ($pending as $record) {
            // Older 404 records can hold a header and multiple stack-trace lines.
            foreach (explode("\n", $record) as $line) {
                $lines[] = self::withoutCr($line);
            }
        }
        return $lines;
    }

    /** @return iterable<string> Newest to oldest archive slots. */
    private function archives(string $active): iterable
    {
        try {
            yield from $this->section->archives($active);
        } catch (PackageError $error) {
            Diagnostic::write($error);
        }
    }

    /**
     * @param resource $handle
     * @return iterable<string> Physical lines within the captured byte boundary.
     */
    private static function forward($handle, int $remaining): iterable
    {
        $line = '';
        while ($remaining > 0) {
            // fgets reads at most length - 1 bytes, so it cannot include a later append.
            $part = LogFilesystem::capture(static fn () => fgets($handle, min(self::BLOCK_BYTES, $remaining) + 1), $warning);
            if ($part === false) {
                $error = self::readFailure('forward', $warning);
                throw $error;
            }
            $remaining -= strlen($part);
            $line .= $part;
            if (substr($part, -1) === "\n") {
                yield self::withoutCr(substr($line, 0, -1));
                $line = '';
            }
        }
        if ($line !== '') {
            yield $line;
        }
    }

    /** @return iterable<string> Physical lines in reverse order, assembled across block edges. */
    private static function backward(string $path): iterable
    {
        $handle = self::open($path);
        if (!is_resource($handle)) {
            return;
        }
        try {
            $stat = LogFilesystem::capture(static fn () => fstat($handle), $warning);
            $size = $stat['size'] ?? null;
            if (!is_int($size)) {
                Diagnostic::write(self::readFailure('size', $warning));
                return;
            }
            yield from self::backwardBlocks($handle, $size);
        } finally {
            LogFilesystem::close($handle);
        }
    }

    /** @param resource $handle */
    private static function backwardBlocks($handle, int $size): iterable
    {
        $pieces = [];
        $hasSeparator = false;
        for ($offset = $size; $offset > 0;) {
            $length = min(self::BLOCK_BYTES, $offset);
            $offset -= $length;
            $chunk = LogFilesystem::capture(
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads the log by seeking backward from the end of the file in blocks, which WP_Filesystem cannot do
                static fn () => fseek($handle, $offset) === 0 ? fread($handle, $length) : false,
                $warning
            );
            if ($chunk === false || strlen($chunk) !== $length) {
                Diagnostic::write(self::readFailure('backward', $warning));
                return;
            }
            $parts = explode("\n", $chunk);
            if (count($parts) === 1) {
                $pieces[] = $chunk;
                continue;
            }
            $line = array_pop($parts) . implode('', array_reverse($pieces));
            if ($hasSeparator || $line !== '') {
                yield $hasSeparator ? self::withoutCr($line) : $line;
            }
            $hasSeparator = true;
            $pieces = [array_shift($parts)];
            for ($i = count($parts) - 1; $i >= 0; $i--) {
                yield self::withoutCr($parts[$i]);
            }
        }
        if ($size > 0) {
            $line = implode('', array_reverse($pieces));
            yield $hasSeparator ? self::withoutCr($line) : $line;
        }
    }

    /** @return resource|null|false Null for an absent file, false for an unreadable file. */
    public static function open(?string $path)
    {
        try {
            if ($path === null || !self::isFile($path)) {
                return null;
            }
        } catch (PackageError $error) {
            Diagnostic::write($error);
            return false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reads the log by seeking backward from the end of the file in blocks, which WP_Filesystem cannot do
        $handle = LogFilesystem::capture(static fn () => fopen($path, 'rb'), $warning);
        if ($handle === false) {
            Diagnostic::write(self::readFailure('open', $warning));
        }
        return $handle;
    }

    /** Check the current path without relying on PHP's stat cache. */
    public static function isFile(string $path): bool
    {
        clearstatcache(true, $path);
        $exists = LogFilesystem::capture(static fn (): bool => is_file($path), $warning);
        if (!$exists && $warning !== null) {
            $error = self::readFailure('stat', $warning);
            throw $error;
        }
        return $exists;
    }

    /** Check that an open handle still names the active file. */
    public static function matchesActive(string $path, array $opened, ?ErrorException &$warning = null): bool
    {
        $active = LogFilesystem::stat($path, $warning);
        return $active !== false && $opened['ino'] === $active['ino'] && $opened['dev'] === $active['dev'];
    }

    private static function withoutCr(string $line): string
    {
        return substr($line, -1) === "\r" ? substr($line, 0, -1) : $line;
    }

    /** Describe an operation that failed while getting or streaming a log snapshot. */
    public static function readFailure(string $operation, ?ErrorException $warning = null): PackageError
    {
        return new PackageError(
            'LOG_READ_FAILED',
            \esc_html('log.read.' . $operation),
            'A stored log line could not be read.',
            'Check the local log permissions and filesystem.',
            $warning
        );
    }
}
