<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * One-time data backfills and cache invalidations triggered by a column that
 * was just added to a plugin table.
 *
 * Peer of the other column-triggered backfill components
 * ({@see ABJ404_Solution_DatabaseUpgradeCanonicalUrlBackfill},
 * {@see ABJ404_Solution_DatabaseUpgradeRedirectsDenormBackfill}): those make
 * sure a column EXISTS, this one seeds the data that a column needs once it
 * does. Reached from
 * {@see ABJ404_Solution_DatabaseUpgradeSchemaDiff::verifyColumns()}, the only
 * caller that verifies both new and already-present columns needing data work.
 *
 * Extracted from ABJ404_Solution_DatabaseTableDdlExecutor, where it shared a
 * file with permanent-DDL discovery and execution but never shared a call
 * graph with them: nothing in that file called it and it called nothing in
 * that file, and it owned that file's only use of the content repository.
 * Seeding table DATA is a different job from executing table DDL; the two only
 * ever met because both happen during an upgrade.
 */
class ABJ404_Solution_DatabaseUpgradeAddedColumnBackfill extends ABJ404_Solution_DatabaseUpgradeComponent {

    private const MIN_LOG_ID_BATCH_SIZE = 500;
    /** @var array<string,ABJ404_Solution_MinLogIdBackfillContinuation> Request-local coordinators by table. */
    private $minLogIdContinuations = array();

    /**
     * Post-creation, column-triggered one-time data backfills. Dispatches
     * on (tableName, colName) to exactly two cases:
     *  - abj404_logsv2.min_log_id: runs the seed SQL (backfillLogsMinLogId)
     *    and ensures the composite index that depends on it.
     *  - abj404_permalink_cache.url_length: truncates the permalink cache
     *    so the new column gets populated on next rebuild.
     * Any other (tableName, colName) pair is a no-op.
     *
     * Takes a single associative array (rather than two positional strings)
     * so the table name and column name -- both plain strings -- cannot be
     * silently transposed at the call site.
     *
     * @param array{tableName: string, colName: string} $context
     * @return void
     */
    public function runBackfillsForAddedColumn(array $context) {
        $tableName = isset($context['tableName']) && is_string($context['tableName']) ? $context['tableName'] : '';
        $colName = isset($context['colName']) && is_string($context['colName']) ? $context['colName'] : '';
        if (empty($tableName)) {
            return;
        }

        if (strpos($tableName, 'abj404_logsv2') !== false && $colName == 'min_log_id') {
            $this->backfillLogsMinLogId($tableName);
        }
        if (strpos($tableName, 'abj404_permalink_cache') !== false && $colName == 'url_length') {
            // clear the permalink cache so that the url length column will be populated.
            // this could be more efficient but I'll assume that's not necessary.
            $this->contentRepo->truncatePermalinkCacheTable();
        }
    }

    /**
     * Continue resumable backfills even after the triggering column exists.
     * A failed or partially completed data update must remain reachable on the
     * next schema verification.
     *
     * @param string $tableName
     * @param string|null $bundledLogsDdl
     * @return void
     */
    public function runPendingBackfills(string $tableName, ?string $bundledLogsDdl = null): void {
        if (strpos($tableName, 'abj404_logsv2') !== false) {
            $this->backfillLogsMinLogId($tableName, $bundledLogsDdl);
        }
        if (strpos($tableName, 'abj404_permalink_cache') !== false) {
            // NULL is the existing pending marker. Keep it intact on a failed
            // read or truncate so a later normal verification can retry.
            $result = $this->dbCore->queryAndGetResults(
                'select id from ' . $tableName . ' where url_length is null limit 1', array('log_errors' => false));
            $rows = $result['rows'] ?? null;
            $id = is_array($rows) && is_array($rows[0] ?? null)
                ? ABJ404_Solution_ExactInteger::read($rows[0]['id'] ?? null, 0) : null;
            if ($id !== null && ($result['query_succeeded'] ?? null) === true && ($result['last_error'] ?? null) === ''
                    && (!array_key_exists('timed_out', $result) || $result['timed_out'] === false)) {
                $this->contentRepo->truncatePermalinkCacheTable();
            }
        }
    }

