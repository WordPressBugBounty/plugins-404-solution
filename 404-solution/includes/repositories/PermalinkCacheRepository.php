<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: covered by tests/ContentRepositoryDecompositionTest.php through ContentRepository facade entry points.

/**
 * Owns reads and writes for the permalink cache table.
 */
class ABJ404_Solution_PermalinkCacheRepository {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     */
    public function __construct(ABJ404_Solution_DatabaseCore $dbCore) {
        $this->dbCore = $dbCore;
    }

    /**
     * Empty the permalink cache. The database error is already logged by queryAndGetResults(); it is returned as well
     * so a caller that tells a person "flushed" can say "not flushed".
     *
     * @return string Empty when the table was emptied; otherwise the database's own error text.
     */
    public function truncatePermalinkCacheTable(): string {
        $query = "truncate table {wp_abj404_permalink_cache}";
        $error = ABJ404_Solution_DatabaseMutationResultValidator::errorOf(
            $this->dbCore->queryAndGetResults($query),
            'The permalink cache truncate did not confirm success.'
        );

        ABJ404_Solution_ServiceLocator::get('ngram_filter')->invalidateCoverageCaches();
        return $error;
    }

    /** @param int $post_id @return void */
    public function removeFromPermalinkCache(int $post_id): void {
        $query = "delete from {wp_abj404_permalink_cache} where id = %d";
        $this->dbCore->queryAndGetResults($query, array('query_params' => array($post_id)));

        ABJ404_Solution_ServiceLocator::get('ngram_filter')->invalidateCoverageCaches();
    }

    /**
     * @param int|string $id
     * @return string|null
     */
    public function getPermalinkFromCache($id) {
        $id = absint($id);
        // allow-unbounded-select: bounded keyset: WHERE id = <pk> / id IN (<caller ids>) single/few-row lookup
        $query = "select url from {wp_abj404_permalink_cache} where id = " . $id;
        $results = $this->dbCore->queryAndGetResults($query);

        $rows = is_array($results['rows']) ? $results['rows'] : array();
        if (empty($rows)) {
            return null;
        }

        $row1 = is_array($rows[0] ?? null) ? $rows[0] : array();
        return isset($row1['url']) && is_string($row1['url']) ? $row1['url'] : null;
    }

    /**
     * @param array<int, int|string> $ids
     * @return array<int, object>
     */
    public function getPermalinksByIds(array $ids) {
        if (empty($ids)) {
            return array();
        }
        $sanitized = array_map('absint', $ids);
        $placeholders = implode(',', $sanitized);
        // allow-unbounded-select: bounded keyset: WHERE id = <pk> / id IN (<caller ids>) single/few-row lookup
        $query = "select id, url from {wp_abj404_permalink_cache} where id in (" . $placeholders . ")";
        $query = $this->dbCore->doTableNameReplacements($query);
        $results = $this->dbCore->queryAndGetResults($query);
        return $this->objectRows($results['rows'] ?? array());
    }

    /**
     * @param int|string $id
     * @return array<string, mixed>|null
     */
    public function getPermalinkEtcFromCache($id) {
        $id = absint($id);
        // allow-unbounded-select: bounded keyset: WHERE id = <pk> / id IN (<caller ids>) single/few-row lookup
        $query = "select id, url, meta, url_length, post_parent from {wp_abj404_permalink_cache} where id = " . $id;
        $results = $this->dbCore->queryAndGetResults($query);

        $rows = is_array($results['rows']) ? $results['rows'] : array();
        if (empty($rows)) {
            return null;
        }

        if (!isset($rows[0]) || !is_array($rows[0])) {
            return null;
        }

        return $this->stringKeyedRow($rows[0]);
    }

    /** @return array<string, mixed> */
    public function updatePermalinkCache() {
        $query = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ .
            "/../sql/updatePermalinkCacheForConnection.sql");
        $query = strtr($query, ABJ404_Solution_DatabaseComparisonCollation::comparisonPlaceholders());

        $this->dbCore->tableNameResolver()->setSqlBigSelects();

        $results = $this->dbCore->queryAndGetResults($query);

