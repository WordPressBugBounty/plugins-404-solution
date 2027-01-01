<?php
/** Tell when WordPress has lost its database for good, so that work a request can do without stays away from it. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

/** @internal */
final class DroppedHandle
{
    /**
     * Whether WordPress holds no connection and would end the request, in wp_die() or the site's db-error.php, if the
     * next statement cannot open one.
     *
     * Core drops its handle when it cannot reconnect. A drop-in that connects from inside query() has none before its
     * first statement either, and WpdbConnection::query() keeps it from ending the request. LudicrousDB with no servers
     * configured connects the way core does.
     */
    public static function nextStatementMayEndRequest(): bool
    {
        global $wpdb;
        if (!is_object($wpdb) || !property_exists($wpdb, 'dbh') || ($wpdb->dbh ?? null) !== null) {
            return false;
        }
        return !RoutingDropIn::handles($wpdb) || (is_a($wpdb, 'LudicrousDB') && empty($wpdb->ludicrous_servers));
    }
}
