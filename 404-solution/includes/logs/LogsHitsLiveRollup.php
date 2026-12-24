<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/LogsHitsCanonicalUrlJoinHelper.php';
require_once __DIR__ . '/LogsHitsLogRange.php';
require_once __DIR__ . '/LogsHitsRebuildBudget.php';
require_once __DIR__ . '/LogsHitsRebuildLock.php';
require_once __DIR__ . '/LogsHitsRebuildProgress.php';
require_once __DIR__ . '/LogsHitsTableMetadata.php';
require_once __DIR__ . '/LogsHitsTableStamp.php';
require_once __DIR__ . '/LogsReadResult.php';

/**
 * In-place maintenance of the PUBLISHED logs-hits rollup: the tail pass and the
 * per-redirect seed.
 *
 * A full pass builds a private table and swaps it in. This class instead changes the
 * live table, adding only the log rows newer than its watermark, so the work follows
 * the new rows and never the size of the table. Each rollup row carries `last_logid`,
 * the invariant "this row already counts every log of its URL with id <= last_logid".
 * Every statement is written against that invariant, so a unit that ran before its
 * checkpoint was saved is replayed by simply running it again: rows it already
 * advanced are skipped and nothing is counted twice. The live table is never dropped,
 * truncated or renamed here, so abandoning a tail loses nothing.
 *
 * A tail needs the per-row guard, both canonical_url backfills (so the key columns are
 * bare and indexable) and the redirects' hit columns; {@see self::canFold()} is false
 * otherwise and the planner chooses a full pass instead.
 *
 * "Insert the URLs that have no row" is safe for one writer at a time only: the table has no
 * unique key on its URL column (a prefix index cannot be unique), so two writers that both
 * find a URL missing would give it two rows, and every later fold would double its counts.
 * The tail runs under the rebuild lease its coordinator holds; the per-redirect seed takes
 * that same lease itself ({@see self::seedMissingRowsForRedirects()}).
 *
 * @phpstan-import-type State from ABJ404_Solution_LogsHitsRebuildProgress
 * @phpstan-import-type QueryOptions from ABJ404_Solution_DatabaseQueryInterface
 */
final class ABJ404_Solution_LogsHitsLiveRollup {

    private const FAILED_HITS_SUM = "SUM(CASE WHEN %s.dest_url = '' OR %s.dest_url IS NULL THEN 1 ELSE 0 END)";

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;
    /** @var ABJ404_Solution_LogsHitsCanonicalUrlJoinHelper */
    private $joinHelper;
    /** @var ABJ404_Solution_LogsHitsTableMetadata */
    private $metadata;
    /** @var callable(string,QueryOptions):array<string,mixed> */
    private $run;
    /** @var callable():QueryOptions */
    private $admission;

    /**
     * @param callable(string,QueryOptions):array<string,mixed> $run Executes one statement and
     *        returns its result, throwing when the statement fails or times out.
     * @param callable():QueryOptions $admission Fresh query options for each metadata probe.
     */
    public function __construct(ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_LogsHitsCanonicalUrlJoinHelper $joinHelper, ABJ404_Solution_LogsHitsTableMetadata $metadata,
        callable $run, callable $admission) {
        $this->dbCore = $dbCore;
        $this->joinHelper = $joinHelper;
        $this->metadata = $metadata;
        $this->run = $run;
        $this->admission = $admission;
    }

    /**
     * A live rollup for work outside a budgeted rebuild slice (planning, adoption checks, the
     * per-redirect seed): statements run directly and a failed one throws.
     *
     * @param ABJ404_Solution_Logging $logger
     */
    public static function forDirectUse(ABJ404_Solution_DatabaseCore $dbCore, $logger): self {
        $run = static function (string $sql, array $options = array()) use ($dbCore): array {
            $result = $dbCore->queryAndGetResults($sql, $options);
            $error = is_string($result['last_error'] ?? null) ? $result['last_error'] : '';
            if ($error !== '' || ($result['query_succeeded'] ?? null) !== true || !is_array($result['rows'] ?? null)) {
                $failure = new RuntimeException($error !== '' ? $error : 'The logs-hits statement failed without an error message.');
                throw $failure;
            }
            return $result;
        };
        return new self($dbCore, new ABJ404_Solution_LogsHitsCanonicalUrlJoinHelper($dbCore),
            new ABJ404_Solution_LogsHitsTableMetadata($dbCore, $logger), $run, static function (): array { return array(); });
    }

