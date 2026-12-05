<?php
/** Contain PHP diagnostics emitted by the log's native file operations. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ErrorException;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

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
