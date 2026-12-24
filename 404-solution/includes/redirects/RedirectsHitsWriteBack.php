<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: RedirectsDenormMaintenanceIntegrationTest exercises the native hit-writeback queries; RedirectsDenormHitsRollupSourceTest pins their rollup source.

/**
 * Copy the canonical logshits and last_used rollup onto redirect rows.
 *
 * A rebuild walks bounded primary-key batches; an edit or insertion supplies
 * exact ids so its redirect reflects current hits immediately. Both paths
 * use the same schema checks, exact URL match and write acknowledgement.
 * @phpstan-import-type QueryOptions from ABJ404_Solution_DatabaseQueryInterface
 */
final class ABJ404_Solution_RedirectsHitsWriteBack {

    /**
     * Write one bounded logs_hits batch back to redirects.
     *
     * The coordinator supplies beforeQuery to renew its lease and apply the
     * request budget immediately before each metadata, id, and UPDATE query.
     *
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Logging $logger
     * @param array{after_id?:mixed,limit?:mixed,before_query?:(callable(): QueryOptions)|null} $options
     * @return array{cursor:int,complete:bool,error:string}
     */
    public static function writeHitsChunk(
        ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_Logging $logger,
        array $options
    ): array {
        $afterId = $options['after_id'] ?? 0;
        if (!array_key_exists('after_id', $options) || !is_int($afterId) || $afterId < 0) {
            return array('cursor' => 0, 'complete' => false, 'error' => 'Invalid after_id.');
        }
        $limit = $options['limit'] ?? self::WRITE_BACK_CHUNK_SIZE;
        if (!is_int($limit) || $limit < 1 || $limit > self::WRITE_BACK_CHUNK_SIZE) {
            return array('cursor' => $afterId, 'complete' => false, 'error' => 'Invalid limit.');
        }
        $beforeQuery = $options['before_query'] ?? null;
        if ($beforeQuery !== null && !is_callable($beforeQuery)) {
            return array('cursor' => $afterId, 'complete' => false, 'error' => 'Invalid before_query callback.');
        }

        $availability = self::writeHitsAvailability($dbCore, $logger, $beforeQuery);
        if (!$availability['available']) {
            if ($availability['error'] !== '') {
                return array('cursor' => $afterId, 'complete' => false, 'error' => $availability['error']);
            }
            return array('cursor' => $afterId, 'complete' => true, 'error' => '');
        }

        $redirectsTable = $dbCore->doTableNameReplacements('{wp_abj404_redirects}');
        $queryError = '';
        $ids = self::nextHitsIds($dbCore, array(
            'redirects_table' => $redirectsTable,
            'after_id' => $afterId,
            'limit' => $limit,
            'before_query' => $beforeQuery,
        ), $queryError);
        if ($queryError !== '') {
            return array('cursor' => $afterId, 'complete' => false, 'error' => $queryError);
        }
        if (empty($ids)) {
            return array('cursor' => $afterId, 'complete' => true, 'error' => '');
        }

        $updateError = self::writeHitsUpdateForIds(
            $dbCore,
            $ids,
            $beforeQuery,
            $availability['force_requested_url_index']
        );
        if ($updateError !== '') {
            return array('cursor' => $afterId, 'complete' => false, 'error' => $updateError);
        }
        return array('cursor' => (int)max($ids), 'complete' => count($ids) < $limit, 'error' => '');
    }

    /**
     * Copy the rollup's hit columns onto exactly these redirects, so a redirect that was just created or
     * re-pointed shows its URL's hits at once. A redirect whose URL has no rollup row is reset to 0/0.
     * Degrades like the chunked write-back: no columns, no rollup table or a write block skips silently.
     *
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Logging $logger
     * @param list<int> $ids Positive redirect ids.
     * @return string The database error, or '' when the write succeeded or was skipped.
     */
    public static function writeHitsForRedirectIds(
        ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_Logging $logger,
        array $ids
    ): string {
        $availability = self::writeHitsAvailability($dbCore, $logger, null);
        if (!$availability['available'] || empty($ids)) {
            return $availability['error'];
        }
        return self::writeHitsUpdateForIds($dbCore, $ids, null, $availability['force_requested_url_index']);
    }

