<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/LogsHitsCanonicalUrlJoinHelper.php';
require_once __DIR__ . '/LogsHitsLiveRollup.php';
require_once __DIR__ . '/LogsHitsLogRange.php';
require_once __DIR__ . '/LogsHitsRebuildBudget.php';
require_once __DIR__ . '/LogsHitsRebuildProgress.php';
require_once __DIR__ . '/LogsHitsRebuildQueryRunner.php';
require_once __DIR__ . '/LogsHitsRebuildTimeoutPolicy.php';
require_once __DIR__ . '/LogsHitsTableMetadata.php';
require_once __DIR__ . '/LogsHitsTableStamp.php';
require_once __DIR__ . '/../database/DatabaseCollationHelper.php';
require_once __DIR__ . '/../database/DatabaseQueryTimeoutException.php';

/**
 * Resumable SQL materialization of the logs-hits rollup.
 *
 * Each phase changes only generation-private staging tables until one atomic
 * RENAME publishes the complete snapshot. Phase-one range replacement and the
 * merge's target exclusion make a committed unit replay-safe if PHP dies before
 * its checkpoint is saved. The coordinator owns persistence and scheduling;
 * this execution layer never decides when to arm another request.
 *
 * @phpstan-import-type State from ABJ404_Solution_LogsHitsRebuildProgress
 */
class ABJ404_Solution_LogsHitsTableRebuilder {

    const HITS_TABLE_PREAGG_CHUNK_SIZE = 100000;
    const HITS_TABLE_DIRECT_PATH_THRESHOLD = 5000;
    const MERGE_CHUNK_SIZE = 1000;

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;
    /** @var ABJ404_Solution_Logging */
    private $logger;
    /** @var ABJ404_Solution_RebuildHealthState|null */
    private $rebuildHealth;
    /** @var ABJ404_Solution_LogsHitsCanonicalUrlJoinHelper */
    private $joinHelper;
    /** @var ABJ404_Solution_LogsHitsRebuildQueryRunner */
    private $queries;
    /** @var ABJ404_Solution_LogsHitsTableMetadata */
    private $metadata;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_RebuildHealthState|null $rebuildHealth
     * @param ABJ404_Solution_LogsHitsCanonicalUrlJoinHelper $joinHelper
     * @param callable():bool|null $leaseRenewer
     */
    public function __construct(ABJ404_Solution_DatabaseCore $dbCore, $logger, $rebuildHealth,
        ABJ404_Solution_LogsHitsCanonicalUrlJoinHelper $joinHelper, $leaseRenewer = null) {
        $this->dbCore = $dbCore;
        $this->logger = $logger;
        $this->rebuildHealth = $rebuildHealth instanceof ABJ404_Solution_RebuildHealthState ? $rebuildHealth : null;
        $this->joinHelper = $joinHelper;
        $this->metadata = new ABJ404_Solution_LogsHitsTableMetadata($dbCore, $logger);
        if ($leaseRenewer !== null && !is_callable($leaseRenewer)) {
            throw new InvalidArgumentException('LogsHitsTableRebuilder lease renewer must be callable or null.');
        }
        $this->queries = new ABJ404_Solution_LogsHitsRebuildQueryRunner($dbCore, $this->rebuildHealth, $leaseRenewer);
    }