    /**
     * One-time backfill for the abj404_logsv2.min_log_id column: runs the
     * seed SQL, then ensures the composite index that depends on it exists.
     * Extracted out of runBackfillsForAddedColumn() so that method stays a plain
     * column-name dispatcher; the data-access step (SQL file load + execute)
     * lives in its own method instead of inline in the dispatch logic.
     *
     * @param string $tableName
     * @param string|null $bundledLogsDdl
     * @return void
     */
    private function backfillLogsMinLogId($tableName, ?string $bundledLogsDdl = null) {
        $this->minLogIdContinuation($tableName)->runForeground($bundledLogsDdl);
    }

    /** Upgrade-only: a 4.4.x admin view calls this after an update swapped the files. The next request recovers the queued event. */
    public function armMinLogIdCronFallback(): bool {
        return false;
    }

    /** Continue the resumable min_log_id pass from the registered cron hook. */
    public function runScheduledMinLogIdBackfill(): void {
        $tableName = $this->dbCore->doTableNameReplacements('{wp_abj404_logsv2}');
        if (!is_string($tableName) || $tableName === '') {
            $this->logger->warn('Cannot continue min_log_id backfill: log table name is unreadable.');
            return;
        }

        $this->minLogIdContinuation($tableName)->runScheduled();
    }

    /** Resolve the site-specific continuation and lock used by cron recovery. */
    public function minLogIdRecovery(): ABJ404_Solution_MinLogIdBackfillContinuation {
        $table = $this->dbCore->doTableNameReplacements('{wp_abj404_logsv2}');
        if (!is_string($table) || $table === '') {
            throw new UnexpectedValueException('Cannot continue min_log_id backfill: log table name is unreadable.');
        }
        return $this->minLogIdContinuation($table);
    }

    private function minLogIdContinuation(string $table): ABJ404_Solution_MinLogIdBackfillContinuation {
        if (!isset($this->minLogIdContinuations[$table])) {
            $this->minLogIdContinuations[$table] = new ABJ404_Solution_MinLogIdBackfillContinuation(array(
                'table' => $table, 'sync' => $this->syncUtils, 'clock' => ABJ404_Solution_ServiceLocator::clock(),
                'batch' => function (?string $bundledLogsDdl = null) use ($table): array {
                    return $this->runMinLogIdBatch($table, $bundledLogsDdl);
                },
                'schedule' => function (int $delaySeconds = 1): void { $this->scheduleMinLogIdContinuation($delaySeconds); },
            ));
        }
        return $this->minLogIdContinuations[$table];
    }

    /**
     * Forget a completed pass when the min_log_id column is physically added
     * again in the same plugin release.
     *
     * @return bool Whether the old pass was removed or was already absent.
     */
    public function resetMinLogIdBackfill(string $tableName): bool {
        return $this->stateStore()->forget($this->dbCore->doTableNameReplacements($tableName));
    }

