<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: exercised by RedirectsDenormMaintenanceIntegrationTest

/**
 * Real-time maintenance of the four denormalized derived columns on
 * wp_abj404_redirects (Denorm Step 3c, i461).
 *
 * Step 3a backfilled the columns once; Step 3b reads off them and live-resolves
 * the visible page for DISPLAY freshness. This service keeps the STORED columns
 * (which order the FULL, off-page result set) current in real time so a sort or
 * filter that reaches rows beyond the visible page still sees fresh values:
 *
 *   - dest_for_view + published_status are recomputed when a redirect is
 *     created or edited (the add/edit write path), and when the post or term a
 *     redirect targets changes (save_post / transition_post_status /
 *     deleted_post / edited_term, dispatched by
 *     {@see ABJ404_Solution_RedirectsDenormContentHooks} via a final_dest
 *     reverse lookup).
 *   - logshits + last_used are written back onto the redirect rows when the
 *     logs_hits rollup rebuilds ({@see ABJ404_Solution_LogsHitsRollupService}).
 *
 * Per-type dest/published resolution is delegated to
 * {@see ABJ404_Solution_RedirectsDenormColumnSql} so it never drifts from the
 * one-time backfill. Every write DEGRADES GRACEFULLY (defensive philosophy
 * #2/#7/#8): a schema-drifted table missing the columns, or a read-only replica
 * / disk-full host with the write block active, skips silently; a query error
 * is logged as a warning by queryAndGetResults (the centralized DAO error
 * handler) and never raised to the admin or emailed.
 *
 * This is a data-access service: it issues SQL and holds no business or
 * presentation logic. WordPress-hook argument extraction lives in the content
 * hooks class; cache invalidation lives in the write services that call it.
 */
class ABJ404_Solution_RedirectsDenormMaintenanceService {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_TableReadinessGate */
    private $readiness;

    /** @var array<string,bool>|null Memoized lowercased column-name set of the
     *  redirects table (one SHOW COLUMNS per instance), the source for both the
     *  dest_for_view presence check and the narrow sort-key presence gates. */
    private $redirectsColumnSetCache = null;

    /**
     * Redirect-id batch size for the chunked logs_hits write-back. A full-table
     * UPDATE JOIN over every redirect row can lock / heavily load the redirects
     * table on slow shared hosting exactly while the admin is reading it
     * (report.md Finding 5); chunking by id bounds each statement's row count and
     * lock duration. Matches the backfill/reconcile chunk size.
     */
    const WRITE_BACK_CHUNK_SIZE = 1000;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Logging|null $logging
     */
    public function __construct(ABJ404_Solution_DatabaseCore $dbCore, $logging = null) {
        $this->dbCore = $dbCore;
        $this->logger = $logging !== null ? $logging : ABJ404_Solution_ServiceLocator::get('logging');
        $this->readiness = new ABJ404_Solution_TableReadinessGate(
            $dbCore,
            $dbCore->tableNameResolver()
        );
    }

    /**
     * Recompute dest_for_view + published_status for an explicit list of
     * redirect ids. Used by the add/edit write path and upgrade write-back.
     *
     * Idempotent: re-running on the same ids recomputes the same values from the
     * same sources. Touches only dest_for_view + published_status; logshits /
     * last_used are owned by the rollup write-back and keep their values.
     *
     * @param array<int, int|string> $ids
     * @return bool True only when every existing projection statement succeeds.
     */
    public function recomputeByRedirectIds(array $ids): bool {
        $cleanIds = array();
        foreach ($ids as $id) {
            $intId = is_scalar($id) ? (int)$id : 0;
            if ($intId > 0) {
                $cleanIds[$intId] = $intId;
            }
        }
        $redirectIds = array_values($cleanIds);
        $offset = 0;
        return $this->recomputePages(static function (ABJ404_Solution_BoundedWriteSweep $sweep) use ($redirectIds, &$offset): array {
            $pageIds = array_slice($redirectIds, $offset, $sweep->batchSize());
            $offset += count($pageIds);
            return array('ids' => $pageIds, 'complete' => $offset === count($redirectIds));
        });
    }

