<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: exercised by RedirectsDenormHitsRollupSourceTest

/**
 * Resolves the four denormalized derived columns (logshits, last_used,
 * dest_for_view, published_status) on wp_abj404_redirects for an explicit chunk
 * of redirect ids.
 *
 * Shared collaborator for the two bulk-write paths that populate those columns:
 *
 *   - the one-time post-upgrade backfill
 *     ({@see ABJ404_Solution_DatabaseUpgradeRedirectsDenormBackfill}, Step 3a), and
 *   - the nightly full reconcile / Tier-3 backstop
 *     ({@see ABJ404_Solution_DatabaseUpgradeRedirectsDenormReconcile}, Step 3d).
 *
 * Both feed it a chunk of ids and differ only in the $recompute flag they pass
 * through to {@see ABJ404_Solution_RedirectsDenormColumnSql}: the backfill
 * isolates not-yet-resolved rows by the dest_for_view IS NULL sentinel
 * ($recompute = false); the reconcile recomputes every row regardless of its
 * current value ($recompute = true) so it catches even raw-SQL writers that
 * bypassed the Step 3c real-time hooks. Centralizing the per-chunk write here
 * means a new redirect type, a changed publish rule, or a tweaked rollup join is
 * edited once and both paths pick it up; they can never drift.
 *
 * Stateless static helper, exactly like its sibling
 * {@see ABJ404_Solution_RedirectsDenormColumnSql}: callers pass the
 * DatabaseCore + logger per call. Chunk writes run in the DatabaseCore transaction
 * executor, which classifies and logs storage failures. The resolver returns
 * false on failure, preserving retry eligibility on transactional and
 * nontransactional tables, and leaving the reconcile cursor unacknowledged.
 * @phpstan-import-type QueryOptions from ABJ404_Solution_DatabaseQueryInterface
 */
class ABJ404_Solution_RedirectsDenormChunkResolver {

    /**
     * Populate the four derived columns for an explicit list of redirect ids.
     *
     * dest_for_view + published_status are resolved by one per-type projection
     * CASE, mirroring staged-build stages S4-S8, with a catch-all branch that
     * drains any unmatched row.
     * logshits + last_used are rolled up from the wp_abj404_logs_hits rollup by
     * canonical URL (NOT raw logsv2: report.md Finding 2) when that rollup table
     * exists; when it is absent the columns keep their 0 / NULL defaults so a
     * degraded site still resolves dest_for_view.
     *
     * Idempotent: re-running on the same ids recomputes the same values from
     * the same sources. Each row publishes its available canonical, sort and
     * hit fields with the completion sentinel; transactional engines also
     * roll back the whole failed chunk.
     *
     * @param ABJ404_Solution_DatabaseCore $dbCore         The DAO used for every write.
     * @param ABJ404_Solution_Logging      $logger         Warns on a stopping write error.
     * @param string                        $redirectsTable Fully-qualified redirects table name.
     * @param array<int, int>               $ids            Redirect ids in this chunk.
     * @param bool                          $recompute      false: guard on the
     *   dest_for_view IS NULL sentinel (backfill); true: recompute every supplied
     *   id, including populated rows of unknown types (full reconcile).
     * @return bool True if the chunk resolved cleanly, false if a write errored.
     */
    public static function resolveChunk(
        ABJ404_Solution_DatabaseCore $dbCore,
        $logger,
        string $redirectsTable,
        array $ids,
        bool $recompute
    ): bool {
        // Compatibility adapter: callers that need multiple chunks use forPass().
        return (self::forPass($dbCore, $logger, $redirectsTable, $recompute))($ids);
    }

    /**
     * Create a fresh metadata context for one bounded pass; a later request
     * must call this again so schema changes are rediscovered.
     * @return callable(array<int,int>):bool
     */
    public static function forPass(
        ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_Logging $logger,
        string $redirectsTable,
        bool $recompute
    ): callable {
        $metadata = null;
        return static function (array $ids) use (&$metadata, $dbCore, $logger, $redirectsTable, $recompute): bool {
            if (empty($ids)) {
                return true;
            }
            if ($metadata === null) {
                $metadata = self::passMetadata($dbCore, $logger, $redirectsTable);
            }
            return $metadata === null ? false : self::publishChunk(
                $dbCore,
                $logger,
                $redirectsTable,
                array('ids' => $ids, 'recompute' => $recompute, 'metadata' => $metadata)
            );
        };
    }