    /**
     * Execute a bounded slice, checkpointing each complete replay-safe unit.
     *
     * The two-argument entry remains available for internal consumers; a caller
     * continuing a yielded result supplies its state in the options bag.
     *
     * @param int $minLogId Inclusive snapshot minimum.
     * @param int $maxLogId Inclusive snapshot maximum, used as the watermark.
     * @param array{state?:State,budget?:ABJ404_Solution_LogsHitsRebuildBudget,checkpoint?:callable(State):void} $options
     * @return array{refreshed:bool,pending:bool,state:State,elapsed_time:float,error:string}
     */
    public function rebuildAndSwap(int $minLogId, int $maxLogId, array $options = array()): array {
        $budget = $options['budget'] ?? new ABJ404_Solution_LogsHitsRebuildBudget(ABJ404_Solution_ServiceLocator::clock());
        $state = $options['state'] ?? (new ABJ404_Solution_LogsHitsRebuildProgress($this->logger))->start(array(
            'min_log_id' => $minLogId, 'max_log_id' => $maxLogId,
            'chunk_size' => $this->getHitsRebuildChunkSize($maxLogId - $minLogId),
        ));
        // A new request may follow a cold restart or a resource-cap change.
        // Revalidate throughput with one small unit before growing again.
        if ($state['phase'] === 'tail_fold') {
            // Older tail checkpoints carry a log-row size. Clamp before the timeout policy measures a retry.
            $state['chunk_size'] = min($state['chunk_size'], ABJ404_Solution_LogsHitsFoldPolicy::MAX_KEYS);
        } elseif (in_array($state['phase'], array('prepare', 'preaggregate'), true)) {
            $state['chunk_size'] = min($state['chunk_size'],
                ABJ404_Solution_LogsHitsRebuildBudget::INITIAL_LOG_CHUNK_SIZE);
        }
        // Collations are asked of the database once per slice, never carried over.
        $this->joinHelper->forgetCollationLookups();
        $error = '';
        $started = ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        $estimate = 0.0;
        try {
            while ($state['phase'] !== 'complete' && $budget->canStart($estimate)) {
                $this->queries->renewLeaseOrThrow();
                $phase = $state['phase'];
                $started = ABJ404_Solution_ServiceLocator::clock()->nowFloat();
                $state = $this->advancePhase($state, $budget);
                unset($state['timeout_streak']); // the unit finished: its timeout streak is over
                $this->queries->renewLeaseOrThrow();
                $budget->completeUnit();
                $elapsed = max(0.0, ABJ404_Solution_ServiceLocator::clock()->nowFloat() - $started);
                $state['elapsed_time'] += $elapsed;
                $estimate = $state['phase'] === $phase ? $elapsed : 0.0;
                $state['step_seconds'] = $estimate;
                $state['updated_at'] = ABJ404_Solution_ServiceLocator::clock()->now();
                if (isset($options['checkpoint'])) { ($options['checkpoint'])($state); }
            }
        } catch (ABJ404_Solution_LogsHitsRebuildYield $e) {
            // No cursor advanced for an incomplete unit; its SQL is replay-safe.
            // A yield is the healthy liveness signal of a budgeted drain, not a
            // failure: it is recorded as a durable INFO line (a WARN would read
            // as a fault on every healthy slice, and a debug line is lost while
            // debug_mode is off).
            $this->logger->infoMessage('Logs-hits rebuild yielded during ' . $state['phase']
                . ' (code ' . $e->getCode() . '): ' . $e->getMessage() . ' A later request resumes it.');
        } catch (ABJ404_Solution_DatabaseQueryTimeoutException | ABJ404_Solution_DatabaseQueryContentionException $e) {
            $fallbackSize = null;
            if ($state['phase'] === 'direct' && $e instanceof ABJ404_Solution_DatabaseQueryTimeoutException) {
                $span = max(1, $state['max_log_id'] - $state['min_log_id'] + 1);
                $fallbackSize = min(max(1, intdiv($span, 2)), $budget->nextLogChunkSize($span, ABJ404_Solution_ServiceLocator::clock()->nowFloat() - $started));
            }
            $policy = ABJ404_Solution_LogsHitsRebuildTimeoutPolicy::class;
            $retry = $policy::stateAfterTimeout($state, self::MERGE_CHUNK_SIZE, $fallbackSize);
            if ($retry === null) {
                $error = $this->abandonGeneration($e, $state, $budget);
            } else {
                $this->logger->infoMessage('Logs-hits rebuild unit stopped during ' . $state['phase'] . ': '
                    . $e->getMessage() . ' ' . $policy::describeRetry($state, $retry, self::MERGE_CHUNK_SIZE));
                $state = $retry;
            }
        } catch (Throwable $e) {
            $error = $this->abandonGeneration($e, $state, $budget);
        }
        $complete = $error === '' && $state['phase'] === 'complete';
        if ($complete && $this->rebuildHealth !== null) {
            $this->rebuildHealth->recordFullRebuildSuccess($state['chunk_size']);
            $this->rebuildHealth->recordSuccess();
        }
        return array('refreshed' => $complete, 'pending' => !$complete && $error === '',
            'state' => $state, 'elapsed_time' => (float)$state['elapsed_time'], 'error' => $error);
    }

