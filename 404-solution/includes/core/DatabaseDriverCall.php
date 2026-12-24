<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The plugin's only caller of wpdb's statement methods.
 *
 * wpdb::print_error() records a failed statement in last_error and
 * $EZSQL_ERROR, then calls error_log() unless the connection's
 * suppress_errors flag is set. A host that lists error_log in
 * disable_functions turns that call into a thrown Error on PHP 8 (a warning
 * on PHP 7.4), so an ordinary infrastructure failure (a read-only replica,
 * a missing table, a lost connection) becomes a fatal in whichever plugin
 * line issued the statement, before that line can read last_error.
 *
 * Every plugin statement therefore runs through this class, which sets
 * suppress_errors for the duration of one call only when the core printer
 * cannot run, and restores the flag the connection had before. The return
 * value, last_error and $EZSQL_ERROR are exactly what wpdb produced, so a
 * caller reads a failure the same way on every host. Where error_log() is
 * available nothing changes and core keeps writing its usual error line.
 *
 * The scope is per call on purpose. Setting suppress_errors once at boot
 * would also silence core's and other plugins' statements on hosts where
 * their errors still reach the PHP error log.
 *
 * Callers pass the connection they would have called and exactly the
 * arguments they would have passed, so a drop-in, a test double or a
 * strict mock sees the same call it always did.
 */
class ABJ404_Solution_DatabaseDriverCall {

    /** The wpdb fields every statement overwrites: what callers read about the statement they ran. */
    private const RESULT_STATE = array(
        'last_error', 'last_query', 'last_result', 'rows_affected', 'insert_id', 'num_rows',
    );

    /**
     * Run plugin bookkeeping statements on the connection (a mutation's
     * receipt, a session setting put back) without changing what wpdb reports
     * about the statement before them.
     *
     * wpdb records every statement it runs in last_error, last_query,
     * last_result, rows_affected, insert_id and num_rows. Code that reads
     * those after a statement (the plugin's own, WordPress core's or another
     * plugin's) must see that statement, never the bookkeeping behind it, so
     * the fields are saved before the bookkeeping runs and written back after
     * it, also when it throws. A field the handle neither declares nor
     * forwards (reads through __get and writes through __set, as a wrapping
     * drop-in does) is left alone; {@see putResultField()} says why.
     *
     * @template T
     * @param object $wpdb The connection the bookkeeping runs on.
     * @param callable(): T $bookkeeping
     * @return T
     */
    public static function preservingResult($wpdb, callable $bookkeeping) {
        $state = self::snapshotResult($wpdb);
        try {
            return $bookkeeping();
        } finally {
            self::restoreResult($wpdb, $state);
        }
    }

    /**
     * Start a question to the server whose refusal is the answer (the
     * transaction ownership probe: RELEASE of a savepoint that exists only
     * inside a transaction). Pair with {@see discardProbeTrace()} once the
     * refusal is known to be that answer.
     *
     * wpdb records a refused statement in last_error, last_query and the
     * global $EZSQL_ERROR list that debug panels (Debug Bar, Query Monitor)
     * show as a database error. An answer given that way would leave a failed
     * statement behind on every ordinary request, and would leave last_error
     * naming the probe for the next code that reads it, such as the cause
     * read after a refused reconnect.
     *
     * @param object $wpdb The connection the probe runs on.
     * @return array{result: array<string,mixed>, errorCount: int|null} What
     *   discardProbeTrace() puts back; errorCount is null when $EZSQL_ERROR
     *   was not set at all.
     */
    public static function beginProbe($wpdb): array {
        $recorded = $GLOBALS['EZSQL_ERROR'] ?? null;
        return array(
            'result' => self::snapshotResult($wpdb),
            'errorCount' => is_array($recorded) ? count($recorded) : null,
        );
    }

