<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: real oldest-first retention, changed-cap and committed-retry coverage in tests/MaintenanceContinuationIntegrationTest.php.
/**
 * Bounded data access for log age and count retention.
 */
class ABJ404_Solution_LogRetentionRepository {

    /** Highest log id whose stored visitor value has been read by {@see self::convertOldVisitorStandIns()}. */
    public const VISITOR_STAND_IN_CURSOR_OPTION = 'abj404_logsv2_visitor_stand_in_cursor';

    /** @var ABJ404_Solution_CleanupQuerySession */
    private $querySession;

    /** @var ABJ404_Solution_RedirectsRetentionPolicy */
    private $retentionPolicy;

    public function __construct(
        ABJ404_Solution_CleanupQuerySession $querySession,
        ABJ404_Solution_RedirectsRetentionPolicy $retentionPolicy
    ) {
        $this->querySession = $querySession;
        $this->retentionPolicy = $retentionPolicy;
    }

    /**
     * Convert one bounded slice of log rows whose stored visitor value is the stand-in an earlier release wrote (the
     * first three IPv4 octets in clear plus an unkeyed hash of the last, which anyone can reverse) to the keyed
     * stand-in a new visit from the same address gets ({@see ABJ404_Solution_VisitorIpPseudonym}).
     *
     * The table is walked by id from a saved cursor, so every row is read once and rows written after a pass (by a
     * request still running the earlier release during an update) are read by the next one. Only rows that still hold
     * the value read are changed: a row erased or anonymized in between keeps its new value. A batch that
     * needs the site key is retried if the key is unavailable.
     *
     * @param array<string,mixed> $limits Cleanup bounds; batch_size is the most rows read.
     * @return array{read:int,converted:int,complete:bool} complete is false while rows past the cursor remain or a
     *   statement failed (the session holds the failure).
     * @phpstan-impure Runs queries, moves the saved cursor and records a failure on the shared cleanup session.
     */
    public function convertOldVisitorStandIns(array $limits = array()): array {
        $limits = $this->querySession->begin($limits);
        $unfinished = array('read' => 0, 'converted' => 0, 'complete' => false);
        $cursor = $this->visitorStandInCursor();
        // allow-unbounded-select: bounded by the LIMIT in the last literal below, always appended from the integer batch size
        $pick = $this->querySession->query(
            '/* abj404:src=LogRetentionRepository::convertOldVisitorStandIns#pick */ SELECT id, user_ip FROM {wp_abj404_logsv2} '
                . 'WHERE id > %d ORDER BY id ASC LIMIT ' . $limits['batch_size'],
            array('query_params' => array($cursor)),
            'convertOldVisitorStandIns SELECT'
        );
        if ($this->querySession->failure() !== '') {
            return $unfinished;
        }
        $rows = is_array($pick['rows'] ?? null) ? $pick['rows'] : array();
        $lastId = $cursor;
        $ids = array();
        $replacements = array();
        foreach ($rows as $row) {
            $id = ABJ404_Solution_ExactInteger::read(is_array($row) ? ($row['id'] ?? null) : null, 1);
            if ($id === null) {
                $this->querySession->noteFailure('convertOldVisitorStandIns SELECT: result omitted a valid id');
                return $unfinished;
            }
            $lastId = max($lastId, $id);
            $stored = is_array($row) && is_string($row['user_ip'] ?? null) ? $row['user_ip'] : '';
            $converted = ABJ404_Solution_VisitorIpPseudonym::fromOldStoredValue($stored);
            if ($converted === '') {
                $this->querySession->noteFailure('convertOldVisitorStandIns: the site visitor IP key is unavailable');
                return $unfinished;
            }
            if ($converted !== null) {
                $ids[] = $id;
                $replacements[$stored] = $converted;
            }
        }

        $convertedRows = 0;
        if ($replacements !== array()) {
            $cases = '';
            $params = array();
            $matchesOldValue = ABJ404_Solution_StoredValueMatch::equals('user_ip', '%s');
            foreach ($replacements as $old => $new) {
                $cases .= ' WHEN ' . $matchesOldValue . ' THEN %s';
                $params[] = (string)$old;
                $params[] = $new;
            }
            foreach (array_keys($replacements) as $old) {
                $params[] = (string)$old;
            }
            $matchesBatch = ABJ404_Solution_StoredValueMatch::isOneOf('user_ip', array_fill(0, count($replacements), '%s'));
            $result = $this->querySession->query(
                '/* abj404:src=LogRetentionRepository::convertOldVisitorStandIns#update */ UPDATE {wp_abj404_logsv2} '
                    . 'SET user_ip = CASE' . $cases . ' ELSE user_ip END WHERE id IN (' . implode(',', $ids) . ') '
                    . 'AND ' . $matchesBatch,
                array('query_params' => $params, 'log_errors' => false, 'log_too_slow' => false),
                'convertOldVisitorStandIns UPDATE'
            );
            if ($this->querySession->failure() !== '') {
                return $unfinished;
            }
            $convertedRows = $this->querySession->affectedRows($result);
        }
        if ($lastId > $cursor && function_exists('update_option')) {
            update_option(self::VISITOR_STAND_IN_CURSOR_OPTION, (string)$lastId, false);
        }
        return array('read' => count($rows), 'converted' => $convertedRows, 'complete' => count($rows) < $limits['batch_size']);
    }

    /** The highest log id whose stored visitor value has been read for conversion; 0 before the first pass. */
    private function visitorStandInCursor(): int {
        if (!function_exists('get_option')) {
            return 0;
        }
        return ABJ404_Solution_ExactInteger::readOr(
            ABJ404_Solution_OptionShapeRead::scalar(self::VISITOR_STAND_IN_CURSOR_OPTION, 0), 0, 0);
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
        $liveCount = ABJ404_Solution_ExactInteger::read(is_array($countRow) ? ($countRow['row_count'] ?? null) : null, 0);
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
     * Before the DELETE, every URL whose flagged first row is among those ids has the flag carried to a row
     * that stays ({@see ABJ404_Solution_LogFirstRowFlag::carrySql()}), so the Logs tab URL dropdown never loses a URL that
     * still has rows. The carry runs first: an interruption between the two statements leaves an extra flag,
     * which the dropdown shows as nothing worse than a repeated line, where the other order would leave a
     * URL with rows and no flag. A failed carry deletes nothing, so the slice is retried whole.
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
            $id = ABJ404_Solution_ExactInteger::read(is_array($row) ? ($row['id'] ?? null) : null, 1);
            if ($id === null) {
                $this->querySession->noteFailure($label . ' SELECT: result omitted a valid id');
                return $nothing;
            }
            $ids[] = $id;
        }
        if ($ids === array()) {
            return $nothing;
        }

        $this->querySession->query(
            '/* abj404:src=LogRetentionRepository::' . $label . '#carry */ ' . ABJ404_Solution_LogFirstRowFlag::carrySql('{wp_abj404_logsv2}', $ids),
            array('log_errors' => true),
            $label . ' CARRY'
        );
        if ($this->querySession->failure() !== '') {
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
        $removed = ABJ404_Solution_ExactInteger::read($result['rows_affected'] ?? null, 0);
        if ($removed === null) {
            $this->querySession->noteFailure($label . ' DELETE: result omitted a valid rows_affected count');
            return $nothing;
        }
        return array('picked' => count($ids), 'removed' => $removed);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogRetentionRepository::class);
}