    /**
     * Build and run the rollup-to-redirects UPDATE for a set of redirect ids.
     *
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param list<int> $ids
     * @param (callable(): QueryOptions)|null $beforeQuery
     * @return string The database error, or ''.
     */
    private static function writeHitsUpdateForIds(
        ABJ404_Solution_DatabaseCore $dbCore,
        array $ids,
        ?callable $beforeQuery,
        bool $forceRequestedUrlIndex
    ): string {
        $redirectsTable = $dbCore->doTableNameReplacements('{wp_abj404_redirects}');
        $logsHitsTable = $dbCore->doTableNameReplacements('{wp_abj404_logs_hits}');
        $canonicalRedirectUrl = "COALESCE(r.canonical_url, CONCAT('/', TRIM(BOTH '/' FROM r.url)))";
        $comparableRedirectUrl = $dbCore->collationHelper()->coerceExpressionToColumnCollation(
            $canonicalRedirectUrl,
            array('table' => $logsHitsTable, 'column' => 'requested_url'),
            $beforeQuery
        );
        $query = ABJ404_Solution_RedirectsDenormColumnSql::buildHitsRollupFromRollupTableStatement(
            array(
                'redirects_table' => $redirectsTable,
                'logs_hits_table' => $logsHitsTable,
                'id_clause' => ABJ404_Solution_RedirectsDenormColumnSql::buildIdClauses($ids)['aliased'],
                'comparable_redirect_url' => $comparableRedirectUrl,
                'force_requested_url_index' => $forceRequestedUrlIndex,
            )
        );
        return self::writeHitsUpdate($dbCore, $query, $beforeQuery);
    }