    /**
     * @return array{complete: bool, progressed: bool}
     */
    private function runMinLogIdBatch(string $tableName, ?string $bundledLogsDdl): array {
        $tableName = $this->dbCore->doTableNameReplacements($tableName);
        if ($tableName === '') {
            $this->logger->warn('Cannot run min_log_id backfill: log table name is unreadable.');
            return array('complete' => false, 'progressed' => false);
        }
        $state = $this->stateStore()->readOrFresh($tableName);
        if ($state['complete']) {
            $this->upgrades()->indexesUpgrade()->ensureLogsCompositeIndex($tableName, $bundledLogsDdl);
            return array('complete' => true, 'progressed' => false);
        }

        if ($state['ceiling'] === null) {
            $ceilingResult = $this->dbCore->queryAndGetResults(
                'select max(id) as max_id from ' . $tableName
            );
            if (!$this->querySucceeded($ceilingResult, $tableName, 'ceiling')) {
                return array('complete' => false, 'progressed' => false);
            }
            $ceiling = $this->readMaxId($ceilingResult, $tableName);
            if ($ceiling === null) {
                return array('complete' => false, 'progressed' => false);
            }
            $state['ceiling'] = $ceiling;
        }

        if ($state['cursor'] >= $state['ceiling']) {
            return $this->completeMinLogIdPass($tableName, $state, $bundledLogsDdl);
        }

        $idResult = $this->queryMinLogIdBatchIds($tableName, $state);
        if (!$this->querySucceeded($idResult, $tableName, 'candidate lookup')) {
            return array('complete' => false, 'progressed' => false);
        }
        $ids = $this->readMinLogIdBatchIds($idResult, $state, $tableName);
        if ($ids === null) {
            return array('complete' => false, 'progressed' => false);
        }
        if ($ids === array()) {
            return $this->completeMinLogIdPass($tableName, $state, $bundledLogsDdl);
        }

        // Which rows are first is decided by the write itself, from the table as it is then: retention and the
        // table-full trim delete rows (carrying the flag to a survivor) at any moment, so markers read earlier
        // could be written over a flag they just moved (KD-846).
        $urlIndexHint = ABJ404_Solution_RedirectsSchemaProbe::requestedUrlIndexIsOptimizerUsable($this->dbCore, $tableName)
            ? ' force index (requested_url)' : '';
        $query = ABJ404_Solution_LogFirstRowFlag::flagFirstRowsSql($tableName, $ids, $urlIndexHint);
        $queryResponse = $this->dbCore->queryAndGetResults($query);
        if (!$this->querySucceeded($queryResponse, $tableName, 'update')) {
            return array('complete' => false, 'progressed' => false);
        }
        // Retention can delete batch ids before the update and some rows may already hold their final value.
        $rowsAffected = $queryResponse['rows_affected'] ?? null;
        if (!is_int($rowsAffected) && !is_numeric($rowsAffected)) {
            $this->logger->errorMessage(
                'min_log_id backfill query returned invalid rows_affected type ('
                . gettype($rowsAffected) . ') for ' . $tableName
                . '. Skipping composite index creation this run; will retry on the next upgrade check.'
            );
            return array('complete' => false, 'progressed' => false);
        }

        $state['cursor'] = $ids[count($ids) - 1];
        $state['complete'] = count($ids) < self::MIN_LOG_ID_BATCH_SIZE;
        if (!$this->stateStore()->persist($tableName, $state)) {
            return array('complete' => false, 'progressed' => false);
        }
        if ($state['complete']) {
            $this->upgrades()->indexesUpgrade()->ensureLogsCompositeIndex($tableName, $bundledLogsDdl);
        } else {
            $this->scheduleMinLogIdContinuation();
        }
        return array('complete' => $state['complete'], 'progressed' => true);
    }

    /**
     * Read the next bounded batch of log ids, in ascending order.
     *
     * @param array{cursor: int, ceiling: int} $state
     * @return array<string, mixed>
     */
    private function queryMinLogIdBatchIds(string $tableName, array $state): array {
        return $this->dbCore->queryAndGetResults(
            'select id from ' . $tableName . ' where id > ' . $state['cursor']
            . ' and id <= ' . $state['ceiling'] . ' order by id asc limit ' . self::MIN_LOG_ID_BATCH_SIZE
        );
    }

    /**
     * Built per call: the logger can be swapped by replaceDatabaseUpgradeDependencies().
     */
    private function stateStore(): ABJ404_Solution_MinLogIdBackfillStateStore {
        return new ABJ404_Solution_MinLogIdBackfillStateStore($this->logger);
    }

    /**
     * @param array{release: string, table: string, cursor: int, ceiling: int|null, complete: bool} $state
     * @return array{complete: bool, progressed: bool}
     */
    private function completeMinLogIdPass(string $tableName, array $state, ?string $bundledLogsDdl): array {
        $state['complete'] = true;
        if (!$this->stateStore()->persist($tableName, $state)) {
            return array('complete' => false, 'progressed' => false);
        }
        $this->upgrades()->indexesUpgrade()->ensureLogsCompositeIndex($tableName, $bundledLogsDdl);
        return array('complete' => true, 'progressed' => true);
    }

