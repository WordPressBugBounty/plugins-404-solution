<?php
/** What HyperDB and LudicrousDB need because they connect from inside query(), routed by the statement. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use mysqli;

/** @internal */
final class RoutingDropIn
{
    /** Either may be subclassed by a host. Neither class exists on a site without that drop-in. */
    public static function handles(object $db): bool
    {
        return is_a($db, 'hyperdb') || is_a($db, 'LudicrousDB');
    }

    /** Whether the drop-in's last statement got a connection at all. */
    public static function connected(object $db): bool
    {
        return ($db->dbh ?? null) instanceof mysqli;
    }

    /**
     * Ask for the link $sql routes to, which is the only way these classes open one. Their check_connection() either
     * pings or asks db_connect() with no statement, and opens nothing.
     */
    public static function reconnect(object $db, string $sql): bool
    {
        if (is_a($db, 'LudicrousDB') && empty($db->ludicrous_servers)) {
            // With no servers configured it falls back to core's connect with bail allowed, which hands the request
            // to the site's db-error.php and ends it. Make that same connection with bail off.
            $connect = \Closure::bind(function (): bool {
                return (bool) \wpdb::db_connect(false);
            }, $db, \wpdb::class);
            return $connect();
        }
        return $db->db_connect($sql) instanceof mysqli;
    }

    /**
     * Close every link the server has closed, so the drop-in opens a new one for the next statement. Left open, a dead
     * link is handed out again: by HyperDB and LudicrousDB 4.x with no servers configured, and by LudicrousDB 5.3 always.
     */
    public static function discardLostLinks(object $db): void
    {
        if (!self::handles($db)) {
            return;
        }
        // $db->dbh is usually one of the routed links, and a closed link no longer says that it was lost: ask first.
        $current = self::loss($db->dbh ?? null, 'database.disconnect');
        foreach ((array) ($db->dbhs ?? []) as $name => $link) {
            if (self::loss($link, 'database.disconnect') !== null) {
                $db->disconnect($name);
            }
        }
        if ($current !== null) {
            $db->dbh = null;
        }
    }

    /**
     * Hold a checked operation to reporting a statement's failure, until the returned closure is called:
     *
     * - a connection that cannot be opened is returned, not sent to wp_die() by the drop-in's bail() on a site that
     *   shows database errors;
     * - LudicrousDB 5.3 cannot send a lost statement again on the same link, which it does until PHP runs out of
     *   memory. Its query filter runs at the start of each of those calls. Before the first, nothing has been sent,
     *   so a link found dead there is only closed.
     *
     * @return \Closure Restores the drop-in.
     */
    public static function guard(object $db, string $name): \Closure
    {
        $shown = $db->hide_errors();
        $resend = null;
        if (is_a($db, 'LudicrousDB')) {
            $entered = false;
            $resend = static function ($query) use ($db, $name, &$entered) {
                $lost = self::loss($db->dbh ?? null, $name);
                if ($lost !== null) {
                    self::discardLostLinks($db);
                    if ($entered) {
                        throw $lost;
                    }
                }
                $entered = true;
                return $query;
            };
            \add_filter('query', $resend, PHP_INT_MAX, 1);
        }
        return static function () use ($db, $shown, $resend): void {
            if ($resend !== null) {
                \remove_filter('query', $resend, PHP_INT_MAX);
            }
            $db->show_errors($shown);
        };
    }

    /** The lost connection the driver last reported on this link, or null. */
    private static function loss($link, string $name): ?DatabaseError
    {
        if (!$link instanceof mysqli) {
            return null;
        }
        try {
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- reads the driver error number, SQLSTATE and message of wpdb's own mysqli handle to classify a lost connection, which wpdb does not expose
            $number = mysqli_errno($link);
            if (!$number) {
                return null;
            }
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_error,WordPress.DB.RestrictedFunctions.mysql_mysqli_sqlstate -- reads the driver error number, SQLSTATE and message of wpdb's own mysqli handle to classify a lost connection, which wpdb does not expose
            $error = ErrorClassifier::classify(\esc_html($name), mysqli_error($link), $number, mysqli_sqlstate($link));
        } catch (\Error $closed) {
            // A closed mysqli object has no driver diagnostics, and nothing left to close.
            return null;
        }
        return $error->kind === DatabaseError::CONNECTION_LOST ? $error : null;
    }
}