    /**
     * Use one budget for finding and projecting each admitted page. A destination
     * page can hold only redirects of other types and still advance the cursor.
     *
     * @param callable(ABJ404_Solution_BoundedWriteSweep): (array{ids: list<int>, complete: bool}|null) $readPage
     *     The next page, or null when its read failed.
     * @return bool True when at least one batch was projected and the source was exhausted.
     */
    private function recomputePages(callable $readPage): bool {
        $sweep = new ABJ404_Solution_BoundedWriteSweep($this->dbCore);
        $projected = false;
        do {
            $page = $readPage($sweep);
            if ($page === null) {
                return false;
            }
            if ($page['ids'] !== array()) {
                if ($sweep->isSpent()) {
                    // A read can spend the remaining budget before the projection starts.
                    break;
                }
                if (!$projected && !$this->projectionWritesAllowed()) {
                    return false;
                }
                if (!$this->recomputeBatch($page['ids'], $sweep)) {
                    return false;
                }
                $projected = true;
            }
            if ($page['complete']) {
                return $projected;
            }
        } while (!$sweep->isSpent());
        $this->logger->debugMessage('Denorm recompute spent its budget. The next recompute or nightly reconcile can finish.');
        return false;
    }

    /** Check the write gates when the first matching page is ready to project. */
    private function projectionWritesAllowed(): bool {
        if (!$this->denormColumnsPresent()) {
            // Schema drift: the column-add ALTER never completed. Nothing to
            // maintain; the live resolver still renders the visible page.
            $this->logger->debugMessage('Denorm recompute skipped: denorm columns absent (schema drift).');
            return false;
        }
        if ($this->dbCore->noticeState()->isWriteBlockActive()) {
            // Read-only replica / disk full: skip the write, never error.
            $this->logger->debugMessage('Denorm recompute skipped: DB write block active (read-only / disk full).');
            return false;
        }
        return true;
    }

    /**
     * Send the dest_for_view + published_status statements for one batch of redirect ids.
     *
     * @param array<int, int> $batchIds The batch, at most the sweep's batch size.
     * @param ABJ404_Solution_BoundedWriteSweep $sweep The run's pacer, which sends and times each statement.
     * @return bool True when every statement of the batch succeeded.
     */
    private function recomputeBatch(array $batchIds, ABJ404_Solution_BoundedWriteSweep $sweep): bool {
        $redirectsTable = $this->dbCore->doTableNameReplacements('{wp_abj404_redirects}');
        // Gate the narrow sort-key UPDATEs on column presence: those columns are
        // added by a separate ALTER that can lag the dest_for_view add, and an
        // UPDATE against a missing column would error (logged as a warning by
        // queryAndGetResults) and skip the rest of the recompute for this id.
        $columns = $this->redirectsColumnSet();
        $idClause = ABJ404_Solution_RedirectsDenormColumnSql::buildIdClauses($batchIds)['aliased'];
        $statements = ABJ404_Solution_RedirectsDenormColumnSql::buildDestPublishedStatements(array(
            'redirects_table' => $redirectsTable,
            'id_clause' => $idClause,
            'recompute' => true,
            'include_dest_sort_key' => isset($columns['dest_sort_key']),
            'include_url_sort_key' => isset($columns['url_sort_key']),
        ));
        foreach ($statements as $statement) {
            // queryAndGetResults is the centralized error handler: a write
            // failure on a read-only / disk-full host is logged there as a
            // warning and never surfaced. Stop after the first failing
            // statement (same stop-on-first-error shape as the sibling chunk
            // writer, RedirectsDenormChunkResolver::runChunkWrite(), and this
            // class's own writeBackLogsHitsColumns()) rather than continuing
            // to hammer a table that is already erroring; the next edit or
            // the nightly Step 3d reconcile retries the recompute from a
            // clean state. This is a best-effort DISPLAY/sort cache, not
            // authoritative row data, so a transaction is unnecessary here --
            // unlike RedirectConditionsRepository/RedirectWriteService, a
            // partial write just means a stale sort key until the next
            // recompute, not lost or hybrid user data.
            $result = $sweep->send($statement, array());
            $lastError = isset($result['last_error']) && is_string($result['last_error']) ? $result['last_error'] : '';
            if (($result['query_succeeded'] ?? false) !== true || $lastError !== '') {
                $reason = $lastError !== ''
                    ? 'a write error: ' . $lastError
                    : 'the driver refused the write without exposing an error';
                $this->logger->debugMessage('recomputeByRedirectIds stopped after ' . $reason . '.');
                return false;
            }
        }
        return true;
    }