    /**
     * Put back what wpdb reported before {@see beginProbe()}, once the probe's
     * refusal was the answer it asked for: the result fields, and the one entry
     * the refusal added to $EZSQL_ERROR. An error that was not the expected
     * answer is never passed here, so it stays visible exactly as wpdb wrote
     * it. When the list grew by anything other than that one entry, something
     * else recorded an error meanwhile and nothing is removed from it.
     *
     * @param object $wpdb The connection the probe ran on.
     * @param array{result: array<string,mixed>, errorCount: int|null} $probe From beginProbe().
     * @return void
     */
    public static function discardProbeTrace($wpdb, array $probe): void {
        self::restoreResult($wpdb, $probe['result']);
        $recorded = $GLOBALS['EZSQL_ERROR'] ?? null;
        if (!is_array($recorded) || count($recorded) !== ($probe['errorCount'] ?? 0) + 1) {
            return;
        }
        if ($probe['errorCount'] === null) {
            unset($GLOBALS['EZSQL_ERROR']);
            return;
        }
        array_pop($recorded);
        $GLOBALS['EZSQL_ERROR'] = $recorded;
    }

    /**
     * What the handle holds in each result field it can hold one in.
     *
     * @param object $wpdb
     * @return array<string,mixed>
     */
    private static function snapshotResult($wpdb): array {
        $state = array();
        foreach (self::RESULT_STATE as $field) {
            $held = self::readResultField($wpdb, $field);
            if ($held['held']) {
                $state[$field] = $held['value'];
            }
        }
        return $state;
    }

    /**
     * @param object $wpdb
     * @param array<string,mixed> $state From snapshotResult().
     * @return void
     */
    private static function restoreResult($wpdb, array $state): void {
        foreach ($state as $field => $value) {
            self::putResultField($wpdb, $field, $value);
        }
    }

    /**
     * Leave an error text in wpdb's last_error: the reason a statement the
     * plugin ran on its own behalf (a session setting, a transaction step)
     * failed, so the caller that reads last_error next sees that reason.
     *
     * @param object $wpdb The connection the caller reads last_error from.
     * @param string $error
     * @return bool False when the handle cannot take the write; nothing was written.
     */
    public static function setLastError($wpdb, string $error): bool {
        return self::putResultField($wpdb, 'last_error', $error);
    }

    /**
     * Name the statement the connection last ran in wpdb's last_query, where
     * the plugin ran it in a form that wpdb would otherwise report as its
     * carrier (a prepared statement's EXECUTE).
     *
     * @param object $wpdb The connection the caller reads last_query from.
     * @param string $query
     * @return bool False when the handle cannot take the write; nothing was written.
     */
    public static function setLastQuery($wpdb, string $query): bool {
        return self::putResultField($wpdb, 'last_query', $query);
    }

    /**
     * What a handle holds in one result field, with whether it holds one at all.
     * A handle holds a field it declares, or one it forwards (reads through
     * __get and writes through __set, as a wrapping drop-in does) that is set
     * on the connection behind it. Nothing else is read: a handle that
     * declares and forwards nothing has no such state to preserve.
     *
     * @param object $wpdb
     * @param string $field One of RESULT_STATE.
     * @return array{held: bool, value: mixed}
     */
    private static function readResultField($wpdb, string $field): array {
        $forwardsFields = method_exists($wpdb, '__get') && method_exists($wpdb, '__set');
        if (property_exists($wpdb, $field) || ($forwardsFields && isset($wpdb->$field))) {
            return array('held' => true, 'value' => $wpdb->$field);
        }
        return array('held' => false, 'value' => null);
    }

    /**
     * The one place the plugin writes a wpdb result field (last_error,
     * last_query, last_result, rows_affected, insert_id, num_rows) onto a
     * handle. WpdbStatementCallsGoThroughDriverCallLintTest fails a write
     * anywhere else.
     *
     * The handle is not always core's wpdb. A wrapping db drop-in forwards
     * reads to the connection it wraps through __get and may declare no
     * __set. Assigning a field such a handle neither declares nor can set
     * creates a dynamic property: deprecated since PHP 8.2 (an Error in
     * PHP 9), and the new property shadows __get from then on, so the handle
     * stops reporting the connection's live value (KD-559, KD-563). A handle
     * that cannot take the write is left untouched and the caller is told.
     *
     * @param object $wpdb
     * @param string $field One of RESULT_STATE.
     * @param mixed $value
     * @return bool Whether the field now holds the value on the handle.
     */
    private static function putResultField($wpdb, string $field, $value): bool {
        if (!is_object($wpdb) || (!property_exists($wpdb, $field) && !method_exists($wpdb, '__set'))) {
            return false;
        }
        $wpdb->$field = $value;
        return true;
    }

