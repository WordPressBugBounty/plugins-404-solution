<?php
/** The result sets a multi-result statement left queued on wpdb's mysqli handle. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use mysqli;
use Throwable;

/** @internal */
final class PendingResults
{
    /**
     * Drain what a mysqli handle still queues, before the operation that asked for it sends anything.
     * A healthy handle, or any other adapter, costs one predicate call.
     *
     * @throws DatabaseError OUT_OF_SYNC when the queue cannot be drained.
     */
    public static function settle(object $db, string $name): void
    {
        $handle = $db->dbh ?? null;
        if (!$handle instanceof mysqli || !self::queued($handle)) {
            return;
        }
        try {
            $drained = self::drain($db);
            $cause = null;
        } catch (Throwable $native) {
            $drained = false;
            $cause = $native;
        }
        if ($drained) {
            return;
        }
        if ($cause !== null) {
            // The typed error never retains a native message, so the driver's own failure is kept as a diagnostic.
            Diagnostic::write(new PackageError('DATABASE_DRAIN_FAILED', $name, 'Could not drain the pending database results.',
                'Check the plugin or drop-in that left a multi-result statement unread on the connection.', $cause));
        }
        $pending = ErrorClassifier::classify($name, 'Commands out of sync', 2014, 'HY000');
        throw $pending;
    }

    /** Whether the handle has a result set after the current one. A closed handle has none to drain. */
    private static function queued(mysqli $handle): bool
    {
        try {
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_more_results -- asks wpdb's own mysqli handle whether a multi-result statement was abandoned, which wpdb does not expose
            return (bool) @mysqli_more_results($handle);
        } catch (\Error $closed) {
            return false;
        }
    }

    /** Clear pending results before a retry, without handing an unbounded queue to wpdb::flush(). */
    public static function drain(object $db): bool
    {
        return MysqliReports::withoutErrorWarnings(static function () use ($db): bool {
            $handle = $db->dbh ?? null;
            if ($handle instanceof mysqli) {
                for ($i = 1; ; $i++) {
                    // phpcs:disable WordPress.DB.RestrictedFunctions.mysql_mysqli_more_results,WordPress.DB.RestrictedFunctions.mysql_mysqli_next_result,WordPress.DB.RestrictedFunctions.mysql_mysqli_store_result -- drains the pending result sets of wpdb's own handle in a bounded loop before a retry, which wpdb::flush() does not bound
                    $result = mysqli_store_result($handle);
                    if ($result instanceof \mysqli_result) {
                        $result->free();
                    }
                    if (!mysqli_more_results($handle)) {
                        break;
                    }
                    if ($i === 64 || !@mysqli_next_result($handle)) {
                    // phpcs:enable WordPress.DB.RestrictedFunctions.mysql_mysqli_more_results,WordPress.DB.RestrictedFunctions.mysql_mysqli_next_result,WordPress.DB.RestrictedFunctions.mysql_mysqli_store_result
                        return false;
                    }
                }
            }
            $db->flush();
            return true;
        });
    }
}