    /** Whether the published table can be advanced in place rather than rebuilt. */
    public function canFold(): bool {
        if (!$this->metadata->hasLastLogIdColumn()
            || !$this->joinHelper->isLogsv2CanonicalUrlBackfillComplete($this->admission)
            || !$this->joinHelper->isRedirectsCanonicalUrlBackfillComplete($this->admission)) {
            return false;
        }
        $error = '';
        $columns = ABJ404_Solution_RedirectsSchemaProbe::columnSet($this->dbCore,
            $this->dbCore->doTableNameReplacements('{wp_abj404_redirects}'), $this->admission, $error);
        return $error === '' && isset($columns['logshits'], $columns['last_used']);
    }

    /**
     * Fold one batch of URL keys from the current log window. Advance the log cursor only after
     * all of its keys have been folded, missing rows inserted, and redirect counts copied.
     *
     * @param State $state
     * @return State
     */
    public function foldUnit(array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): array {
        $start = $state['next_log_id'];
        $lastId = ABJ404_Solution_LogsHitsLogRange::lastIdOfNextRows($this->run, 'LogsHitsLiveRollup#tailBoundary',
            $start, $state['max_log_id'], ABJ404_Solution_LogsHitsRebuildBudget::INITIAL_LOG_CHUNK_SIZE);
        if ($lastId === 0) {
            // Retention can empty the window between slices after a batch committed.
            $this->copyCountsToRedirects($start);
            $state['phase'] = 'tail_stamp';
            return $state;
        }
        $end = $lastId + 1;
        $limit = min($state['chunk_size'], ABJ404_Solution_LogsHitsFoldPolicy::MAX_KEYS);
        $started = ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        $folded = $this->foldNewRows($start, $end, $limit);
        $state['chunk_size'] = min(ABJ404_Solution_LogsHitsFoldPolicy::MAX_KEYS, $budget->nextLogChunkSize($limit,
            max(0.0, ABJ404_Solution_ServiceLocator::clock()->nowFloat() - $started)));
        if ($folded === $limit) {
            // A full batch may leave more keys. Its own last_logid values exclude it from the next batch.
            return $state;
        }
        // allow-unbounded-select: lastIdOfNextRows bounds [start, end) to one primary-key read window.
        $newUrls = 'SELECT DISTINCT l.canonical_url AS u FROM {wp_abj404_logsv2} l FORCE INDEX (PRIMARY) WHERE l.id >= ' . $start . ' AND l.id < ' . $end
            . ' AND EXISTS (SELECT 1 FROM {wp_abj404_redirects} WHERE {wp_abj404_redirects}.canonical_url = '
            . $this->coerce('l.canonical_url', '{wp_abj404_redirects}') . ')';
        $this->insertMissingRows($newUrls, 'k.u', $lastId, '#tailInsertMissing');
        $this->copyCountsToRedirects($start);
        $state['next_log_id'] = $end;
        if ($end > $state['max_log_id']) {
            $state['phase'] = 'tail_stamp';
        }
        return $state;
    }

    /**
     * Advance the published table's watermark to the tail's snapshot. The full-pass epoch is kept, so
     * only a full pass moves the clock that schedules the next reconcile.
     *
     * @param State $state
     * @return State
     */
    public function stampUnit(array $state): array {
        $stamp = ABJ404_Solution_LogsHitsTableStamp::decode($this->metadata->tableComment());
        if ($stamp !== null && $stamp['version'] === 2 && $stamp['full_pass_epoch'] !== null) {
            ($this->run)('/* abj404:src=LogsHitsLiveRollup#tailStamp */ ALTER TABLE {wp_abj404_logs_hits} COMMENT %s',
                array('query_params' => array(ABJ404_Solution_LogsHitsTableStamp::encode(
                    $state['elapsed_time'], $state['max_log_id'], $stamp['full_pass_epoch'], $state['generation']))));
        }
        $state['phase'] = 'complete';
        return $state;
    }

