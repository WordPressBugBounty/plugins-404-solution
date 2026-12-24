<?php
/** The typed failures the file log reports for its append and fallback work. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ErrorException;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** Builds and reports the package errors of writing a log line, so every writer names a failure the same way. */
final class LogFailure
{
    /** The local log line could not be stored; the operation names the failed step (`open`, `lock`, `write`, ...). */
    public static function append(string $operation, ?ErrorException $warning): PackageError
    {
        return new PackageError(
            'LOG_APPEND_FAILED',
            \esc_html('log.file.' . $operation),
            'The local log line could not be stored.',
            'Check the permissions and free space for the log directory.',
            $warning
        );
    }

    /** Write a failed log operation to the package diagnostics, wrapping anything that is not already a PackageError. */
    public static function diagnose(string $operation, Throwable $cause): void
    {
        Diagnostic::write($cause instanceof PackageError ? $cause : new PackageError(
            'LOG_OPERATION_FAILED',
            'log.' . $operation,
            'A log operation failed.',
            'Check the log diagnostics and configuration.',
            $cause
        ));
    }
}