    /** @param array<string, mixed> $result */
    private function querySucceeded(array $result, string $tableName, string $step): bool {
        $timedOut = $result['timed_out'] ?? false;
        if ($timedOut === true) {
            $nativeError = is_string($result['last_error'] ?? null) && $result['last_error'] !== ''
                ? ': ' . $result['last_error'] : '';
            $this->logger->errorMessage(
                'min_log_id backfill query timed out for ' . $tableName . ' during ' . $step
                . $nativeError . '. Skipping composite index creation this run; will retry on the next upgrade check.'
            );
            return false;
        }
        if (array_key_exists('timed_out', $result) && !is_bool($timedOut)) {
            $this->logger->errorMessage(
                'min_log_id backfill query returned invalid timed_out type (' . gettype($timedOut) . ') for '
                . $tableName . ' during ' . $step
                . '. Skipping composite index creation this run; will retry on the next upgrade check.'
            );
            return false;
        }

        $querySucceeded = $result['query_succeeded'] ?? null;
        if ($querySucceeded !== true) {
            if (!array_key_exists('query_succeeded', $result)) {
                $diagnostic = 'missing query_succeeded';
            } elseif (!is_bool($querySucceeded)) {
                $diagnostic = 'invalid query_succeeded type (' . gettype($querySucceeded) . ')';
            } else {
                $diagnostic = 'query_succeeded=false';
            }
            $nativeError = is_string($result['last_error'] ?? null) && $result['last_error'] !== ''
                ? ': ' . $result['last_error'] : '';
            $this->logger->errorMessage(
                'min_log_id backfill query failed for ' . $tableName . ' during ' . $step
                . ' (' . $diagnostic . ')' . $nativeError
                . '. Skipping composite index creation this run; will retry on the next upgrade check.'
            );
            return false;
        }

        $lastError = $result['last_error'] ?? null;
        if (!is_string($lastError)) {
            $this->logger->errorMessage(
                'min_log_id backfill query returned invalid last_error type (' . gettype($lastError) . ') for '
                . $tableName . '. Skipping composite index creation this run; will retry on the next upgrade check.'
            );
            return false;
        }
        if ($lastError !== '') {
            $this->logger->errorMessage(
                'min_log_id backfill query failed for ' . $tableName . ' during ' . $step . ': ' . $lastError
                . '. Skipping composite index creation this run; will retry on the next upgrade check.'
            );
            return false;
        }
        return true;
    }

    /** @param array<string, mixed> $result */
    private function readMaxId(array $result, string $tableName): ?int {
        $rows = $result['rows'] ?? null;
        if (!is_array($rows) || empty($rows) || !is_array($rows[0] ?? null)) {
            $this->logger->errorMessage('min_log_id backfill returned unreadable MAX(id) metadata for '
                . $tableName . '; will retry on the next upgrade check.');
            return null;
        }
        if (!array_key_exists('max_id', $rows[0])) {
            $this->logger->errorMessage('min_log_id backfill returned MAX(id) without max_id alias for ' . $tableName
                . '; will retry on the next upgrade check.');
            return null;
        }
        $maxId = $rows[0]['max_id'] === null
            ? 0 : ABJ404_Solution_ExactInteger::read($rows[0]['max_id'], 0);
        if ($maxId === null) {
            $this->logger->errorMessage('min_log_id backfill returned malformed MAX(id) for ' . $tableName
                . '; will retry on the next upgrade check.');
        }
        return $maxId;
    }

    /**
     * @param array<string, mixed> $result
     * @param array{cursor: int, ceiling: int} $state
     * @return list<int>|null The ids in ascending order, or null (already logged) when the result is malformed.
     */
    private function readMinLogIdBatchIds(array $result, array $state, string $tableName): ?array {
        $rows = $result['rows'] ?? null;
        if (!is_array($rows) || count($rows) > self::MIN_LOG_ID_BATCH_SIZE) {
            $this->invalidMinLogIdBatchIds($tableName);
            return null;
        }
        $ids = array();
        $previousId = $state['cursor'];
        foreach ($rows as $row) {
            $id = is_array($row) ? ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1) : null;
            if ($id === null || $id <= $previousId || $id > $state['ceiling']) {
                $this->invalidMinLogIdBatchIds($tableName);
                return null;
            }
            $ids[] = $id;
            $previousId = $id;
        }
        return $ids;
    }

    private function invalidMinLogIdBatchIds(string $tableName): void {
        $this->logger->errorMessage('min_log_id backfill returned malformed candidate ids for '
            . $tableName . '; will retry on the next upgrade check.');
    }

    private function scheduleMinLogIdContinuation(int $delaySeconds = 1): void {
        if (!class_exists('ABJ404_Solution_ServiceLocator')) {
            $this->logger->warn('Cannot schedule min_log_id backfill continuation: cron scheduler unavailable.');
            return;
        }
        $scheduled = ABJ404_Solution_ServiceLocator::cronScheduler()->scheduleSingleIfMissing(
            ABJ404_Solution_CronScheduler::HOOK_LOGSV2_MIN_LOG_ID_BACKFILL, $delaySeconds
        );
        if (!$scheduled) {
            $this->logger->warn('Could not schedule min_log_id backfill continuation; will retry on the next upgrade check.');
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseUpgradeAddedColumnBackfill::class);
}