        return $results;
    }

    /** Levels of parent pages one call resolves: a page nested deeper than this finishes on a later call. */
    const MAX_PARENT_PASSES = 15;

    /**
     * Give every cached page whose parent is cached the parent's URL as a prefix, and the parent's own parent as its
     * parent, until no page has a cached parent left to take. One pass moves every page up one level; each pass runs
     * as key-range statements of at most one batch of pages (BoundedWriteSweep), and the cache is its own state: a page
     * that was moved no longer matches, so a call that spends its budget leaves the rest for the next call, which
     * prefixes nothing twice. A page whose parent is not cached (a draft, say) is left as it is.
     *
     * @return array{rows_affected: int, last_error: string, query_succeeded: bool, timed_out: bool, complete: bool}
     *     complete is false when the call stopped on its budget or on an error with pages still to move.
     */
    public function updatePermalinkCacheParentPages() {
        $updateSql = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ .
            "/../sql/updatePermalinkCacheParentPagesBatch.sql");
        $sweep = new ABJ404_Solution_BoundedWriteSweep($this->dbCore);

        $moved = 0;
        for ($pass = 1; $pass <= self::MAX_PARENT_PASSES; $pass++) {
            $outcome = $this->moveEveryPageUpOneLevel($sweep, $updateSql);
            $moved += $outcome['moved'];
            if ($outcome['error'] !== '' || !$outcome['finished']) {
                return self::parentPagesReceipt($moved, $outcome['error'], false);
            }
            if ($outcome['moved'] === 0) {
                break;
            }
        }
        return self::parentPagesReceipt($moved, '', true);
    }

    /**
     * One pass over the cached pages that have a cached parent, in key order.
     *
     * @param ABJ404_Solution_BoundedWriteSweep $sweep The paced run this pass belongs to.
     * @param string $updateSql The batch statement.
     * @return array{moved: int, finished: bool, error: string} finished is false when the sweep ran out of budget
     *     before the pass reached the end of the cache.
     */
    private function moveEveryPageUpOneLevel(ABJ404_Solution_BoundedWriteSweep $sweep, string $updateSql): array {
        $moved = 0;
        $after = 0;
        while (!$sweep->isSpent()) {
            $limit = $sweep->batchSize();
            $found = $sweep->readIds(
                "select main.id from {wp_abj404_permalink_cache} main
                inner join {wp_abj404_permalink_cache} parent on main.post_parent = parent.id
                where main.post_parent != 0 and main.id > %d order by main.id limit %d",
                array($after, $limit),
                'permalink parent page read'
            );
            if ($found['error'] !== '') {
                return array('moved' => $moved, 'finished' => false, 'error' => $found['error']);
            }
            $ids = $found['ids'];
            if (empty($ids)) {
                return array('moved' => $moved, 'finished' => true, 'error' => '');
            }

            $upper = max($ids);
            $written = $sweep->write($updateSql, array($after, $upper, $after, $upper), 'permalink parent page update');
            $moved += $written['affected'];
            if ($written['error'] !== '') {
                return array('moved' => $moved, 'finished' => false, 'error' => $written['error']);
            }
            $after = $upper;
            if (count($ids) < $limit) {
                return array('moved' => $moved, 'finished' => true, 'error' => '');
            }
        }
        return array('moved' => $moved, 'finished' => false, 'error' => '');
    }

    /**
     * The receipt PermalinkCache::cacheMutationSucceeded() reads, plus whether any page still has a parent to take.
     *
     * @param int $moved Pages moved up a level by the call.
     * @param string $error The database's error text, or '' when none.
     * @param bool $complete Whether nothing is left for a later call.
     * @return array{rows_affected: int, last_error: string, query_succeeded: bool, timed_out: bool, complete: bool}
     */
    private static function parentPagesReceipt(int $moved, string $error, bool $complete): array {
        return array('rows_affected' => $moved, 'last_error' => $error, 'query_succeeded' => $error === '',
            'timed_out' => false, 'complete' => $complete);
    }

    /** @return int */
    public function getPermalinkCacheCount(): int {
        $result = $this->readPermalinkCacheCount();
        return $result['state'] === 'read' ? $result['count'] : 0;
    }

    /**
     * Read the cache count with enough state for rebuild coordinators to
     * distinguish a real empty table from an unavailable or malformed read.
     *
     * @return array{state:'read',count:int}|array{state:'failed',error:string}
     */
    public function readPermalinkCacheCount(): array {
        $table = $this->dbCore->doTableNameReplacements('{wp_abj404_permalink_cache}');
        $result = $this->dbCore->queryAndGetResults(
            "SELECT COUNT(*) AS cache_count FROM `{$table}`"
        );
        $lastError = isset($result['last_error']) && is_scalar($result['last_error'])
            ? trim((string)$result['last_error']) : '';
        if ($lastError !== '') {
            return array('state' => 'failed', 'error' => $lastError);
        }
        if (!empty($result['timed_out'])) {
            return array('state' => 'failed', 'error' => 'Permalink cache count query timed out.');
        }
        if (!array_key_exists('query_succeeded', $result) || $result['query_succeeded'] !== true) {
            return array('state' => 'failed', 'error' => 'Permalink cache count query failed without an error message.');
        }
        $rows = $result['rows'] ?? null;
        if (!is_array($rows) || count($rows) !== 1 || !is_array($rows[0] ?? null)
                || !array_key_exists('cache_count', $rows[0])) {
            return array('state' => 'failed', 'error' => 'Malformed permalink cache count result.');
        }
        $count = ABJ404_Solution_ExactInteger::read($rows[0]['cache_count'], 0);
        if ($count === null) {
            return array('state' => 'failed', 'error' => 'Malformed permalink cache count value.');
        }
        return array('state' => 'read', 'count' => $count);
    }

    /**
     * @param mixed $rows
     * @return array<int, object>
     */
    private function objectRows($rows): array {
        if (!is_array($rows)) {
            return array();
        }

        $objects = array();
        foreach ($rows as $row) {
            if (is_object($row)) {
                $objects[] = $row;
            } else if (is_array($row)) {
                $objects[] = (object)$row;
            }
        }
        return $objects;
    }

    /**
     * @param array<mixed, mixed> $row
     * @return array<string, mixed>
     */
    private function stringKeyedRow(array $row): array {
        $stringKeyed = array();
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $stringKeyed[$key] = $value;
            }
        }
        return $stringKeyed;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PermalinkCacheRepository::class);
}
