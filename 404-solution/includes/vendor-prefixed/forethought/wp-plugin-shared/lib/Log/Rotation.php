<?php
/** Bounded file retention under Link Rot Repair's nonblocking rotation lock. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ErrorException;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** Move archive names from oldest to newest before renaming the active log. */
final class Rotation
{
    private LogSection $section;

    /** Use the existing file's configured rotation policy and callback. */
    public function __construct(LogSection $section)
    {
        $this->section = $section;
    }

    /** Check whether the active file could need rotation before the next append. */
    public function isDue(string $path, int $incomingBytes = 0): bool
    {
        $stat = LogFilesystem::stat($path, $warning);
        if ($warning !== null) {
            Diagnostic::write(self::fileError('size', $warning));
        }
        $size = $stat['size'] ?? null;
        return is_int($size) && $this->reachesLimit($size, $incomingBytes);
    }

    /**
     * Run a file operation under the existing nonblocking rotation lock.
     *
     * @param callable(): void $operation File work that needs the lock.
     * @return bool Whether the operation ran under the lock.
     */
    public function withLock(string $path, callable $operation): bool
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- appends and rotates under flock on the inode it just opened; WP_Filesystem has no lock, fstat or inode check and may need FTP credentials a log write cannot ask for
        $handle = LogFilesystem::capture(static fn () => fopen($path . '.lock', 'c'), $warning);
        if ($handle === false) {
            Diagnostic::write(new PackageError(
                'LOG_ROTATION_LOCK_FAILED',
                'log.rotation',
                'The log rotation lock could not be opened.',
                'Check the log directory permissions.',
                $warning
            ));
            return false;
        }
        try {
            if (!LogFilesystem::capture(static fn (): bool => flock($handle, LOCK_EX | LOCK_NB), $warning)) {
                if ($warning !== null) {
                    Diagnostic::write(self::fileError('lock', $warning));
                }
                return false;
            }
            $operation();
            return true;
        } finally {
            LogFilesystem::close($handle);
        }
    }

    /**
     * Rotate for size or incoming bytes. If the archive move is refused, empty the active file in place.
     * Notify the plugin once the old lines have left the active file.
     */
    public function rotateIfDue(string $active, int $incomingBytes = 0): void
    {
        if (!$this->isDue($active, $incomingBytes)) {
            return;
        }
        try {
            $archives = $this->section->archives($active);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- appends and rotates under flock on the inode it just opened; WP_Filesystem has no lock, fstat or inode check and may need FTP credentials a log write cannot ask for
            $handle = LogFilesystem::capture(static fn () => fopen($active, 'r+b'), $warning);
            if ($handle === false) {
                $error = self::fileError('open', $warning);
                throw $error;
            }
            try {
                // The append lock protects the inode until the active name moves.
                if (!LogFilesystem::capture(static fn (): bool => flock($handle, LOCK_EX | LOCK_NB), $warning)) {
                    if ($warning !== null) {
                        Diagnostic::write(self::fileError('lock', $warning));
                    }
                    return;
                }
                $stat = LogFilesystem::capture(static fn () => fstat($handle), $warning);
                $size = $stat['size'] ?? null;
                if (!is_int($size)) {
                    $error = self::fileError('size', $warning);
                    throw $error;
                }
                if (!$this->reachesLimit($size, $incomingBytes) || $this->endsAtSeparator($handle, $size, $incomingBytes)) {
                    return;
                }
                self::archiveOrEmpty($handle, $active, $archives);
            } finally {
                LogFilesystem::close($handle);
            }
            // The caller still owns the sidecar lock, but callbacks need not hold the inode.
            $this->section->notifyRotated();
        } catch (Throwable $cause) {
            Diagnostic::write($cause instanceof PackageError ? $cause : new PackageError(
                'LOG_ROTATION_FAILED',
                'log.rotation',
                'The active log could not be rotated.',
                'Check archive names and directory permissions.',
                $cause
            ));
        }
    }

    /**
     * Whether the file holds exactly what fits before the incoming line and already ends in a newline.
     *
     * A file that fills the budget to the byte and ends without one is an unterminated legacy line, which
     * needs one more byte for the separator, so it still rotates.
     *
     * @param resource $handle
     */
    private function endsAtSeparator($handle, int $size, int $incomingBytes): bool
    {
        if ($incomingBytes <= 0 || $size !== $this->section->maxBytes() - $incomingBytes) {
            return false;
        }
        $last = LogFilesystem::capture(
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- appends and rotates under flock on the inode it just opened; WP_Filesystem has no lock, fstat or inode check and may need FTP credentials a log write cannot ask for
            static fn () => fseek($handle, $size - 1) === 0 ? fread($handle, 1) : false,
            $warning
        );
        if ($last === false || $last === '') {
            $error = self::fileError('line_boundary', $warning);
            throw $error;
        }
        return $last === "\n";
    }

    /**
     * Move the active file into the archive chain. If the chain refuses, empty the file in place to keep it bounded.
     *
     * @param resource $handle The active file, locked for this rotation.
     * @param array<int, string> $archives Archive paths keyed by archive number.
     */
    private static function archiveOrEmpty($handle, string $active, array $archives): void
    {
        try {
            self::moveFiles($active, $archives);
        } catch (PackageError $refused) {
            Diagnostic::write($refused);
            if (!LogFilesystem::capture(static fn (): bool => ftruncate($handle, 0), $warning)) {
                $error = self::fileError('replace', $warning);
                throw $error;
            }
        }
    }

    private function reachesLimit(int $size, int $incomingBytes): bool
    {
        // An empty log can accept its first record even if the record alone exceeds the cap.
        return $size > 0 && $size >= $this->section->maxBytes() - $incomingBytes;
    }

    /** @param array<int, string> $archives Archive paths keyed by archive number. */
    private static function moveFiles(string $active, array $archives): void
    {
        $oldest = count($archives);
        self::changeArchive(
            'prune',
            // phpcs:disable WordPress.WP.AlternativeFunctions.rename_rename,WordPress.WP.AlternativeFunctions.unlink_unlink -- appends and rotates under flock on the inode it just opened; WP_Filesystem has no lock, fstat or inode check and may need FTP credentials a log write cannot ask for
            static fn (): bool => !is_file($archives[$oldest]) || unlink($archives[$oldest])
        );
        for ($n = $oldest - 1; $n >= 1; $n--) {
            self::changeArchive(
                'archive',
                static fn (): bool => !is_file($archives[$n]) || rename($archives[$n], $archives[$n + 1])
            );
        }
        self::changeArchive('active', static fn (): bool => rename($active, $archives[1]));
            // phpcs:enable WordPress.WP.AlternativeFunctions.rename_rename,WordPress.WP.AlternativeFunctions.unlink_unlink
    }

    /** @param callable(): bool $change A native prune or move, including any existence probe. */
    private static function changeArchive(string $operation, callable $change): void
    {
        if (!LogFilesystem::capture($change, $warning)) {
            $error = self::fileError($operation, $warning);
            throw $error;
        }
        // A warned existence probe skips that archive but still permits a normal rotation.
        if ($warning !== null) {
            Diagnostic::write(self::fileError($operation, $warning));
        }
    }

    private static function fileError(string $operation, ?ErrorException $warning): PackageError
    {
        return new PackageError(
            'LOG_ROTATION_FAILED',
            \esc_html('log.rotation.' . $operation),
            'A log file could not be moved or pruned.',
            'Check the directory and archive permissions.',
            $warning
        );
    }
}
