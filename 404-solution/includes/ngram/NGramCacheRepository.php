<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Repository for the abj404_ngram_cache table.
 *
 * Owns reads (per-page lookup, full-table load with guard, windowed chunk
 * read, count, stats) and writes (REPLACE on store, DELETE on invalidate)
 * for stored N-gram entries. After every write, calls the coverage policy
 * (lazily resolved to avoid construction-time circular dependency, since
 * the policy can also call back into repository-shaped helpers) so the
 * coverage transient is invalidated in one place.
 */
class ABJ404_Solution_NGramCacheRepository {

    /** Maximum entries to load from N-gram cache to prevent memory exhaustion.
     * JSON decode of N-gram data is memory-intensive; 1000 entries is safe for 128MB limit.
     * Also the number of rows one windowed chunk read returns. */
    const CACHE_LOAD_LIMIT = 1000;

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_NGramCacheRowDecoder */
    private $rowDecoder;

    /** @var callable|null Lazily resolves the NGramCoveragePolicy for write-path invalidation. */
    private $coveragePolicyResolver;

    /** The reason a DELETE that neither confirmed success nor named an error is reported with. */
    private const UNCONFIRMED_DELETE = 'query did not confirm success.';

    /** @var int|null Per-request memoized cache count */
    private $cacheCountMemo = null;

    /**
     * @param ABJ404_Solution_DatabaseCore|null $dbCore
     * @param ABJ404_Solution_Logging|null $logging
     * @param callable|null $coveragePolicyResolver Called on write to fetch the coverage policy. Lazy to break ctor cycle.
     * @param callable|null $releasedCoveragePolicyResolver The resolver's place through 4.4.2, behind a similarity that
     *     is no longer passed. A request that runs while the plugin updates can still hold that release's callers, which
     *     pass the similarity third and the resolver fourth; the resolver is read from whichever of the two slots
     *     holds a callable, so a released caller's write still invalidates the coverage caches.
     */
    public function __construct($dbCore = null, $logging = null, $coveragePolicyResolver = null, $releasedCoveragePolicyResolver = null) {
        $this->dbCore = $dbCore !== null ? $dbCore : ABJ404_Solution_ServiceLocator::get('db_core');
        $this->logger = $logging !== null ? $logging : ABJ404_Solution_ServiceLocator::get('logging');
        $this->coveragePolicyResolver = is_callable($coveragePolicyResolver) ? $coveragePolicyResolver : $releasedCoveragePolicyResolver;
        $this->rowDecoder = new ABJ404_Solution_NGramCacheRowDecoder($this->logger);
    }

    /**
     * Store N-grams for a page.
     *
     * @param int $pageId
     * @param string $url
     * @param string $urlNormalized
     * @param array<string, mixed> $ngrams
     * @param string $type Entity type: 'post', 'page', 'category', 'tag'
     * @param bool $skipInvalidation Skip coverage invalidation (for bulk operations)
     * @return bool
     */
    public function storeNGrams($pageId, $url, $urlNormalized, $ngrams, $type = 'post', $skipInvalidation = false) {
        if (!is_numeric($pageId) || $pageId <= 0) {
            $this->logger->errorMessage('Invalid page ID for N-gram storage: expected a positive numeric value ' .
                '(received type ' . gettype($pageId) . ').');
            return false;
        }

        if (!is_array($ngrams) || !isset($ngrams['bi']) || !isset($ngrams['tri'])) {
            $this->logger->errorMessage("Invalid N-gram structure for page ID {$pageId}");
            return false;
        }

        if (!is_array($ngrams['bi']) || !is_array($ngrams['tri'])) {
            $this->logger->errorMessage("Invalid N-gram array types for page ID {$pageId}");
            return false;
        }

        $ngramJson = json_encode($ngrams);
        if ($ngramJson === false) {
            $this->logger->errorMessage("Failed to JSON encode N-grams for page ID {$pageId}");
            return false;
        }

        $ngramCount = count($ngrams['bi']) + count($ngrams['tri']);
        $table = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');

        // REPLACE = DELETE + INSERT. Routed through DAO for timeout/retry/recovery.
        $queryResult = $this->dbCore->queryAndGetResults(
            "REPLACE INTO {$table} (id, type, url, url_normalized, ngrams, ngram_count, last_updated)
             VALUES (%d, %s, %s, %s, %s, %d, %d)",
            ['query_params' => [
                (int)$pageId,
                $type,
                $url,
                $urlNormalized,
                $ngramJson,
                $ngramCount,
                ABJ404_Solution_ServiceLocator::clock()->wpNow(),
            ]]
        );

        $lastError = isset($queryResult['last_error']) && is_string($queryResult['last_error']) ? $queryResult['last_error'] : '';
        if ($lastError !== '') {
            global $wpdb;
            $dbName = isset($wpdb->dbname) && is_string($wpdb->dbname) ? $wpdb->dbname : '';
            $errorContext = sprintf(
                "Failed to store N-grams for page ID %d: %s, Table: %s, Prefix: %s, DB: %s",
                $pageId,
                $lastError,
                $table,
                $this->dbCore->tableNameResolver()->getLowercasePrefix(),
                $dbName
            );

            if (is_multisite()) {
                $errorContext .= sprintf(", Blog ID: %d", get_current_blog_id());
            }

            if (!$this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($lastError)) {
                $this->logger->errorMessage($errorContext);
            }
            return false;
        }

        if (!$this->querySucceeded($queryResult)) {
            // REPLACE may have committed before the driver returned false.
            // Invalidate conservatively, but never report the row as stored.
            $this->cacheCountMemo = null;
            $this->invalidateCoverageCaches();
            $this->logger->warn("N-gram store did not confirm success for page ID {$pageId}.");
            return false;
        }

        $this->cacheCountMemo = null;
        if (!$skipInvalidation) {
            $this->invalidateCoverageCaches();
        }

        return true;
    }