    /**
     * Give redirects that have log history a rollup row now, so a redirect created or re-pointed shows its
     * hits without waiting for the next full pass. One statement, one indexed probe per redirect URL.
     *
     * The insert runs under the rebuild lease, taken here and handed back before returning, so it never runs
     * beside a tail or full pass (see the class comment). Call it without holding the lease yourself: a caller
     * that does would find the lease taken and be refused.
     *
     * @param list<int> $redirectIds
     * @return bool False when the live table cannot be advanced in place or a rebuild pass holds the lease
     *         (the next full pass covers it).
     */
    public function seedMissingRowsForRedirects(array $redirectIds): bool {
        $ids = array_values(array_unique(array_filter(array_map('intval', $redirectIds), static function (int $id): bool { return $id > 0; })));
        if (empty($ids)) {
            return true;
        }
        if (!$this->canFold()) {
            return false;
        }
        // allow-unbounded-select: MAX(id) aggregate; returns a single row
        $maxId = (new ABJ404_Solution_LogsReadResult(($this->run)('SELECT MAX(id) FROM {wp_abj404_logsv2}', array()),
            'seed MAX(id)'))->integerAggregate(true);
        if ($maxId === 0) {
            return true;
        }
        // The newest id is read before the lease is taken, so an empty log table costs no lease write. A tail unit
        // that runs in between and folds logs of one of these URLs inserts its row first (the redirect already
        // exists), and the insert below then finds that row and skips the URL.
        $lease = new ABJ404_Solution_LogsHitsRebuildLock($this->dbCore);
        if (!$lease->acquire()) {
            return false;
        }
        try {
            // allow-unbounded-select: bounded keyset: WHERE id IN (<the redirect ids just written by the caller>) primary-key lookup
            $urls = 'SELECT DISTINCT r.canonical_url AS u FROM {wp_abj404_redirects} r WHERE r.id IN (' . implode(',', $ids) . ')';
            $this->insertMissingRows($urls, $this->coerce('k.u', '{wp_abj404_logsv2}'), $maxId, '#seedInsertMissing');
            return true;
        } finally {
            $lease->release();
        }
    }

    /**
     * Insert, for URLs that have no rollup row yet, a row built from the URL's whole history up to $lastId.
     *
     * @param string $urlsSql A SELECT of the candidate URLs as column `u`.
     * @param string $logsKey The expression of `k.u` comparable with logsv2.canonical_url.
     */
    private function insertMissingRows(string $urlsSql, string $logsKey, int $lastId, string $tag): void {
        $rollupKey = $this->coerce('k.u', '{wp_abj404_logs_hits}');
        ($this->run)('/* abj404:src=LogsHitsLiveRollup' . $tag . ' */ INSERT INTO {wp_abj404_logs_hits} '
            . '(requested_url, logsid, last_used, logshits, failed_hits, last_logid) SELECT ' . $rollupKey
            . ', MIN(a.id), MAX(a.timestamp), COUNT(*), ' . sprintf(self::FAILED_HITS_SUM, 'a', 'a') . ', ' . $lastId
            . ' FROM (' . $urlsSql . ') k LEFT JOIN {wp_abj404_logs_hits} existing ON existing.requested_url = ' . $rollupKey
            . ' INNER JOIN {wp_abj404_logsv2} a ON a.canonical_url = ' . $logsKey . ' AND a.id <= ' . $lastId
            . ' WHERE existing.requested_url IS NULL GROUP BY ' . $rollupKey, array());
    }

    /** Add this window's hits to one batch of existing URL keys and return the actual change count. */
    private function foldNewRows(int $start, int $end, int $limit): int {
        $newest = $end - 1;
        // The grouped, limited batch drives indexed lookups of the live rows on MySQL and MariaDB.
        $result = ($this->run)('/* abj404:src=LogsHitsLiveRollup#tailFold */ UPDATE ('
            . 'SELECT k.requested_url AS requested_url, MIN(l.id) AS first_id, MAX(l.timestamp) AS newest, COUNT(*) AS hits, '
            . sprintf(self::FAILED_HITS_SUM, 'l', 'l') . ' AS failed FROM {wp_abj404_logsv2} l FORCE INDEX (PRIMARY) '
            . 'STRAIGHT_JOIN {wp_abj404_logs_hits} k FORCE INDEX (requested_url) '
            . 'ON k.requested_url = ' . $this->coerce('l.canonical_url', '{wp_abj404_logs_hits}')
            . ' WHERE l.id >= ' . $start . ' AND l.id < ' . $end . ' AND l.id > k.last_logid AND k.last_logid < ' . $newest
            . ' GROUP BY k.requested_url ORDER BY NULL LIMIT ' . $limit . ') d '
            . 'STRAIGHT_JOIN {wp_abj404_logs_hits} h FORCE INDEX (requested_url) ON h.requested_url = d.requested_url '
            . 'SET h.logshits = h.logshits + d.hits, h.failed_hits = h.failed_hits + d.failed, '
            . 'h.last_used = GREATEST(COALESCE(h.last_used, 0), d.newest), h.logsid = COALESCE(h.logsid, d.first_id), '
            . 'h.last_logid = ' . $newest . ' WHERE h.last_logid < ' . $newest, array());
        $folded = $result['query_rows_affected'] ?? null;
        if (!is_int($folded) || $folded < 0 || $folded > $limit) {
            throw new UnexpectedValueException('The logs-hits tail fold returned an invalid affected-row count.');
        }
        return $folded;
    }

