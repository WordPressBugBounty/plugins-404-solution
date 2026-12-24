<?php
/** Append one line to the active log file under its lock, draining older fallback lines ahead of it. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

/**
 * Own the physical write: rotation when due, then one payload of the ring's pending lines plus the new line.
 *
 * The order contract is in docs/fallback-drain-ordering.md: the holder of the append lock writes the ring's lines
 * first, then its own, and acknowledges them before it releases the lock.
 */
final class ActiveFileAppender
{
    private Rotation $rotation;
    private FallbackSink $fallback;

    /** Rotate under the section's policy and drain through the given ring. No filesystem call runs here. */
    public function __construct(LogSection $section, FallbackSink $fallback)
    {
        $this->rotation = new Rotation($section);
        $this->fallback = $fallback;
    }

    /** Write one line, rotating first when the file is due. A refusal is thrown as a PackageError. */
    public function write(string $path, string $line): void
    {
        $incomingBytes = strlen($line) + 1; // Include the JSON line terminator.
        if ($this->rotation->isDue($path, $incomingBytes)) {
            $locked = $this->rotation->withLock($path, function () use ($path, $line, $incomingBytes): void {
                $this->rotation->rotateIfDue($path, $incomingBytes);
                $this->append($path, $line);
            });
            if ($locked) {
                return;
            }
        }
        $this->append($path, $line);
    }

    /** Append one line, draining older fallback lines ahead of it under the same inode lock. */
    private function append(string $path, string $line): void
    {
        $warning = null;
        for ($attempt = 0; $attempt < LogReader::MAX_ACTIVE_ATTEMPTS; $attempt++) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- appends and rotates under flock on the inode it just opened; WP_Filesystem has no lock, fstat or inode check and may need FTP credentials a log write cannot ask for
            $handle = LogFilesystem::capture(static fn () => fopen($path, 'a+b'), $warning);
            if ($handle === false) {
                $error = LogFailure::append('open', $warning);
                throw $error;
            }
            try {
                $failure = AppendLock::acquire($handle, LOCK_EX, $this->fallback->isConfigured(), $warning);
                if ($failure !== null) {
                    $error = LogFailure::append($failure, $warning);
                    throw $error;
                }
                // Set for as long as this process holds the lock, so a nested write from any call below skips the file.
                AppendLock::enter();
                try {
                    $opened = LogFilesystem::capture(static fn () => fstat($handle), $warning);
                    if ($opened === false) {
                        $error = LogFailure::append('size', $warning);
                        throw $error;
                    }
                    // A rotator may have acquired this inode between open and flock.
                    if (!LogReader::matchesActive($path, $opened, $warning)) {
                        continue;
                    }
                    $pending = $this->fallback->pending($path);
                    $lines = FallbackSink::records($pending);
                    $lines[] = $line;
                    self::writePayload($handle, implode("\n", $lines) . "\n", $opened['size']);
                    if (($pending['lines'] ?? []) !== []) {
                        // The lines are in the file now; a reader that still sees them in the ring must skip them.
                        (new DrainRecord($path))->record($pending);
                        $this->fallback->acknowledge($pending);
                    }
                    return;
                } finally {
                    AppendLock::leave();
                }
            } finally {
                LogFilesystem::close($handle);
            }
        }
        $error = LogFailure::append('active_changed', $warning);
        throw $error;
    }

    /** @param resource $handle The current active inode, locked for this append. */
    private static function writePayload($handle, string $payload, int $length): void
    {
        if ($length > 0) {
            // A legacy file may end in an incomplete write without a newline.
            $last = LogFilesystem::capture(
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- appends and rotates under flock on the inode it just opened; WP_Filesystem has no lock, fstat or inode check and may need FTP credentials a log write cannot ask for
                static fn () => fseek($handle, $length - 1) === 0 ? fread($handle, 1) : false,
                $warning
            );
            if ($last === false || $last === '') {
                $error = LogFailure::append('line_boundary', $warning);
                throw $error;
            }
            if ($last !== "\n") {
                $payload = "\n" . $payload;
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- appends and rotates under flock on the inode it just opened; WP_Filesystem has no lock, fstat or inode check and may need FTP credentials a log write cannot ask for
        $written = LogFilesystem::capture(static fn () => fwrite($handle, $payload), $warning);
        if ($written === strlen($payload)) {
            return;
        }
        if (is_int($written) && $written > 0
            && !LogFilesystem::capture(static fn (): bool => ftruncate($handle, $length), $rollbackWarning)) {
            $error = LogFailure::append('rollback', $rollbackWarning ?? $warning);
            throw $error;
        }
        $error = LogFailure::append('write', $warning);
        throw $error;
    }
}