    private const WRITE_BACK_CHUNK_SIZE = 1000;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Logging $logger
     * @param (callable(): QueryOptions)|null $beforeQuery
     * @return array{available:bool,error:string,force_requested_url_index:bool}
     */
    private static function writeHitsAvailability(
        ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_Logging $logger,
        ?callable $beforeQuery
    ): array {
        $error = '';
        if (self::redirectsTableKnownAbsent($dbCore, $beforeQuery, $error)) {
            $logger->debugMessage('writeBackLogsHitsColumnsChunk skipped: redirects table absent.');
            return array('available' => false, 'error' => '', 'force_requested_url_index' => false);
        }
        if ($error !== '') {
            return array('available' => false, 'error' => $error, 'force_requested_url_index' => false);
        }
        $columns = ABJ404_Solution_RedirectsSchemaProbe::columnSet($dbCore, $dbCore->doTableNameReplacements('{wp_abj404_redirects}'), $beforeQuery, $error);
        if ($error !== '') {
            return array('available' => false, 'error' => $error, 'force_requested_url_index' => false);
        }
        if (!isset($columns['dest_for_view'])) {
            $logger->debugMessage('writeBackLogsHitsColumnsChunk skipped: denorm columns absent (schema drift).');
            return array('available' => false, 'error' => '', 'force_requested_url_index' => false);
        }
        if ($dbCore->noticeState()->isWriteBlockActive()) {
            $logger->debugMessage('writeBackLogsHitsColumnsChunk skipped: DB write block active (read-only / disk full).');
            return array('available' => false, 'error' => '', 'force_requested_url_index' => false);
        }
        $error = '';
        if (!ABJ404_Solution_RedirectsSchemaProbe::tableExists($dbCore, '{wp_abj404_logs_hits}', $beforeQuery, $error)) {
            if ($error !== '') {
                return array('available' => false, 'error' => $error, 'force_requested_url_index' => false);
            }
            $logger->debugMessage('writeBackLogsHitsColumnsChunk skipped: logs_hits rollup table absent.');
            return array('available' => false, 'error' => '', 'force_requested_url_index' => false);
        }
        $logsHitsTable = $dbCore->doTableNameReplacements('{wp_abj404_logs_hits}');
        return array(
            'available' => true,
            'error' => '',
            'force_requested_url_index' => ABJ404_Solution_RedirectsSchemaProbe::requestedUrlIndexIsOptimizerUsable($dbCore, $logsHitsTable, $beforeQuery),
        );
    }

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param (callable(): QueryOptions)|null $beforeQuery
     * @param-out string $error
     */
    private static function redirectsTableKnownAbsent(
        ABJ404_Solution_DatabaseCore $dbCore,
        ?callable $beforeQuery,
        ?string &$error
    ): bool {
        $error = '';
        if ($beforeQuery !== null) {
            $exists = ABJ404_Solution_RedirectsSchemaProbe::tableExists($dbCore, '{wp_abj404_redirects}', $beforeQuery, $error);
            return $error === '' && !$exists;
        }
        $readiness = new ABJ404_Solution_TableReadinessGate(
            $dbCore,
            $dbCore->tableNameResolver()
        );
        return $readiness->isKnownAbsent('{wp_abj404_redirects}');
    }

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param array{redirects_table:string,after_id:int,limit:int,before_query:(callable(): QueryOptions)|null} $options
     * @param-out string $error
     * @return list<int>
     */
    private static function nextHitsIds(
        ABJ404_Solution_DatabaseCore $dbCore,
        array $options,
        ?string &$error
    ): array {
        $error = '';
        $redirectsTable = $options['redirects_table'];
        $afterId = $options['after_id'];
        $limit = $options['limit'];
        $beforeQuery = $options['before_query'];
        $queryOptions = array();
        if ($beforeQuery !== null) {
            $queryOptions = $beforeQuery();
            if (!is_array($queryOptions)) {
                $error = 'before_query must return query options.';
                return array();
            }
        }
        if ($beforeQuery !== null) {
            $queryOptions['log_errors'] = false;
        }
        $query = 'SELECT id FROM ' . $redirectsTable . ' FORCE INDEX (PRIMARY) WHERE id > ' . $afterId
            . ' ORDER BY id ASC LIMIT ' . $limit;
        $result = $beforeQuery === null
            ? $dbCore->queryAndGetResults($query)
            : $dbCore->queryAndGetResults($query, $queryOptions);
        if ($beforeQuery !== null) {
            // A budgeted caller yields on a timeout and resumes this chunk later.
            ABJ404_Solution_DatabaseQueryTimeoutException::throwIfTimedOut($result, 'The redirect id read');
        }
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
        if (!array_key_exists('rows', $result) || !is_array($result['rows'])) {
            $error = 'Malformed redirect id query result.';
            return array();
        }
        $ids = array();
        foreach ($result['rows'] as $row) {
            $id = is_array($row) ? ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1) : null;
            if ($id === null || $id <= $afterId) {
                $error = 'Malformed redirect id row.';
                return array();
            }
            $ids[] = $id;
        }
        return $ids;
    }

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param (callable(): QueryOptions)|null $beforeQuery
     */
    private static function writeHitsUpdate(
        ABJ404_Solution_DatabaseCore $dbCore,
        string $query,
        ?callable $beforeQuery
    ): string {
        $queryOptions = array();
        if ($beforeQuery !== null) {
            $queryOptions = $beforeQuery();
            if (!is_array($queryOptions)) {
                return 'before_query must return query options.';
            }
        }
        $result = $beforeQuery === null
            ? $dbCore->queryAndGetResults($query)
            : $dbCore->queryAndGetResults($query, $queryOptions);
        if ($beforeQuery !== null) {
            // A budgeted caller yields on a timeout and resumes this chunk later.
            ABJ404_Solution_DatabaseQueryTimeoutException::throwIfTimedOut($result, 'The denormalize write');
        }
        $lastError = isset($result['last_error']) && is_scalar($result['last_error'])
            ? trim((string)$result['last_error']) : '';
        if ($lastError !== '') {
            return $lastError;
        }
        if (!empty($result['timed_out'])) {
            return 'Database query timed out.';
        }
        // The centralized wpdb harvester records a false mutation return as
        // query_succeeded=false even when the driver exposes no error text.
        // Do not acknowledge the chunk on that weaker signal, and fail closed
        // if a malformed/legacy result omits the success flag entirely.
        if (!array_key_exists('query_succeeded', $result) || $result['query_succeeded'] !== true) {
            return 'Database query failed without an error message.';
        }
        return '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectsHitsWriteBack::class);
}