    /**
     * Recompute the POST redirects to the given post within the sweep budget.
     * Invoked when a post is saved, transitions status, or is deleted.
     *
     * @param int $postId
     * @return bool True only when projection succeeded and no caller transaction remains active.
     */
    public function recomputeForChangedPost(int $postId): bool {
        if ($postId <= 0) {
            return false;
        }
        if (!$this->recomputeForDestination(array((int)ABJ404_TYPE_POST), $postId)) {
            return false;
        }
        // Probe after all work: autocommit=0 can open a caller transaction on
        // the reverse lookup itself, even when the projection writes succeed.
        return !$this->dbCore->transactionExecutor()->hasActiveTransaction();
    }

    /**
     * Recompute the CAT/TAG redirects to the given term within the sweep budget.
     * Invoked when a term is edited.
     *
     * @param int $termId
     * @return void
     */
    public function recomputeForChangedTerm(int $termId): void {
        if ($termId <= 0) {
            return;
        }
        $this->recomputeForDestination(
            array((int)ABJ404_TYPE_CAT, (int)ABJ404_TYPE_TAG),
            $termId
        );
    }

    /**
     * Page the destination index in primary-key order (KD-831). Forcing the
     * final_dest prefix key avoids scanning unrelated destinations. MySQL can
     * seek on the implicit InnoDB id suffix, while MariaDB can still sort the
     * destination range. Charge each read to the projection's budget. Page the
     * destination rows before skipping redirects of other object types.
     *
     * @param non-empty-list<int> $types
     * @param int $finalDestId
     * @return bool True when matching redirects were projected and the scan finished.
     */
    private function recomputeForDestination(array $types, int $finalDestId): bool {
        if ($this->readiness->isKnownAbsent('{wp_abj404_redirects}')) {
            return false;
        }
        $sql = 'SELECT id, type IN (' . implode(',', $types) . ') AS matches_type '
            . 'FROM {wp_abj404_redirects} FORCE INDEX (final_dest) WHERE final_dest = %s AND id > %d ORDER BY id LIMIT %d';
        $afterId = 0;
        return $this->recomputePages(static function (ABJ404_Solution_BoundedWriteSweep $sweep) use ($sql, $finalDestId, &$afterId): ?array {
            $limit = $sweep->batchSize();
            $result = ABJ404_Solution_DatabaseReadResultValidator::confirm(
                $sweep->send($sql, array((string)$finalDestId, $afterId, $limit)),
                'The redirect destination page'
            );
            if ($result['last_error'] !== '') {
                return null;
            }
            $ids = array();
            foreach ($result['rows'] as $row) {
                $id = ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1);
                if ($id === null || $id <= $afterId) {
                    return null;
                }
                $afterId = $id;
                $matchesType = $row['matches_type'] ?? null;
                if ($matchesType === 1 || $matchesType === '1') {
                    $ids[] = $id;
                }
            }
            return array('ids' => $ids, 'complete' => count($result['rows']) < $limit);
        });
    }

    /**
     * Write the rolled-up hit count + last-used timestamp from the freshly
     * rebuilt wp_abj404_logs_hits table back onto every redirect row, keyed on
     * canonical URL. Called by the rollup after a successful rebuild so the
     * STORED logshits / last_used columns (used to order the full set) stay
     * current without waiting for the nightly reconcile.
     *
     * Degrades the same way as the recompute path: no columns, no logs_hits
     * table, or an active write block -> skip, never throw.
     *
     * @return void
     */
    public function writeBackLogsHitsColumns(): void {
        if (!$this->logsHitsTableExists()) {
            $this->logger->debugMessage(__FUNCTION__ . ' skipped: logs_hits rollup table absent.');
            return;
        }
        $cursor = 0;
        while (true) {
            $result = ABJ404_Solution_RedirectsHitsWriteBack::writeHitsChunk(
                $this->dbCore,
                $this->logger,
                array(
                'after_id' => $cursor,
                'limit' => self::WRITE_BACK_CHUNK_SIZE,
                )
            );
            if (!empty($result['error'])) {
                break;
            }
            $cursor = (int)$result['cursor'];
            if (!empty($result['complete'])) {
                break;
            }
        }
    }

    /**
     * Show a redirect that was just created or re-pointed the hits its URL already has, without waiting
     * for the daily full rollup pass: give the URL a rollup row from its log history when it has none,
     * then copy the rollup row's hit columns onto exactly these redirects (a URL with no hits reads 0/0,
     * which also clears the count a re-pointed redirect carried from its old URL).
     *
     * Best-effort like every derived-column write: a table that cannot be advanced in place or that a
     * rebuild pass holds the lease of (the next full pass covers it), a write block or a failed statement
     * skips with a warning and never fails the redirect write that called it.
     *
     * @param array<int, int|string> $ids
     * @return bool True when the redirects' hit columns now reflect the rollup.
     */
    public function seedHitsForRedirectIds(array $ids): bool {
        $redirectIds = array();
        foreach ($ids as $id) {
            if (is_scalar($id) && (int)$id > 0) {
                $redirectIds[(int)$id] = (int)$id;
            }
        }
        if (empty($redirectIds) || $this->dbCore->noticeState()->shouldSkipNonEssentialDbWrites()) {
            return false;
        }
        $redirectIds = array_values($redirectIds);
        try {
            $rollup = ABJ404_Solution_LogsHitsLiveRollup::forDirectUse($this->dbCore, $this->logger);
            if (!$rollup->seedMissingRowsForRedirects($redirectIds)) {
                $this->logger->debugMessage(__FUNCTION__ . ' skipped: the rollup cannot be advanced in place now (not foldable yet, or a rebuild pass holds its lease).');
                return false;
            }
            $error = ABJ404_Solution_RedirectsHitsWriteBack::writeHitsForRedirectIds(
                $this->dbCore, $this->logger, $redirectIds);
        } catch (Throwable $e) {
            $this->logger->warnCaught(__FUNCTION__ . ' failed; the next rollup pass covers these redirects.', $e);
            return false;
        }
        if ($error !== '') {
            // queryAndGetResults has already logged the failed write; only record that this path stopped.
            $this->logger->debugMessage(__FUNCTION__ . ' stopped after a write error: ' . $error);
            return false;
        }
        return true;
    }

    /**
     * Whether the four Step 3a denorm columns exist on wp_abj404_redirects
     * (probed via the dest_for_view sentinel column). Derived from the memoized
     * column-set probe.
     *
     * @return bool
     */
    private function denormColumnsPresent(): bool {
        return isset($this->redirectsColumnSet()['dest_for_view']);
    }

    /**
     * Lowercased column-name set of wp_abj404_redirects via one SHOW COLUMNS,
     * memoized per instance after a successful non-empty probe. A failed/empty
     * probe yields an uncached empty set, so an in-request schema repair can be
     * observed by the next call. Every
     * presence check (dest_for_view, dest_sort_key, url_sort_key) degrades to
     * false -- the safe schema-drift fallback (skip the write / omit the UPDATE).
     *
     * @return array<string, bool>
     */
    private function redirectsColumnSet(): array {
        if ($this->redirectsColumnSetCache !== null) {
            return $this->redirectsColumnSetCache;
        }
        if ($this->readiness->isKnownAbsent('{wp_abj404_redirects}')) {
            return array();
        }
        $table = $this->dbCore->doTableNameReplacements('{wp_abj404_redirects}');
        $result = $this->dbCore->queryAndGetResults(
            "SHOW COLUMNS FROM " . $table,
            array('log_errors' => false)
        );
        $lastError = isset($result['last_error']) && is_scalar($result['last_error'])
            ? trim((string)$result['last_error']) : '';
        if ($lastError !== '' || !empty($result['timed_out'])) {
            return array();
        }
        $rows = is_array($result['rows'] ?? null) ? $result['rows'] : array();
        $set = array();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($row as $key => $value) {
                if (strtolower((string)$key) === 'field' && is_scalar($value)) {
                    $set[strtolower((string)$value)] = true;
                    break;
                }
            }
        }
        if (!empty($set)) {
            $this->redirectsColumnSetCache = $set;
        }
        return $set;
    }

    /**
     * Existence probe for the logs_hits rollup table. A stripped-down install
     * that never built the rollup table skips the write-back rather than
     * erroring on a missing table.
     *
     * @return bool
     */
    private function logsHitsTableExists(): bool {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_var')) {
            return false;
        }
        $logsTable = $this->dbCore->doTableNameReplacements('{wp_abj404_logs_hits}');
        // Schema existence probe; routing a SHOW TABLES through
        // queryAndGetResults would log a benign "table missing" error on a
        // stripped install.
        // @utf8-audit: opt-out - $logsTable is an internally resolved plugin table name (doTableNameReplacements); system-controlled, cannot contain invalid UTF-8.
        // DAO-bypass-approved: SHOW TABLES schema existence probe.
        $found = ABJ404_Solution_DatabaseDriverCall::getVar($wpdb, "SHOW TABLES LIKE '" . esc_sql($logsTable) . "'");
        return $found === $logsTable;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectsDenormMaintenanceService::class);
}