    /**
     * wpdb::query() with the caller's own arguments, forwarded unchanged.
     *
     * @param object $wpdb The connection the caller would have called.
     * @param string $query
     * @return int|bool
     */
    public static function query($wpdb, $query) {
        return self::run($wpdb, static fn($connection) => $connection->query($query));
    }

    /**
     * wpdb::get_var() with the caller's own arguments, forwarded unchanged:
     * only the arguments the caller passed reach wpdb.
     *
     * @param object $wpdb The connection the caller would have called.
     * @param string|null $query
     * @param int $x
     * @param int $y
     * @return string|null The provider's exact value, including empty strings
     *   from compatible connection adapters; this boundary does not normalize it.
     */
    public static function getVar($wpdb, $query = null, $x = 0, $y = 0) {
        $passed = func_num_args() - 1;
        return self::run($wpdb, static function ($connection) use ($query, $x, $y, $passed) {
            if ($passed >= 3) {
                return $connection->get_var($query, $x, $y);
            }
            if ($passed === 2) {
                return $connection->get_var($query, $x);
            }
            return $passed === 1 ? $connection->get_var($query) : $connection->get_var();
        });
    }

    /**
     * Read one scalar on the primary connection selected by a routing drop-in.
     *
     * Named-lock reads must stay on the writer connection because the lock is
     * owned by that physical connection and the guarded mutation follows it.
     * HyperDB and LudicrousDB expose equivalent preference methods; ordinary
     * wpdb has neither and therefore keeps its normal routing unchanged.
     *
     * @param object $wpdb The connection the caller would have called.
     * @param string $query
     * @return mixed The provider's exact scalar value.
     */
    public static function getPrimaryVar($wpdb, string $query) {
        if (is_object($wpdb)) {
            // A forwarding __call makes other names appear callable too.
            if (method_exists($wpdb, 'send_reads_to_primaries') && is_callable(array($wpdb, 'send_reads_to_primaries'))) {
                $wpdb->send_reads_to_primaries();
            } elseif (method_exists($wpdb, 'send_reads_to_masters') && is_callable(array($wpdb, 'send_reads_to_masters'))) {
                $wpdb->send_reads_to_masters();
            }
        }
        return self::getVar($wpdb, $query);
    }

    /**
     * Read one scalar on an already-owned connection without reconnect or
     * recovery. Lock identity and guarded native option writes must observe
     * this connection, even before the service graph is available. Failed
     * reads never authorize work: a driver error, or a value that is not a
     * string, reads as null.
     *
     * @param object $wpdb The connection the caller would have called.
     * @param string $query
     * @return string|null Null when the value or its query could not be read.
     */
    public static function getCheckedVar($wpdb, string $query): ?string {
        $value = self::getVar($wpdb, $query);
        $error = $wpdb->last_error ?? '';
        return is_string($error) && $error === '' && is_string($value) ? $value : null;
    }

    /**
     * wpdb::get_row() with the caller's own arguments, forwarded unchanged:
     * only the arguments the caller passed reach wpdb.
     *
     * @param object $wpdb The connection the caller would have called.
     * @param string|null $query
     * @param string $output
     * @param int $y
     * @return array<mixed>|object|null
     * @phpstan-param 'OBJECT'|'ARRAY_A'|'ARRAY_N' $output
     * @phpstan-param int<0, max> $y
     * @phpstan-return (
     *     $query is non-falsy-string
     *         ? (
     *             $output is 'OBJECT'
     *                 ? stdClass|null
     *                 : (
     *                     $output is 'ARRAY_A'
     *                         ? array<array-key, mixed>|null
     *                         : (
     *                             $output is 'ARRAY_N'
     *                                 ? list<mixed>|null
     *                                 : null
     *                         )
     *                 )
     *         )
     *         : null
     * )
     */
    public static function getRow($wpdb, $query = null, $output = OBJECT, $y = 0) {
        $passed = func_num_args() - 1;
        return self::run($wpdb, static function ($connection) use ($query, $output, $y, $passed) {
            if ($passed >= 3) {
                return $connection->get_row($query, $output, $y);
            }
            if ($passed === 2) {
                return $connection->get_row($query, $output);
            }
            return $passed === 1 ? $connection->get_row($query) : $connection->get_row();
        });
    }