    /**
     * Get N-grams for a specific page.
     *
     * @param int $pageId
     * @param string $type
     * @return array{bi: array<int, string>, tri: array<int, string>}|null
     */
    public function getNGramsForPage($pageId, $type = 'post') {
        $table = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');

        $queryResult = $this->dbCore->queryAndGetResults(
            "SELECT ngrams FROM {$table} WHERE id = %d AND type = %s",
            ['query_params' => [$pageId, $type]]
        );

        $rows = isset($queryResult['rows']) && is_array($queryResult['rows']) ? $queryResult['rows'] : [];
        $first = $rows[0] ?? null;
        if (!is_array($first) || !isset($first['ngrams']) || !is_string($first['ngrams'])) {
            return null;
        }

        return $this->rowDecoder->decodePage($first['ngrams']);
    }

    /**
     * Get all cached N-grams for similarity queries.
     *
     * Loads entire table into memory; only safe for small caches. Above
     * CACHE_LOAD_LIMIT (1000) callers should scan with readWindowChunk().
     *
     * @param string|null $type When non-null, restrict the load to a single
     *        entity type ('post', 'category', 'tag', ...). Null preserves the
     *        historical all-types scan (the posts path is unaffected).
     * @param ABJ404_Solution_MatchingTimeBudget|null $budget Request time budget (null = unbounded).
     * @return array<int, array<string, mixed>>
     */
    public function getAllCachedNGrams(?string $type = null, ?ABJ404_Solution_MatchingTimeBudget $budget = null) {
        $table = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');

        $count = ($type !== null)
            ? $this->getCacheCountForType((string)$type)
            : $this->dbCore->queryScalarInt("SELECT COUNT(*) AS c FROM {$table}");
        if ($count > 10000) {
            $this->logger->errorMessage("CRITICAL: N-gram cache has {$count} entries. Cannot load into memory. Feature disabled for this request.");
            return [];
        }

        if ($count > 5000) {
            $this->logger->infoMessage("WARNING: N-gram cache has {$count} entries. This may cause memory issues.");
        }

        if ($type !== null) {
            $listResult = $this->dbCore->queryAndGetResults(
                "SELECT id, url, url_normalized, ngrams, ngram_count FROM {$table} WHERE type = %s",
                ['query_params' => [(string)$type]]
            );
        } else {
            $listResult = $this->dbCore->queryAndGetResults(
                "SELECT id, url, url_normalized, ngrams, ngram_count FROM {$table}"
            );
        }
        $results = isset($listResult['rows']) && is_array($listResult['rows']) ? $listResult['rows'] : [];

        if (empty($results)) {
            return [];
        }

        return $this->rowDecoder->decodeAllRows($results, $budget);
    }