    /**
     * Give up on a generation: record the failure and drop its unpublished scratch tables.
     * @param State $state The checkpoint state from before the failed unit.
     * @return string The error text reported to the coordinator.
     */
    private function abandonGeneration(Throwable $e, array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): string {
        $error = get_class($e) . ' (' . $e->getCode() . '): ' . $e->getMessage();
        if ($e->getCode() !== 409 && $this->rebuildHealth !== null) {
            $this->rebuildHealth->recordFailure($error, $this->rebuildHealth->classifyError($error));
        }
        $this->logger->warn('Logs-hits rebuild stopped: ' . $error);
        try {
            $this->discard($state, $budget);
        } catch (Throwable $cleanupError) {
            // The durable running checkpoint lets a later owner finish
            // cleanup if the budget or exclusive lease is already gone.
            $this->logger->warnCaught('Logs-hits staging cleanup deferred.', $cleanupError);
        }
        return $error;
    }

    /**
     * @param State $state
     * @return State
     */
    private function advancePhase(array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): array {
        switch ($state['phase']) {
            case 'prepare': return $this->prepareGeneration($state, $budget);
            case 'direct': return $this->fillDirectSnapshot($state, $budget);
            case 'preaggregate': return $this->preaggregateRange($state, $budget);
            case 'merge': return $this->mergeRedirectRange($state, $budget);
            case 'publish': return $this->publishGeneration($state, $budget);
            case 'denormalize': return $this->writeBackRedirectRange($state, $budget);
            case 'cleanup': return $this->cleanGeneration($state, $budget);
            case 'tail_fold': return $this->liveRollup($budget)->foldUnit($state, $budget);
            case 'tail_stamp': return $this->liveRollup($budget)->stampUnit($state);
            default: throw new InvalidArgumentException('Unknown logs-hits rebuild phase.');
        }
    }

    /**
     * Discard only an abandoned generation's unpublished resources.
     * @param State $state
     */
    public function discard(array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): void {
        // A tail pass works on the published table and has no scratch tables to drop.
        if ($state['phase'] === 'tail_fold' || $state['phase'] === 'tail_stamp') { return; }
        $tables = $this->generationTables($state);
        foreach (array('temp', 'preagg', 'backup') as $kind) {
            $scratchTable = $tables[$kind];
            $this->queries->query('DROP TABLE IF EXISTS ' . $scratchTable, $budget);
        }
    }

    /**
     * Recover a crash between atomic RENAME and checkpoint persistence.
     * @param State $state
     */
    public function isPublishedGeneration(array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): bool {
        return $this->statusMatchesGeneration($this->readLiveStatus($budget), $state);
    }

    /** @return array<string,mixed> */
    private function readLiveStatus(ABJ404_Solution_LogsHitsRebuildBudget $budget): array {
        $this->queries->renewLeaseOrThrow();
        $row = $this->metadata->statusRow(array('timeout' => ABJ404_Solution_RebuildBudgetStatementTimeout::of($budget)));
        $this->queries->renewLeaseOrThrow();
        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @param State $state
     */
    private function statusMatchesGeneration(array $row, array $state): bool {
        return isset($row['comment']) && is_string($row['comment'])
            && ABJ404_Solution_LogsHitsTableStamp::matchesGeneration($row['comment'], $state['generation']);
    }

    /**
     * @param State $state
     * @return State
     */
    private function prepareGeneration(array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): array {
        $tables = $this->generationTables($state);
        $tempTable = $tables['temp'];
        $collation = $this->joinHelper->resolveHitsJoinCollation(fn(): array => $this->queries->queryAdmissionOptions($budget));
        // A replayed prepare must find no table from the attempt it repeats: the ALTER below is not idempotent.
        $this->queries->query('DROP TABLE IF EXISTS ' . $tempTable, $budget);
        $this->createStagingTable('createLogsHitsTempTable.sql', '{wp_abj404_logs_hits}_temp', $tempTable, $collation, $budget);
        // Every row this pass writes is complete up to its snapshot: the guard a later tail pass folds from.
        $this->queries->query('ALTER TABLE ' . $tempTable . ' ADD COLUMN last_logid bigint(40) NOT NULL DEFAULT '
            . (int)$state['max_log_id'] . ', ADD KEY last_logid (last_logid)', $budget);
        $state['phase'] = 'direct';
        if (!$this->fitsDirectPath($state)) {
            $this->createStagingTable('createLogsHitsPreAggTempTable.sql', '{wp_abj404_logs_hits}_preagg', $tables['preagg'], $collation, $budget);
            $state['phase'] = 'preaggregate';
        }
        return $state;
    }

    /** @param State $state */
    private function fitsDirectPath(array $state): bool {
        return $state['max_log_id'] - $state['min_log_id'] <= self::HITS_TABLE_DIRECT_PATH_THRESHOLD;
    }

    /** Create only generation-private scratch names derived by this engine. */
    private function createStagingTable(string $file, string $token, string $table, string $collation,
        ABJ404_Solution_LogsHitsRebuildBudget $budget): void {
        $ddl = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . '/../sql/' . $file);
        $ddl = str_replace($token, $table, $ddl);
        // The staging column must carry the collation of the column it is joined to.
        $ddl = ABJ404_Solution_DatabaseCollationHelper::fillCharsetCollationPair($ddl, $collation);
        $this->queries->query($ddl, $budget);
    }