    /** @return array{columns:array<string,bool>,hits_source:array{logs_hits_table:string,comparable_redirect_url:string,force_requested_url_index:bool}|null}|null */
    private static function passMetadata(
        ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_Logging $logger,
        string $redirectsTable
    ): ?array {
        $error = '';
        $columns = ABJ404_Solution_RedirectsSchemaProbe::columnSet($dbCore, $redirectsTable, null, $error);
        if ($error !== '' || empty($columns)) {
            $logger->warn('RedirectsDenormChunkResolver: metadata probe failed: ' . ($error ?: 'empty columns'));
            return null;
        }
        $hitsError = '';
        $hitsSource = self::readHitsRollupSource($dbCore, $hitsError);
        if ($hitsError !== '') {
            $logger->warn('RedirectsDenormChunkResolver: hits metadata probe failed: ' . $hitsError);
            return null;
        }
        return array('columns' => $columns, 'hits_source' => $hitsSource);
    }

    /**
     * @param array{
     *   ids:array<int,int>,
     *   recompute:bool,
     *   metadata:array{columns:array<string,bool>,hits_source:array{logs_hits_table:string,comparable_redirect_url:string,force_requested_url_index:bool}|null}
     * } $chunk
     */
    private static function publishChunk(
        ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_Logging $logger,
        string $redirectsTable,
        array $chunk
    ): bool {
        $idClause = ABJ404_Solution_RedirectsDenormColumnSql::buildIdClauses($chunk['ids'])['aliased'];
        $recompute = $chunk['recompute'];
        $metadata = $chunk['metadata'];
        $statements = ABJ404_Solution_RedirectsDenormColumnSql::buildDestPublishedStatements(array(
            'redirects_table' => $redirectsTable,
            'id_clause' => $idClause,
            'recompute' => $recompute,
            'include_dest_sort_key' => isset($metadata['columns']['dest_sort_key']),
            'include_url_sort_key' => isset($metadata['columns']['url_sort_key']),
            'include_canonical_url' => isset($metadata['columns']['canonical_url']),
            'hits_source' => $metadata['hits_source'],
        ));
        // The single projection statement publishes destination/status/sort key
        // and, when available, hit columns together. InnoDB rolls back failed
        // chunks; MyISAM retries the same ids, and callers acknowledge cursors
        // only after this transaction succeeds.
        try {
            $dbCore->executeAsTransaction($statements);
        } catch (Throwable $error) {
            $logger->warn('RedirectsDenormChunkResolver: stopping after chunk transaction error: ' . $error->getMessage());
            return false;
        }
        if (!$recompute) {
            return true;
        }
        $columns = $metadata['columns'];
        if (isset($columns['regex_scope']) && !self::reconcileRegexScope($dbCore, $redirectsTable, $chunk['ids'])) {
            return false;
        }
        return !isset($columns['query_order_key']) || ABJ404_Solution_RedirectQueryKeyStore::reconcile(
            $dbCore, $redirectsTable, $chunk['ids'], isset($columns['query_mode'])
        );
    }

    /**
     * Populate or repair URL classifications in the current nightly chunk.
     * @param array<int,int> $ids
     */
    private static function reconcileRegexScope(ABJ404_Solution_DatabaseCore $dbCore, string $table, array $ids): bool {
        $idClause = ABJ404_Solution_RedirectsDenormColumnSql::buildIdClauses($ids)['bare'];
        $statuses = (int)ABJ404_STATUS_MANUAL . ', ' . (int)ABJ404_STATUS_REGEX;
        // allow-unbounded-select: the current reconcile chunk supplies the bounded ID clause.
        $query = 'SELECT id, url, regex_scope FROM `' . $table . '` WHERE (status IN (' . $statuses
            . ') OR regex_scope IS NOT NULL)' . $idClause;
        $read = ABJ404_Solution_DatabaseReadResultValidator::confirm($dbCore->queryAndGetResults($query), 'Regex scope reconcile read');
        if ($read['last_error'] !== '') {
            return false;
        }
        $mismatches = array();
        foreach ($read['rows'] as $row) {
            $id = ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1);
            $url = $row['url'] ?? null;
            if ($id === null || !is_string($url)) {
                return false;
            }
            $scope = ABJ404_Solution_RegexScopeKey::classify($url);
            if ($scope !== ($row['regex_scope'] ?? null)) {
                $mismatches[] = array('id' => $id, 'url' => $url, 'scope' => $scope);
            }
        }