    /**
     * Read one chunk of the rows whose ngram_count falls in a window, in
     * primary-key order, after an optional cursor.
     *
     * Returns the URL text instead of the gram JSON: the large-cache scan
     * tests overlap against url_normalized (see
     * NGramSimilarity::similarityFromText()), so the JSON column never
     * leaves the database. Primary-key order needs no sort, and the cursor
     * makes each statement read at most $window->limit() rows however deep
     * the scan is. The window bounds, not a sample of it, decide membership:
     * a caller that reads chunks until a short one has seen every row.
     *
     * 'succeeded' is false when the statement failed or timed out. An empty
     * 'rows' list with 'succeeded' true is the end of the window, so a
     * failed read is never mistaken for "no more rows".
     *
     * @param ABJ404_Solution_NGramCountRangeQuery $window ngram_count range, chunk size and optional type.
     * @param array{id: int, type: string}|null $after Cursor: the last row of the previous chunk, or null for the first chunk.
     * @return array{rows: array<int, mixed>, succeeded: bool}
     */
    public function readWindowChunk(ABJ404_Solution_NGramCountRangeQuery $window, ?array $after = null): array {
        $table = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
        $where = "ngram_count >= %d AND ngram_count <= %d";
        $params = [$window->minCount(), $window->maxCount()];
        if ($window->type() !== null) {
            $where .= " AND type = %s";
            $params[] = $window->type();
        }
        if ($after !== null) {
            $where .= " AND (id > %d OR (id = %d AND type > %s))";
            array_push($params, $after['id'], $after['id'], $after['type']);
        }
        $params[] = $window->limit();

        $result = $this->dbCore->queryAndGetResults(
            "SELECT id, type, url_normalized, ngram_count
             FROM {$table}
             WHERE {$where}
             ORDER BY id ASC, type ASC
             LIMIT %d",
            ['query_params' => $params]
        );
        $lastError = isset($result['last_error']) && is_string($result['last_error']) ? $result['last_error'] : '';
        $rows = isset($result['rows']) && is_array($result['rows']) ? $result['rows'] : [];
        return ['rows' => $rows, 'succeeded' => $lastError === '' && $this->querySucceeded($result)];
    }

    /**
     * Invalidate (delete) N-grams for a specific page.
     *
     * @param int $pageId
     * @param string $type
     * @return bool
     */
    public function invalidatePage($pageId, $type = 'post') {
        $error = $this->deleteEntry((int)$pageId, (string)$type)['error'];
        // A DELETE can commit before a false native return. Do not claim
        // deletion, but clear derived cache state so a committed delete is
        // not hidden by this request's coverage ratio.
        $this->invalidateCoverageCaches();
        if ($error === self::UNCONFIRMED_DELETE) {
            $this->logger->warn("N-gram invalidation did not confirm success for page ID {$pageId}.");
        }
        return $error === '';
    }

    /**
     * Delete one page's n-gram row of one type and report what the database confirmed. This is the one place an
     * n-gram row is deleted by id; coverage caches are left to the caller, which invalidates them once per page
     * (invalidatePage) or once per batch (deleteOrphans' callers).
     *
     * @return array{error:string, rows_affected:int|null} error is '' only when the DELETE confirmed success.
     */
    public function deleteEntry(int $id, string $type): array {
        $table = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
        $result = $this->dbCore->queryAndGetResults(
            "DELETE FROM {$table} WHERE id = %d AND type = %s",
            ['query_params' => [$id, $type]]
        );
        // Cleared whether or not the DELETE confirmed: an unconfirmed one may still have committed.
        $this->cacheCountMemo = null;
        return [
            'error' => ABJ404_Solution_DatabaseMutationResultValidator::errorOf($result, self::UNCONFIRMED_DELETE),
            'rows_affected' => ABJ404_Solution_ExactInteger::read($result['query_rows_affected'] ?? null, 0),
        ];
    }