    /**
     * wpdb::get_results() with the caller's own arguments, forwarded
     * unchanged: only the arguments the caller passed reach wpdb.
     *
     * @param object $wpdb The connection the caller would have called.
     * @param string|null $query
     * @param string $output
     * @return array<mixed>|object|null
     * @phpstan-param 'OBJECT'|'OBJECT_K'|'ARRAY_A'|'ARRAY_N' $output
     * @phpstan-return (
     *     $query is non-falsy-string
     *         ? (
     *             $output is 'OBJECT'
     *                 ? list<stdClass>|null
     *                 : (
     *                     $output is 'OBJECT_K'
     *                         ? array<array-key, stdClass>
     *                         : (
     *                             $output is 'ARRAY_A'
     *                                 ? list<array<array-key, mixed>>
     *                                 : (
     *                                     $output is 'ARRAY_N'
     *                                         ? list<list<mixed>>
     *                                         : null
     *                                 )
     *                         )
     *                 )
     *         )
     *         : null
     * )
     */
    public static function getResults($wpdb, $query = null, $output = OBJECT) {
        $passed = func_num_args() - 1;
        return self::run($wpdb, static function ($connection) use ($query, $output, $passed) {
            if ($passed >= 2) {
                return $connection->get_results($query, $output);
            }
            return $passed === 1 ? $connection->get_results($query) : $connection->get_results();
        });
    }

    /**
     * wpdb::get_col() with the caller's own arguments, forwarded unchanged:
     * only the arguments the caller passed reach wpdb.
     *
     * @param object $wpdb The connection the caller would have called.
     * @param string|null $query
     * @param int $x
     * @return array<mixed> The provider's exact keys and values, without list
     *   normalization or removal of empty values from compatible adapters.
     */
    public static function getCol($wpdb, $query = null, $x = 0) {
        $passed = func_num_args() - 1;
        return self::run($wpdb, static function ($connection) use ($query, $x, $passed) {
            if ($passed >= 2) {
                return $connection->get_col($query, $x);
            }
            return $passed === 1 ? $connection->get_col($query) : $connection->get_col();
        });
    }

    /**
     * Open a suppression scope that outlives one statement, for the query
     * pipeline that retries and repairs inside one window. Pair every call
     * with {@see restorePrinter()} in a finally block.
     *
     * @param mixed $wpdb
     * @param bool $suppressEvenWhenPrinterCanRun True when the caller reports
     *   the error itself and does not want core's line as well.
     * @return array{opened: bool, previous: bool} The token restorePrinter() needs.
     */
    public static function suppressPrinter($wpdb, bool $suppressEvenWhenPrinterCanRun = false): array {
        $opened = is_object($wpdb) && method_exists($wpdb, 'suppress_errors')
            && ($suppressEvenWhenPrinterCanRun || !self::corePrinterCanRun());
        $previous = $opened ? (bool)$wpdb->suppress_errors(true) : false;
        return array('opened' => $opened, 'previous' => $previous);
    }

    /**
     * Close a scope opened by {@see suppressPrinter()}.
     *
     * @param mixed $wpdb
     * @param array{opened: bool, previous: bool} $token
     * @return void
     */
    public static function restorePrinter($wpdb, array $token): void {
        if ($token['opened'] && is_object($wpdb) && method_exists($wpdb, 'suppress_errors')) {
            $wpdb->suppress_errors($token['previous']);
        }
    }

    /**
     * Whether wpdb::print_error() can reach error_log() on this host.
     *
     * @return bool
     */
    public static function corePrinterCanRun(): bool {
        return PhpRuntime::isFunctionAvailable('error_log');
    }

    /**
     * Run one statement on the connection inside a per-call printer scope.
     *
     * @template T
     * @param object $wpdb
     * @param callable(wpdb): T $statement
     * @return T
     */
    private static function run($wpdb, callable $statement) {
        /** @var wpdb $connection Core's wpdb, a drop-in subclass, or a double with its methods. */
        $connection = $wpdb;
        $token = self::suppressPrinter($connection);
        try {
            return $statement($connection);
        } finally {
            self::restorePrinter($connection, $token);
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseDriverCall::class);
}
