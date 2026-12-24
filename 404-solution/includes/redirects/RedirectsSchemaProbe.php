<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Schema probes for the redirects tables, shared by the denormalized-column
 * chunk resolver and the logs_hits write-back. The min_log_id backfill asks the
 * same requested_url index question about the log table.
 *
 * The first two callers run under budgets: the write-back supplies a lease-renewing
 * beforeQuery callback, the chunk resolver supplies none. Every probe takes
 * that callback. Required table and column probes report failures through an
 * out parameter instead of
 * throwing, and turns "query did not succeed" into an explicit error so a
 * malformed or timed-out result is never read as "column or table absent".
 * The one exception to "instead of throwing": a probe that times out under a
 * budget raises {@see ABJ404_Solution_DatabaseQueryTimeoutException}, so the
 * resumable caller yields and retries the unit rather than abandoning it.
 * Optional index metadata only decides whether to emit a performance hint;
 * unreadable metadata keeps the rollup join available without that hint.
 *
 * Stateless: nothing is memoized here. A caller that wants a stable view
 * across one pass keeps the returned set itself, so a later request
 * rediscovers a schema that changed in between.
 * @phpstan-import-type QueryOptions from ABJ404_Solution_DatabaseQueryInterface
 */
class ABJ404_Solution_RedirectsSchemaProbe {

    /**
     * Lowercased column-name set of the redirects table via one SHOW COLUMNS.
     *
     * Honors the caller's lease/budget callback: beforeQuery runs immediately
     * before the query and supplies its query options. Failures are reported
     * through $error, never thrown, and yield an empty set so every
     * column-presence check degrades to "absent" (the safe schema-drift
     * fallback: skip the write or omit the column).
     *
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param string $redirectsTable Fully-qualified redirects table name.
     * @param (callable(): QueryOptions)|null $beforeQuery
     * @param-out string $error Empty on success, otherwise the failure cause.
     * @return array<string,bool>
     */
    public static function columnSet(
        ABJ404_Solution_DatabaseCore $dbCore,
        string $redirectsTable,
        ?callable $beforeQuery = null,
        ?string &$error = null
    ): array {
        $error = '';
        if ($beforeQuery !== null) {
            $queryOptions = $beforeQuery();
            if (!is_array($queryOptions)) {
                $error = 'before_query must return query options.';
                return array();
            }
            $queryOptions['log_errors'] = false;
        } else {
            $queryOptions = array('log_errors' => false);
        }
        $result = $dbCore->queryAndGetResults('SHOW COLUMNS FROM ' . $redirectsTable, $queryOptions);
        self::yieldOnBudgetedTimeout($result, $beforeQuery, 'The redirects column probe');
        $lastError = isset($result['last_error']) && is_scalar($result['last_error'])
            ? trim((string)$result['last_error']) : '';
        if ($lastError !== '') {
            $error = $lastError;
            return array();
        }
        if (!empty($result['timed_out'])) {
            $error = 'Database query timed out.';
            return array();
        }
        if (!array_key_exists('query_succeeded', $result) || $result['query_succeeded'] !== true) {
            $error = 'Database query failed without an error message.';
            return array();
        }
        return self::columnSetFromResult($result);
    }

    /**
     * Whether the optional requested_url performance hint names a usable index.
     * Unreadable metadata or invalid callback output simply omits the hint; the
     * URL lookup itself remains available. A supplied callback runs immediately
     * before the metadata query, and any callback exception keeps its caller's
     * normal lease and budget behavior.
     *
     * @param ABJ404_Solution_DatabaseQueryInterface $dbCore
     * @param string $table Fully-qualified logs_hits or logsv2 table name.
     * @param (callable(): QueryOptions)|null $beforeQuery
     */
    public static function requestedUrlIndexIsOptimizerUsable(
        ABJ404_Solution_DatabaseQueryInterface $dbCore,
        string $table,
        ?callable $beforeQuery = null
    ): bool {
        $queryOptions = array();
        if ($beforeQuery !== null) {
            $queryOptions = $beforeQuery();
            if (!is_array($queryOptions)) {
                return false;
            }
        }
        $indexes = (new ABJ404_Solution_TableIndexDefinitions($dbCore))->readLive($table, $queryOptions);
        $index = $indexes['requested_url'] ?? null;
        $firstColumn = $index['columns'][0] ?? array();
        return is_array($index)
            && ABJ404_Solution_TableIndexDefinitions::isDescribable($index)
            && ABJ404_Solution_TableIndexDefinitions::isOptimizerUsable($index)
            && strtolower($firstColumn['column'] ?? '') === 'requested_url';
    }