        // A 2048-character URL can occupy 8192 bytes. Limit each prepared
        // UPDATE so even maximum-width rows fit the legacy 1 MiB packet default.
        foreach (array_chunk($mismatches, 100) as $batch) {
            if (!self::writeRegexScopes($dbCore, $table, $batch)) {
                return false;
            }
        }
        return true;
    }

    /** @param list<array{id:int,url:string,scope:string}> $batch */
    private static function writeRegexScopes(ABJ404_Solution_DatabaseCore $dbCore, string $table, array $batch): bool {
        $cases = array();
        $guards = array();
        $caseParams = array();
        $guardParams = array();
        $matchesReadUrl = ABJ404_Solution_StoredValueMatch::equals('url', '%s');
        foreach ($batch as $row) {
            $cases[] = 'WHEN %d THEN %s';
            $caseParams[] = $row['id'];
            $caseParams[] = $row['scope'];
            // Compare the URL read by this chunk so a later URL edit wins.
            $guards[] = '(id = %d AND ' . $matchesReadUrl . ')';
            $guardParams[] = $row['id'];
            $guardParams[] = $row['url'];
        }
        $query = 'UPDATE `' . $table . '` SET regex_scope = CASE id ' . implode(' ', $cases)
            . ' END WHERE ' . implode(' OR ', $guards);
        $result = $dbCore->queryAndGetResults($query, array('query_params' => array_merge($caseParams, $guardParams)));
        return ($result['query_succeeded'] ?? null) === true && ($result['last_error'] ?? null) === ''
            && (!array_key_exists('timed_out', $result) || $result['timed_out'] === false);
    }

    /**
     * Preserve the write-back entry point for callers loaded before an update.
     *
     * @param array{after_id?:mixed,limit?:mixed,before_query?:(callable(): QueryOptions)|null} $options
     * @return array{cursor:int,complete:bool,error:string}
     */
    public static function writeHitsChunk(
        ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_Logging $logger,
        array $options
    ): array {
        return ABJ404_Solution_RedirectsHitsWriteBack::writeHitsChunk($dbCore, $logger, $options);
    }

    /**
     * Preserve the explicit-id write-back entry point during an update.
     * @param list<int> $ids
     */
    public static function writeHitsForRedirectIds(
        ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_Logging $logger,
        array $ids
    ): string {
        return ABJ404_Solution_RedirectsHitsWriteBack::writeHitsForRedirectIds($dbCore, $logger, $ids);
    }

    /**
     * Read the logshits/last_used rollup source for a chunk, or null when the
     * logs_hits rollup table is absent (a stripped install, or one whose first
     * rollup rebuild has not run yet, rolls nothing up and keeps the 0 defaults).
     *
     * Reads the pre-aggregated logs_hits rollup, NOT raw logsv2 (report.md
     * Finding 2): the old logsv2 `GROUP BY` ran in full once per chunk and timed
     * out on busy sites. logs_hits is keyed by canonical requested_url and is the
     * same source the real-time write-back uses, so the chunk values stay
     * consistent with what the write-back would set.
     *
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param-out string $error
     * @return array{logs_hits_table:string,comparable_redirect_url:string,force_requested_url_index:bool}|null
     */
    private static function readHitsRollupSource(
        ABJ404_Solution_DatabaseCore $dbCore,
        ?string &$error = null
    ): ?array {
        $error = '';
        if (!ABJ404_Solution_RedirectsSchemaProbe::tableExists($dbCore, '{wp_abj404_logs_hits}', null, $error)) {
            return null;
        }
        $logsHitsTable = $dbCore->doTableNameReplacements('{wp_abj404_logs_hits}');
        $canonicalRedirectUrl = "COALESCE(r.canonical_url, CONCAT('/', TRIM(BOTH '/' FROM r.url)))";
        $comparableRedirectUrl = $dbCore->collationHelper()->coerceExpressionToColumnCollation(
            $canonicalRedirectUrl,
            array('table' => $logsHitsTable, 'column' => 'requested_url')
        );
        return array(
            'logs_hits_table' => $logsHitsTable,
            'comparable_redirect_url' => $comparableRedirectUrl,
            'force_requested_url_index' => ABJ404_Solution_RedirectsSchemaProbe::requestedUrlIndexIsOptimizerUsable($dbCore, $logsHitsTable),
        );
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectsDenormChunkResolver::class);
}