    /**
     * @param State $state
     * @return State
     */
    private function fillDirectSnapshot(array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): array {
        $tempTable = $this->generationTables($state)['temp'];
        // A crash before this phase's checkpoint must not duplicate its rows.
        // @cache-write-audit: opt-out - truncates only this generation's unpublished rollup.
        $this->queries->query('TRUNCATE TABLE ' . $tempTable, $budget);
        $this->hitsTableInsertDirect($tempTable, $state, $budget);
        $state['phase'] = 'publish';
        return $state;
    }

    /** @param State $state */
    private function hitsTableInsertDirect(string $tempDestTable, array $state,
        ABJ404_Solution_LogsHitsRebuildBudget $budget): void {
        $select = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . '/../sql/getRedirectsForViewTempTableWithinSnapshot.sql');
        $queryOptionsFactory = fn(): array => $this->queries->queryAdmissionOptions($budget);
        if ($this->joinHelper->isLogsv2CanonicalUrlBackfillComplete($queryOptionsFactory)) {
            $select = $this->joinHelper->dropLogsv2CanonicalCoalesceWrap($select);
        }
        $select = str_replace('{redirects_canonical_url_join_rhs}', $this->joinHelper->buildDirectJoinRhs($queryOptionsFactory), $select);
        $select = str_replace('{snapshot_min_log_id}', (string)$state['min_log_id'], $select);
        $select = str_replace('{snapshot_max_log_id}', (string)$state['max_log_id'], $select);
        $this->queries->query('/* abj404:src=LogsHitsTableRebuilder::hitsTableInsertDirect */ INSERT INTO ' . $tempDestTable
            . ' (requested_url, logsid, last_used, logshits, failed_hits) ' . $select, $budget);
    }

    /**
     * @param State $state
     * @return State
     */
    private function preaggregateRange(array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): array {
        $tables = $this->generationTables($state);
        if ($this->fitsDirectPath($state) && $state['next_log_id'] === $state['min_log_id']) {
            // The timed-out direct insert may have left partial rows on a nontransactional engine.
            // @cache-write-audit: opt-out - truncates only this generation's unpublished rollup.
            $tempTable = $tables['temp'];
            $this->queries->query('TRUNCATE TABLE ' . $tempTable, $budget);
            $collation = $this->joinHelper->resolveHitsJoinCollation(fn(): array => $this->queries->queryAdmissionOptions($budget));
            $this->createStagingTable('createLogsHitsPreAggTempTable.sql', '{wp_abj404_logs_hits}_preagg', $tables['preagg'], $collation, $budget);
        }
        $started = ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        $start = $state['next_log_id'];
        // Bound actual input rows, so empty ID gaps neither consume many callbacks nor train an oversized unit.
        $lastId = ABJ404_Solution_LogsHitsLogRange::lastIdOfNextRows(
            fn(string $sql, array $options): array => $this->queries->query($sql, $budget, $options),
            'LogsHitsTableRebuilder#phase1Boundary', $start, $state['max_log_id'], $state['chunk_size']);
        if ($lastId === 0) {
            $state['next_log_id'] = $state['max_log_id'] + 1;
            $state['phase'] = 'merge';
            return $state;
        }
        $end = $lastId + 1;
        // MIN(id) of every preaggregated row belongs to exactly this range.
        // @cache-write-audit: opt-out - replay removes only an unpublished generation's current range.
        $this->queries->query('DELETE FROM ' . $tables['preagg'] . ' WHERE logsid >= %d AND logsid < %d',
            $budget, array('query_params' => array($start, $end)));
        $canonical = $this->joinHelper->isLogsv2CanonicalUrlBackfillComplete(fn(): array => $this->queries->queryAdmissionOptions($budget))
            ? 'canonical_url' : "COALESCE(canonical_url, CONCAT('/', TRIM(BOTH '/' FROM requested_url)))";
        $this->queries->query('/* abj404:src=LogsHitsTableRebuilder::hitsTableInsertChunked#phase1Chunk */ INSERT INTO '
            . $tables['preagg'] . ' (requested_url, logsid, last_used, logshits, failed_hits) SELECT '
            . $canonical . ", MIN(id), MAX(timestamp), COUNT(*), SUM(CASE WHEN dest_url = '' OR dest_url IS NULL THEN 1 ELSE 0 END) FROM "
            . '{wp_abj404_logsv2} FORCE INDEX (PRIMARY) WHERE id >= %d AND id < %d GROUP BY ' . $canonical,
            $budget, array('query_params' => array($start, $end)));
        $state['next_log_id'] = $end;
        if ($end > $state['max_log_id']) {
            $state['phase'] = 'merge';
        } else {
            $state['chunk_size'] = $budget->nextLogChunkSize($state['chunk_size'],
                max(0.0, ABJ404_Solution_ServiceLocator::clock()->nowFloat() - $started));
        }
        return $state;
    }

    /**
     * @param State $state
     * @return State
     */
    private function mergeRedirectRange(array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): array {
        $tables = $this->generationTables($state);
        $started = ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        $limit = min(self::MERGE_CHUNK_SIZE, $state['merge_chunk_size'] ?? self::MERGE_CHUNK_SIZE);
        $result = $this->queries->query('SELECT id FROM {wp_abj404_redirects} FORCE INDEX (PRIMARY) WHERE id > %d ORDER BY id ASC LIMIT %d',
            $budget, array('query_params' => array($state['merge_after_id'], $limit)));
        $ids = $this->redirectIds($result, $state['merge_after_id']);
        if (empty($ids)) { $state['phase'] = 'publish'; return $state; }
        $queryOptionsFactory = fn(): array => $this->queries->queryAdmissionOptions($budget);
        // The phase-2 JOIN probes redirects.canonical_url, so its operand carries the
        // collation of the staged requested_url column and the index can serve the probe.
        $joinRhs = $this->joinHelper->buildPhase2JoinRhs(
            $this->joinHelper->resolveHitsJoinCollation($queryOptionsFactory), $queryOptionsFactory);
        // DISTINCT prevents duplicate redirects multiplying hits; LEFT JOIN to
        // the regular scratch target makes replays and cross-range duplicates
        // harmless without a target-table subquery (MySQL 5.6 compatibility).
        $sql = '/* abj404:src=LogsHitsTableRebuilder::hitsTableInsertChunked#phase2Aggregate */ INSERT INTO '
            . $tables['temp'] . ' (requested_url, logsid, last_used, logshits, failed_hits) '
            . 'SELECT a.requested_url, MIN(a.logsid), MAX(a.last_used), SUM(a.logshits), SUM(a.failed_hits) FROM '
            . '(SELECT DISTINCT ' . $joinRhs . ' AS requested_url FROM {wp_abj404_redirects} r WHERE r.id IN ('
            . implode(',', $ids) . ')) redirect_keys INNER JOIN ' . $tables['preagg']
            . ' a ON a.requested_url = redirect_keys.requested_url LEFT JOIN ' . $tables['temp']
            . ' existing ON existing.requested_url = a.requested_url WHERE existing.requested_url IS NULL GROUP BY a.requested_url';
        $this->queries->query($sql, $budget);
        $state['merge_after_id'] = max($ids);
        // The next unit is sized by how long this one took, never above a full unit.
        $state['merge_chunk_size'] = min(self::MERGE_CHUNK_SIZE,
            $budget->nextLogChunkSize($limit, max(0.0, ABJ404_Solution_ServiceLocator::clock()->nowFloat() - $started)));
        if (count($ids) < $limit) { $state['phase'] = 'publish'; }
        return $state;
    }

    /**
     * @param array{rows:array<mixed>} $result
     * @return list<int>
     */
    private function redirectIds(array $result, int $afterId): array {
        $ids = array();
        foreach ($result['rows'] as $row) {
            $id = is_array($row) ? ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1) : null;
            if ($id === null || $id <= $afterId) {
                $failure = new UnexpectedValueException('Invalid redirect ID after logs-hits merge cursor ' . $afterId . '.');
                throw $failure;
            }
            $ids[] = $id;
            $afterId = $id;
        }
        return $ids;
    }

    /**
     * @param State $state
     * @return State
     */
    private function publishGeneration(array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): array {
        $tables = $this->generationTables($state);
        $status = $this->readLiveStatus($budget);
        if (!$this->statusMatchesGeneration($status, $state)) {
            $this->queries->query('ALTER TABLE ' . $tables['temp'] . ' COMMENT %s', $budget,
                array('query_params' => array(ABJ404_Solution_LogsHitsTableStamp::encode(
                    $state['elapsed_time'], $state['max_log_id'], ABJ404_Solution_ServiceLocator::clock()->now(), $state['generation']))));
            // DDL auto-commits: a transaction around DROP + RENAME does not
            // protect the live table. One RENAME keeps it continuously whole.
            $rename = empty($status) ? '' : $tables['live'] . ' TO ' . $tables['backup'] . ', ';
            $this->queries->query('RENAME TABLE ' . $rename . $tables['temp'] . ' TO ' . $tables['live'], $budget);
        }
        $state['phase'] = 'denormalize';
        return $state;
    }

    /**
     * @param State $state
     * @return State
     */
    private function writeBackRedirectRange(array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): array {
        $started = ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        $limit = min(self::MERGE_CHUNK_SIZE, $state['merge_chunk_size'] ?? self::MERGE_CHUNK_SIZE);
        $result = ABJ404_Solution_RedirectsHitsWriteBack::writeHitsChunk($this->dbCore, $this->logger, array(
            'after_id' => $state['denorm_after_id'], 'limit' => $limit,
            'before_query' => fn(): array => $this->queries->queryAdmissionOptions($budget),
        ));
        ABJ404_Solution_DatabaseQueryContentionException::throwIfContended($result['error'], $this->dbCore->errorClassifier()->taxonomy()->connectivity());
        if ($result['error'] !== '') {
            $failure = new RuntimeException($result['error']);
            throw $failure;
        }
        $state['denorm_after_id'] = $result['cursor'];
        $state['merge_chunk_size'] = min(self::MERGE_CHUNK_SIZE,
            $budget->nextLogChunkSize($limit, ABJ404_Solution_ServiceLocator::clock()->nowFloat() - $started));
        if ($result['complete']) { $state['phase'] = 'cleanup'; }
        return $state;
    }

    /**
     * @param State $state
     * @return State
     */
    private function cleanGeneration(array $state, ABJ404_Solution_LogsHitsRebuildBudget $budget): array {
        $tables = $this->generationTables($state);
        $kinds = array('preagg', 'backup');
        if ($state['cleanup_index'] < count($kinds)) {
            $scratchTable = $tables[$kinds[$state['cleanup_index']]];
            $this->queries->query('DROP TABLE IF EXISTS ' . $scratchTable, $budget);
            $state['cleanup_index']++;
        }
        if ($state['cleanup_index'] === count($kinds)) { $state['phase'] = 'complete'; }
        return $state;
    }

    /** The in-place tail pass, its statements bound to this slice's budget and lease. */
    private function liveRollup(ABJ404_Solution_LogsHitsRebuildBudget $budget): ABJ404_Solution_LogsHitsLiveRollup {
        return new ABJ404_Solution_LogsHitsLiveRollup($this->dbCore, $this->joinHelper, $this->metadata,
            fn(string $sql, array $options): array => $this->queries->query($sql, $budget, $options),
            fn(): array => $this->queries->queryAdmissionOptions($budget));
    }

    /**
     * @param State $state
     * @return array{live:string,temp:string,preagg:string,backup:string}
     */
    private function generationTables(array $state): array {
        if (!is_string($state['generation'] ?? null) || !preg_match('/^[0-9a-f]{16}$/D', $state['generation'])) {
            throw new InvalidArgumentException('Unsafe logs-hits staging generation; refusing table mutation.');
        }
        $live = $this->dbCore->doTableNameReplacements('{wp_abj404_logs_hits}');
        $stem = substr($live, 0, 36) . '_w' . $state['generation'];
        return array('live' => $live, 'temp' => $stem . '_temp', 'preagg' => $stem . '_preagg', 'backup' => $stem . '_old');
    }

    /** @param int $idRange @return int */
    public function getHitsRebuildChunkSize(int $idRange): int {
        $planned = $this->rebuildHealth === null ? self::HITS_TABLE_PREAGG_CHUNK_SIZE
            : $this->rebuildHealth->getHitsChunkSize($idRange);
        return min(ABJ404_Solution_LogsHitsRebuildBudget::INITIAL_LOG_CHUNK_SIZE, $planned);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsHitsTableRebuilder::class);
}
