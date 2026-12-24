<?php
/** Keep mysqli's own error reports from reaching PHP error handlers before the package has classified them. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

/** @internal */
final class MysqliReports
{
    /**
     * Interrupt mysqli before wpdb can replay a lost statement, preserving wpdb's ordinary error returns.
     *
     * It watches the driver, so it holds whichever class sends: a drop-in that hands query() on to wpdb has
     * core's replay under it too. A PDO handle runs $operation as it is.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function disconnectGuard(object $pin, string $name, callable $operation)
    {
        if (!$pin instanceof \mysqli) {
            return $operation();
        }
        // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_driver -- report_mode on wpdb's own mysqli driver decides whether a lost connection warns or throws, and wpdb has no API for it
        $driver = new \mysqli_driver();
        $mode = $driver->report_mode;
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- classifies mysqli's own driver warning for one query and hands every other diagnostic to the previous handler
        $previous = set_error_handler(static function (int $severity, string $message, ...$context) use ($pin, $name, &$previous) {
            if ($severity === E_WARNING) {
                $error = self::reportedDriverError($pin, $name, $message);
                if ($error !== null) {
                    if ($error->kind === DatabaseError::CONNECTION_LOST) {
                        throw $error;
                    }
                    return true;
                }
            }
            return $previous === null ? false : $previous($severity, $message, ...$context);
        }, E_ALL);
        $driver->report_mode = MYSQLI_REPORT_ERROR;
        try {
            return $operation();
        } finally {
            $driver->report_mode = $mode;
            restore_error_handler();
        }
    }

    /** Match mysqli's formatted driver report before consuming a warning. */
    private static function reportedDriverError(object $pin, string $name, string $message): ?DatabaseError
    {
        try {
            // phpcs:disable WordPress.DB.RestrictedFunctions.mysql_mysqli_errno,WordPress.DB.RestrictedFunctions.mysql_mysqli_error,WordPress.DB.RestrictedFunctions.mysql_mysqli_sqlstate -- reads the driver error number, SQLSTATE and message of wpdb's own mysqli handle to classify a lost connection, which wpdb does not expose
            $number = @mysqli_errno($pin);
            if (!$number) {
                return null;
            }
            $state = mysqli_sqlstate($pin);
            if (strpos($message, '(' . $state . '/' . $number . '): ') === false) {
                return null;
            }
            return ErrorClassifier::classify(\esc_html($name), mysqli_error($pin), $number, $state);
            // phpcs:enable WordPress.DB.RestrictedFunctions.mysql_mysqli_errno,WordPress.DB.RestrictedFunctions.mysql_mysqli_error,WordPress.DB.RestrictedFunctions.mysql_mysqli_sqlstate
        } catch (\Error $closed) {
            // A closed mysqli object has no driver diagnostics for the warning.
            return null;
        }
    }

    /**
     * Prevent non-strict mysqli errors from reaching PHP error handlers before classification.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function withoutErrorWarnings(callable $operation)
    {
        // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_driver -- report_mode on wpdb's own mysqli driver decides whether a lost connection warns or throws, and wpdb has no API for it
        $driver = class_exists(\mysqli_driver::class, false) ? new \mysqli_driver() : null;
        $mode = $driver->report_mode ?? 0;
        if ($driver === null || ($mode & (MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT)) !== MYSQLI_REPORT_ERROR) {
            return $operation();
        }
        $driver->report_mode = $mode & ~MYSQLI_REPORT_ERROR;
        try {
            return $operation();
        } finally {
            $driver->report_mode = $mode;
        }
    }
}