    /**
     * Delete the orphaned n-gram rows of one type, one DELETE per id. A failed DELETE is counted, not retried; its
     * error goes through the infrastructure classifier and is logged unless it is a handled server-side issue.
     * A caller that sees errors > 0 must treat the cache as changed, because an unconfirmed DELETE may have committed.
     *
     * @param string $type 'post', 'category' or 'tag'.
     * @param array<int,int> $ids
     * @return array{deleted:int, errors:int}
     */
    public function deleteOrphans(string $type, array $ids): array {
        $deleted = 0;
        $errors = 0;
        foreach ($ids as $id) {
            $error = $this->deleteEntry($id, $type)['error'];
            if ($error === '') {
                $deleted++;
                continue;
            }
            if (!$this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($error)) {
                $this->logger->errorMessage("Failed to delete orphaned {$type} ngram entry ID {$id}: " . $error);
            }
            $errors++;
        }
        return ['deleted' => $deleted, 'errors' => $errors];
    }

    /**
     * Get cache entry count (memoized per-request).
     *
     * Use this instead of getCacheStats() when only the count is needed.
     *
     * @return int
     */
    public function getCacheCount() {
        if ($this->cacheCountMemo !== null) {
            return $this->cacheCountMemo;
        }

        global $wpdb;
        $table = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
        if (!isset($wpdb) || !is_object($wpdb) || !is_callable([$wpdb, 'get_var'])) {
            // Test environments / very early bootstrap: treat as no cache.
            $this->cacheCountMemo = 0;
            return $this->cacheCountMemo;
        }

        $this->cacheCountMemo = $this->dbCore->queryScalarInt("SELECT COUNT(*) AS c FROM {$table}");
        return $this->cacheCountMemo;
    }

    /**
     * Count cache entries of a single type ('post', 'category', 'tag', ...).
     *
     * Used by the type-scoped term prefilter to make its load-limit decision
     * and to feed the term coverage policy's readiness gate. Not memoized:
     * the term path calls this at most twice per request (count + ratio),
     * both against the indexed `type` column.
     *
     * @param string $type
     * @return int
     */
    public function getCacheCountForType(string $type): int {
        $table = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
        return $this->dbCore->queryScalarInt(
            "SELECT COUNT(*) AS c FROM {$table} WHERE type = %s",
            ['query_params' => [$type]]
        );
    }

    /**
     * Reset per-request memoization.
     *
     * Used after bulk operations that bypass storeNGrams() (e.g. TRUNCATE
     * during rebuild) so the next getCacheCount() reads fresh state.
     *
     * @return void
     */
    public function resetMemo() {
        $this->cacheCountMemo = null;
    }

    /**
     * Get cache statistics for admin display.
     *
     * @return array<string, mixed>
     */
    public function getCacheStats() {
        $table = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');

        $totalEntries = $this->dbCore->queryScalarInt("SELECT COUNT(*) AS c FROM {$table}");
        $postsEntries = $this->getCacheCountForType('post');
        $categoryEntries = $this->getCacheCountForType('category');
        $tagEntries = $this->getCacheCountForType('tag');
        $lastUpdatedResult = $this->dbCore->queryAndGetResults(
            "SELECT MAX(last_updated) AS m FROM {$table}"
        );
        $lastUpdatedRows = isset($lastUpdatedResult['rows']) && is_array($lastUpdatedResult['rows']) ? $lastUpdatedResult['rows'] : [];
        $lastUpdatedFirst = $lastUpdatedRows[0] ?? null;
        $lastUpdated = is_array($lastUpdatedFirst) && isset($lastUpdatedFirst['m']) ? $lastUpdatedFirst['m'] : null;

        return [
            'total_entries' => $totalEntries,
            'posts_entries' => $postsEntries,
            'category_entries' => $categoryEntries,
            'tag_entries' => $tagEntries,
            'last_updated' => $lastUpdated,
        ];
    }

    /**
     * Invalidate coverage caches by resolving the policy lazily.
     *
     * Lazy resolution avoids constructor-time coupling between the
     * repository and coverage policy services.
     *
     * @return void
     */
    private function invalidateCoverageCaches() {
        $resolver = $this->coveragePolicyResolver;
        if (!is_callable($resolver)) {
            return;
        }
        $policy = $resolver();
        if ($policy instanceof ABJ404_Solution_NGramCoveragePolicy) {
            $policy->invalidateCoverageCaches();
        }
    }

    /** @param array<string, mixed> $result */
    private function querySucceeded(array $result): bool {
        return array_key_exists('query_succeeded', $result) && $result['query_succeeded'] === true
            && (!array_key_exists('timed_out', $result) || $result['timed_out'] === false);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramCacheRepository::class);
}
