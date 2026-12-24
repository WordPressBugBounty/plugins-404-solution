<?php
/** Contain PHP diagnostics emitted by the log's native file operations. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ErrorException;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** @internal */
final class LogFilesystem
{
    /**
     * Run only native file work in this scope. Preserve its return value for checked writes.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function capture(callable $operation, ?ErrorException &$warning)
    {
        $warning = null;
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scopes a handler around one native file call to capture its warning, then restores the previous handler
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            // A failed open can first emit the specific restriction, then a generic stream warning.
            $warning = $warning ?? new ErrorException($message, $severity, $severity);
            return true;
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Read current metadata with a quiet result for an absent file.
     *
     * @return array|false
     */
    public static function stat(string $path, ?ErrorException &$warning)
    {
        clearstatcache(true, $path);
        return self::capture(static fn () => file_exists($path) ? stat($path) : false, $warning);
    }

    /** @param resource $handle A log handle whose operation has already completed. */
    public static function close($handle): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- appends and rotates under flock on the inode it just opened; WP_Filesystem has no lock, fstat or inode check and may need FTP credentials a log write cannot ask for
        $closed = self::capture(static fn (): bool => fclose($handle), $warning);
        if (!$closed || $warning !== null) {
            Diagnostic::write(new PackageError(
                'LOG_OPERATION_FAILED',
                'log.file.close',
                'The local log handle could not be closed cleanly.',
                'Check the local log permissions and filesystem.',
                $warning
            ));
        }
    }
}