    /**
     * Copy the counts of every row this pass has advanced onto the redirects that share its URL, one batch of
     * redirects per statement.
     *
     * A single rollup URL can match many redirects. The copy reads the next batch of redirect keys with an
     * advanced rollup row and writes exactly those. Each statement sets the redirect to the rollup row's totals, so a
     * copy that stopped part way (the slice ran out of time, or a statement lost a lock wait) is replayed from its
     * first batch when the unit is retried, and the redirects it had already reached are written the same values
     * again. The unit's cursor moves only after the whole copy succeeded ({@see self::foldUnit()}), and `$this->run`
     * keeps the slice's own time limit, lease check and adaptive unit size, so the copy needs no pacing of its own.
     */
    private function copyCountsToRedirects(int $start): void {
        $after = 0;
        do {
            $redirectIds = $this->nextRedirectsToCopy($start, $after);
            if (empty($redirectIds)) {
                return;
            }
            ($this->run)('/* abj404:src=LogsHitsLiveRollup#tailDenormalize */ UPDATE {wp_abj404_logs_hits} h INNER JOIN {wp_abj404_redirects} r '
                . 'ON r.canonical_url = ' . $this->coerce('h.requested_url', '{wp_abj404_redirects}')
                . ' SET r.logshits = h.logshits, r.last_used = h.last_used WHERE h.last_logid >= ' . $start
                . ' AND r.id IN (' . implode(',', $redirectIds) . ')', array());
            $after = $redirectIds[count($redirectIds) - 1];
        } while (count($redirectIds) >= ABJ404_Solution_BoundedWriteSweep::BATCH_SIZE);
    }

    /**
     * The keys of the next batch of redirects, past `$after` in key order, whose URL has a rollup row this pass
     * advanced (`last_logid >= $start`).
     *
     * @return list<int> At most one batch of positive ids; fewer than a batch means no redirect is left.
     */
    private function nextRedirectsToCopy(int $start, int $after): array {
        $result = ($this->run)('/* abj404:src=LogsHitsLiveRollup#tailRedirectBatch */ SELECT r.id AS id FROM {wp_abj404_logs_hits} h '
            . 'INNER JOIN {wp_abj404_redirects} r ON r.canonical_url = ' . $this->coerce('h.requested_url', '{wp_abj404_redirects}')
            . ' WHERE h.last_logid >= %d AND r.id > %d ORDER BY r.id ASC LIMIT %d',
            array('query_params' => array($start, $after, ABJ404_Solution_BoundedWriteSweep::BATCH_SIZE)));
        $ids = array();
        foreach ((new ABJ404_Solution_LogsReadResult($result, 'logs-hits redirect copy batch'))->rows() as $row) {
            $id = isset($row['id']) && is_scalar($row['id']) ? (int)$row['id'] : 0;
            if ($id <= $after) {
                throw new UnexpectedValueException('The logs-hits redirect copy batch returned a key that is not past the previous batch.');
            }
            $ids[] = $id;
        }
        return $ids;
    }

    /**
     * Make an expression of one table's key comparable with another table's canonical key column,
     * converting the expression and never the indexed column it is compared with.
     */
    private function coerce(string $expression, string $targetTableToken): string {
        $column = $targetTableToken === '{wp_abj404_logs_hits}' ? 'requested_url' : 'canonical_url';
        return $this->dbCore->collationHelper()->coerceExpressionToColumnCollation($expression,
            array('table' => $this->dbCore->doTableNameReplacements($targetTableToken), 'column' => $column), $this->admission);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsHitsLiveRollup::class);
}
