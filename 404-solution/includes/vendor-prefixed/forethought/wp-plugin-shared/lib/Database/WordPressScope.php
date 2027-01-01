<?php
/** Keep WordPress's own statements on the pinned native session. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

/**
 * Probe the pinned session late in the query filter, after earlier callbacks have run.
 *
 * MysqliReports::disconnectGuard() covers loss after the probe, under any database class. A routing drop-in can
 * replace a dead connection before it sends, so the known ones are also asked which connection they chose.
 *
 * @internal
 */
final class WordPressScope
{
    private \Closure $filter;
    private ?\Closure $removeDispatchGuard = null;

    /**
     * Use transaction() or ddl(). Only the runner of an earlier release, held by a request that began before the plugin
     * was updated, constructs a scope from outside. $guarded says the caller restores mysqli's report mode afterwards,
     * so the scope may set it. The earliest runners pass nothing and restore nothing, so theirs stays as it was.
     */
    public function __construct(NativeSession $session, string $name, bool $guarded = false)
    {
        $this->filter = static function ($query) use ($session, $name, $guarded) {
            $session->probe(WpdbConnection::current($name), $name);
            if ($guarded) {
                // A nested checked call can temporarily clear this bit before entering its query filter.
                // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_report -- re-arms mysqli's error report mode on the connection that runs the query, because a nested checked call clears it and wpdb has no API for report mode
                mysqli_report(MYSQLI_REPORT_ERROR);
            }
            return $query;
        };
        \add_filter('query', $this->filter, PHP_INT_MAX, 1);
    }

    /** Hold every WordPress statement of a transaction to the pinned connection, a router's choice included. */
    public static function transaction(NativeSession $pin, string $name): self
    {
        $db = WpdbConnection::current($name);
        $scope = new self($pin, $name, $pin->handle() instanceof \mysqli);
        // Either may be subclassed by a host. Neither class exists on a site without that drop-in.
        if (is_a($db, 'hyperdb')) {
            $scope->removeDispatchGuard = self::guardHyperDb($db, $pin, $name);
        } elseif (is_a($db, 'LudicrousDB')) {
            $scope->removeDispatchGuard = self::beforeLudicrousDbSends($db,
                static function (string $query) use ($db, $pin, $name) {
                    self::assertLudicrousRoute($db, $query, $pin, $name);
                    return null;
                });
        }
        return $scope;
    }

    /**
     * Guard core's send or a known routing adapter's own dispatch point for opaque DDL.
     *
     * Returns null for any other database class or handle: another drop-in's query() override sends where the
     * package cannot see, so no probe or connection check applies and only the caller's disconnect guard does.
     * Refusing the call instead left sites with Query Monitor's drop-in or a database cache unable to create or
     * upgrade their tables.
     */
    public static function ddl(NativeSession $pin, string $name): ?self
    {
        $db = WpdbConnection::current($name);
        $dispatch = $db instanceof \wpdb ? (new \ReflectionMethod($db, 'query'))->getDeclaringClass()->getName() : '';
        if (!$pin->handle() instanceof \mysqli || !in_array($dispatch, [\wpdb::class, 'hyperdb', 'LudicrousDB'], true)) {
            return null;
        }
        $scope = new self($pin, $name, $pin->handle() instanceof \mysqli);
        if ($dispatch === 'hyperdb') {
            $scope->removeDispatchGuard = self::guardHyperDb($db, $pin, $name);
        } elseif ($dispatch === 'LudicrousDB') {
            $scope->removeDispatchGuard = self::guardLudicrousDb($db, $pin, $name);
        }
        return $scope;
    }

    /** Check the routed connection before the first non-null callback stops HyperDB's chain. */
    private static function guardHyperDb(object $db, NativeSession $pin, string $name): \Closure
    {
        $group = 'statement_before_query';
        $guard = static function (object $routed) use ($pin, $name): void {
            $pin->assertUsable($routed, $name);
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_report -- re-arms mysqli's error report mode on the connection that runs the query, because a nested checked call clears it and wpdb has no API for report mode
            mysqli_report(MYSQLI_REPORT_ERROR);
        };
        // A string key: HyperDB's own callbacks sit under integers, which an object id could collide with.
        $key = 'forethought_pin_' . spl_object_id($guard);
        $db->hyper_callbacks[$group] = [$key => $guard] + ($db->hyper_callbacks[$group] ?? []);
        return static function () use ($db, $group, $key): void {
            unset($db->hyper_callbacks[$group][$key]);
        };
    }

    /** Preserve LudicrousDB's DDL boolean and leave discovery results to the adapter. */
    private static function guardLudicrousDb(object $db, NativeSession $pin, string $name): \Closure
    {
        return self::beforeLudicrousDbSends($db, static function (string $query) use ($db, $pin, $name) {
            if (preg_match('/^\s*(create|alter|truncate|drop)\s/i', $query) !== 1) {
                if (in_array(Reporting::verb($query), TransactionRules::DDL, true)) {
                    $unsupported = self::unsupportedDdl($name);
                    throw $unsupported;
                }
                return null;
            }
            self::assertLudicrousRoute($db, $query, $pin, $name);
            $pin->query($name, $query);
            return true;
        });
    }

    /**
     * Ask for the connection first, as query() is about to: LudicrousDB turns error reporting off there and replaces
     * a dead one. The query is the only argument every release takes; through 5.3.0 a leading false reads as no
     * query, and the answer is false for a healthy connection.
     */
    private static function assertLudicrousRoute(object $db, string $query, NativeSession $pin, string $name): void
    {
        if ($db->db_connect($query) !== $pin->handle()) {
            $pin->poison($name);
        }
        $pin->assertUsable($db, $name);
    }

    /** Run $decide as the last pre_query callback for this connection, unless an earlier one already answered. */
    private static function beforeLudicrousDbSends(object $db, \Closure $decide): \Closure
    {
        $guard = static function ($result, $query, object $connection) use ($db, $decide) {
            if ($result !== null || $connection !== $db || !is_string($query)) {
                return $result;
            }
            return $decide($query);
        };
        \add_filter('pre_query', $guard, PHP_INT_MAX, 3);
        return static function () use ($guard): void {
            \remove_filter('pre_query', $guard, PHP_INT_MAX);
        };
    }

    private static function unsupportedDdl(string $name): DatabaseError
    {
        return DatabaseError::unclassified($name, 'DATABASE_OPAQUE_DDL_UNSUPPORTED',
            'This schema statement cannot run inside a WordPress call.', 'Send it with write() instead.');
    }

    /** Remove the scoped hooks. Safe to call more than once. */
    public function close(): void
    {
        \remove_filter('query', $this->filter, PHP_INT_MAX);
        if ($this->removeDispatchGuard !== null) {
            ($this->removeDispatchGuard)();
            $this->removeDispatchGuard = null;
        }
    }
}
