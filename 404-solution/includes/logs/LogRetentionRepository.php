<?php

if (!defined('ABSPATH')) {
    exit;
}

// allow-no-test-found: real oldest-first retention, changed-cap and committed-retry coverage in tests/MaintenanceContinuationIntegrationTest.php.
/**
 * Bounded data access for log age and count retention.
 */
class ABJ_404_Solution_LogRetentionRepository {

    /** @var ABJ_404_Solution_CleanupQuerySession */
    private $querySession;

    /** @var ABJ_404_Solution_RedirectsRetentionPolicy */
    private $retentionPolicy;

    public function __construct(
        ABJ_404_Solution_CleanupQuerySession $querySession,
        ABJ_404_Solution_RedirectsRetentionPolicy $retentionPolicy
    ) {
        $this->querySession = $querySession;
        $this->retentionPolicy = $retentionPolicy;
    }

    /** @param array<string,mixed> $limits */
    public function deleteOldLogsByAge(int $daysToKeep, int $now, array $limits = array()): int {
        $limits = $this->querySession->begin($limits);
        $cutoffTimestamp = $this->retentionPolicy->cutoffForDays($daysToKeep, $now);
        if ($cutoffTimestamp === null) {
            return 0;
        }

        $removed = 0;
        for ($batch = 0; $batch < $limits['max_batches']; $batch++) {
            $slice = $this->deleteOldestRows('deleteOldLogsByAge', $cutoffTimestamp, $limits['batch_size']);
            if ($this->querySession->failure() !== '') {
                break;
            }
            $removed += $slice['removed'];
            if ($slice['picked'] < $limits['batch_size']) {
                break;
            }
        }
        return $removed;
    }

    /**
     * Remove one bounded slice of oldest log rows until the live count reaches
     * the caller's persisted target. Repeating the call derives remaining work
     * from the database after interruption instead of replaying a stale count.
     *
     * @param int $targetKeep Minimum number of log rows to retain.
     * @param array<string, mixed> $limits
     * @return array{removed:int,complete:bool}
     */
    public function trimOldestLogsToCount(int $targetKeep, array $limits = array()): array {
        if ($targetKeep < 0) {
            throw new InvalidArgumentException('Invalid targetKeep=' . \esc_html((string)$targetKeep) . '; expected an integer greater than or equal to 0.');
        }
        $limits = $this->querySession->begin($limits);

        // allow-unbounded-select: COUNT(*) aggregate; returns a single row
        $countResult = $this->querySession->query(
            'SELECT COUNT(*) AS row_count FROM {wp_abj404_logsv2}',
            array(),
            'trimOldestLogsToCount COUNT'
        );
        if ($this->querySession->failure() !== '') {
            return array('removed' => 0, 'complete' => false);
        }
        $countRows = is_array($countResult['rows'] ?? null) ? $countResult['rows'] : array();
        $countRow = $countRows[0] ?? null;
        $liveCount = ABJ_404_Solution_ExactInteger::read(is_array($countRow) ? ($countRow['row_count'] ?? null) : null, 0);
        if ($liveCount === null) {
            $this->querySession->noteFailure('trimOldestLogsToCount COUNT: result omitted a valid row_count');
            return array('removed' => 0, 'complete' => false);
        }
        $excess = max(0, $liveCount - $targetKeep);
        if ($excess === 0) {
            return array('removed' => 0, 'complete' => true);
        }

        $slice = $this->deleteOldestRows('trimOldestLogsToCount', null, min($limits['batch_size'], $excess));
        if ($this->querySession->failure() !== '') {
            return array('removed' => 0, 'complete' => false);
        }
        $removed = $slice['removed'];
        return array('removed' => $removed, 'complete' => $removed >= $excess);
    }

    /**
     * Delete up to $limit of the oldest log rows, optionally only those at or before a cutoff.
     *
     * "Oldest" (timestamp, then id) only NAMES the rows: a plain read picks their ids
     * without taking a lock, and the DELETE is then keyed by id in ascending order.
     * Deleting by `ORDER BY timestamp ... LIMIT` instead follows the timestamp index
     * whenever the old rows are a minority, which on a table whose ids are not in
     * timestamp order (a restore, an import) locks the rows in DESCENDING id. The
     * logs-hits rebuild reads the same table by ascending id range, so the two take
     * overlapping rows in opposite directions and the engine kills one of them with
     * a deadlock. Both now lock by ascending id, so one waits for the other and
     * neither is killed.
     *
     * The source tag gives each statement a stable identity: the admin notice for a
     * failed statement clears when the same operation succeeds again, whatever
     * cutoff or ids it names this time.
     *
     * @param string $label Calling operation; names the statements in failures and in the source tag.
     * @param int|null $cutoffTimestamp Delete only rows at or before this time; null for any age.
     * @param int $limit Most rows to delete.
     * @return array{picked:int,removed:int} Both zero when a statement failed (the session holds the failure).
     * @phpstan-impure Runs queries and records a failure on the shared cleanup session, which callers read afterwards.
     */
    private function deleteOldestRows(string $label, ?int $cutoffTimestamp, int $limit): array {
        $nothing = array('picked' => 0, 'removed' => 0);
        // allow-unbounded-select: bounded by the LIMIT in the last literal below, always appended from the integer $limit (at most batch_size rows)
        $pick = $this->querySession->query(
            '/* abj404:src=LogRetentionRepository::' . $label . '#pick */ SELECT id FROM {wp_abj404_logsv2} '
                . ($cutoffTimestamp === null ? '' : 'WHERE timestamp <= %d ')
                . 'ORDER BY timestamp ASC, id ASC LIMIT ' . $limit,
            $cutoffTimestamp === null ? array() : array('query_params' => array($cutoffTimestamp)),
            $label . ' SELECT'
        );
        if ($this->querySession->failure() !== '') {
            return $nothing;
        }
        $ids = array();
        foreach (is_array($pick['rows'] ?? null) ? $pick['rows'] : array() as $row) {
            $id = ABJ_404_Solution_ExactInteger::read(is_array($row) ? ($row['id'] ?? null) : null, 1);
            if ($id === null) {
                $this->querySession->noteFailure($label . ' SELECT: result omitted a valid id');
                return $nothing;
            }
            $ids[] = $id;
        }
        if ($ids === array()) {
            return $nothing;
        }

        $result = $this->querySession->query(
            '/* abj404:src=LogRetentionRepository::' . $label . '#delete */ DELETE FROM {wp_abj404_logsv2} WHERE id IN ('
                . implode(',', $ids) . ') ORDER BY id ASC',
            array('log_errors' => true),
            $label . ' DELETE'
        );
        if ($this->querySession->failure() !== '') {
            return $nothing;
        }
        $removed = ABJ_404_Solution_ExactInteger::read($result['rows_affected'] ?? null, 0);
        if ($removed === null) {
            $this->querySession->noteFailure($label . ' DELETE: result omitted a valid rows_affected count');
            return $nothing;
        }
        return array('picked' => count($ids), 'removed' => $removed);
    }
}