    /**
     * A probe that ran out of time says nothing about the schema. Under a
     * budget (the caller supplied a beforeQuery callback) the caller is a
     * resumable unit, so the timeout is raised as a typed exception it can
     * yield on; an unbudgeted caller keeps the out-parameter error path.
     *
     * @param array<string,mixed> $result A queryAndGetResults() result.
     * @param (callable(): QueryOptions)|null $beforeQuery
     * @throws ABJ404_Solution_DatabaseQueryTimeoutException When budgeted and timed out.
     */
    private static function yieldOnBudgetedTimeout(array $result, ?callable $beforeQuery, string $operation): void {
        if ($beforeQuery !== null) {
            ABJ404_Solution_DatabaseQueryTimeoutException::throwIfTimedOut($result, $operation);
        }
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,bool>
     */
    private static function columnSetFromResult(array $result): array {
        $set = array();
        foreach (is_array($result['rows'] ?? null) ? $result['rows'] : array() as $row) {
            if (!is_array($row)) { continue; }
            foreach ($row as $key => $value) {
                if (strtolower((string)$key) === 'field' && is_scalar($value)) {
                    $set[strtolower((string)$value)] = true;
                    break;
                }
            }
        }
        return $set;
    }

    /**
     * Whether a plugin table exists, probed with SHOW TABLES LIKE through the
     * centralized DAO with error logging off, so an absent table on a
     * stripped install is a clean "false" rather than a logged failure.
     *
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param string $tableToken Table placeholder such as {wp_abj404_logs_hits}.
     * @param (callable(): QueryOptions)|null $beforeQuery
     * @param-out string $error Empty when the probe ran, otherwise the failure cause.
     */
    public static function tableExists(
        ABJ404_Solution_DatabaseCore $dbCore,
        string $tableToken,
        ?callable $beforeQuery,
        ?string &$error
    ): bool {
        $error = '';
        $queryOptions = array('log_errors' => false);
        if ($beforeQuery !== null) {
            $queryOptions = $beforeQuery();
            if (!is_array($queryOptions)) {
                $error = 'before_query must return query options.';
                return false;
            }
        }
        $queryOptions['log_errors'] = false;
        $table = $dbCore->doTableNameReplacements($tableToken);
        $result = $dbCore->queryAndGetResults('SHOW TABLES LIKE %s', array_merge(
            $queryOptions,
            array('query_params' => array($table))
        ));
        self::yieldOnBudgetedTimeout($result, $beforeQuery, 'The table existence probe');
        $lastError = isset($result['last_error']) && is_scalar($result['last_error'])
            ? trim((string)$result['last_error']) : '';
        if ($lastError !== '') {
            $error = $lastError;
            return false;
        }
        if (!empty($result['timed_out'])) {
            $error = 'Database query timed out.';
            return false;
        }
        if (!array_key_exists('query_succeeded', $result) || $result['query_succeeded'] !== true) {
            $error = 'Database query failed without an error message.';
            return false;
        }
        $rows = $result['rows'] ?? null;
        $row = is_array($rows) && is_array($rows[0] ?? null) ? $rows[0] : array();
        $value = reset($row);
        return is_scalar($value) && (string)$value === (string)$table;
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectsSchemaProbe::class);
}
