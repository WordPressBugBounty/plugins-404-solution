<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Owns deferred log queue flushing, including batch INSERT construction,
 * schema-column validation, and per-row fallback when a batch fails.
 */
class ABJ404_Solution_LogsQueueFlusher {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_LogsEntrySanitizer */
    private $entrySanitizer;

    /** @var ABJ404_Solution_LogsWriteRecoveryPolicy */
    private $recovery;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_LogsEntrySanitizer $entrySanitizer
     * @param ABJ404_Solution_LogsWriteRecoveryPolicy $recovery
     */
    public function __construct(
        ABJ404_Solution_DatabaseCore $dbCore,
        $logger,
        ABJ404_Solution_LogsEntrySanitizer $entrySanitizer,
        ABJ404_Solution_LogsWriteRecoveryPolicy $recovery
    ) {
        $this->dbCore = $dbCore;
        $this->logger = $logger;
        $this->entrySanitizer = $entrySanitizer;
        $this->recovery = $recovery;
    }

    /**
     * @param array<int, array<string, mixed>> $queue
     * @param-out array<int, array<string, mixed>> $queue
     * @param callable $flushCallback
     * @param array<string, mixed> $entry
     */
    public function queueLogEntry(array &$queue, bool &$shutdownHookRegistered, callable $flushCallback, array $entry): void {
        $queue[] = $entry;
        if (!$shutdownHookRegistered) {
            $shutdownHookRegistered = true;
            ABJ404_Solution_GuardedHooks::addAction('shutdown', $flushCallback, 9);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $queue
     */
    public function flushLogQueue(array &$queue, bool &$shutdownHookRegistered, bool &$isFlushingLogQueue): void {
        if ($isFlushingLogQueue) {
            return;
        }
        $isFlushingLogQueue = true;
        $batchDatabaseError = '';

        try {
            if (empty($queue)) {
                return;
            }

            global $wpdb;
            $tableName = $this->dbCore->doTableNameReplacements('{wp_abj404_logsv2}');

            $validatedColumns = $this->insertColumns($queue[0], $tableName);
            if (empty($validatedColumns)) {
                return;
            }

            $sanitizedEntries = [];
            foreach ($queue as $entry) {
                $sanitized = $this->entrySanitizer->sanitizeLogEntry($entry);
                if ($sanitized === null) {
                    continue;
                }
                $entryColumns = array_keys($sanitized);
                if (empty($sanitizedEntries)) {
                    // A key discarded by the sanitizer cannot name a column or disqualify another row.
                    $validatedColumns = array_values(array_intersect($validatedColumns, $entryColumns));
                    if (empty($validatedColumns)) {
                        return;
                    }
                }
                $missingCols = array_diff($validatedColumns, $entryColumns);
                if (empty($missingCols)) {
                    $sanitizedEntries[] = $sanitized;
                }
            }
            if (empty($sanitizedEntries)) {
                return;
            }
            $columnList = '`' . implode('`, `', $validatedColumns) . '`';

            // Every value is bound as its own cell (boundCell); the statement text is only the validated
            // table and column names plus those bound cells, so no unbound value can reach it.
            $prepared = $this->insertHead($tableName, $columnList) . $this->buildValueRows($sanitizedEntries, $validatedColumns);
            $this->dbCore->connectionManager()->resetForRetry();
            // DAO-bypass-approved: batch log insert must preserve same-handle last_error for recovery classification.
            $result = ABJ404_Solution_DatabaseDriverCall::query($wpdb, $prepared);
            $this->recovery->clearLogsv2FullNoticeAfterWrite([
                'result' => $result,
                'rows_affected' => isset($wpdb->rows_affected) ? $wpdb->rows_affected : null,
                'last_error' => isset($wpdb->last_error) ? $wpdb->last_error : null,
            ]);

            if ($result === false && !empty($wpdb->last_error)) {
                $batchDatabaseError = (string)$wpdb->last_error;
                $this->recoverFailedBatch($tableName, $columnList, $prepared, $sanitizedEntries, $validatedColumns, $batchDatabaseError);
            }
        } catch (\Throwable $e) {
            // This runs on the 'shutdown' action, which fires on every
            // request that queued a log entry. finally (below) already
            // resets the queue/flags; without this catch, an uncaught
            // throwable here would propagate out of do_action('shutdown')
            // and abort any other plugin's later shutdown cleanup too, not
            // just lose this batch of log rows.
            $failureMessage = 'flushLogQueue failed: ' . get_class($e) . ': ' . $e->getMessage();
            if ($batchDatabaseError !== '' && $this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($batchDatabaseError)) {
                $this->logger->warn($failureMessage . ' | database_error=' . $batchDatabaseError);
            } else {
                $this->logger->errorMessage(
                    $failureMessage,
                    $e instanceof \Exception ? $e : null
                );
            }
        } finally {
            $queue = [];
            $shutdownHookRegistered = false;
            $isFlushingLogQueue = false;
        }
    }

    /**
     * Choose only syntactically valid, available columns. Sanitization owns the
     * URL key, so queue producers need not know it; legacy schemas omit it.
     * @param array<string,mixed> $entry
     * @return array<int,string>
     */
    private function insertColumns(array $entry, string $tableName): array {
        $columns = array();
        foreach (array_keys($entry) as $column) {
            if (preg_match('/^[a-z_][a-z0-9_]*$/i', $column)) { $columns[] = $column; }
        }
        $schema = $this->dbCore->tableNameResolver()->getTableColumnNames($tableName);
        if ($schema !== array()) { $columns = array_intersect($columns, $schema); }
        if (in_array('url_sort_key', $schema, true) && !in_array('url_sort_key', $columns, true)) {
            $columns[] = 'url_sort_key';
        }
        return array_values($columns);
    }

    /**
     * The fixed front of every log INSERT. The table name is the plugin's own resolved table and the
     * column names passed insertColumns(): an identifier cannot be a bound placeholder, so neither
     * goes through prepare().
     */
    private function insertHead(string $tableName, string $columnList): string {
        return "INSERT IGNORE INTO `" . $tableName . "` (" . $columnList . ") VALUES ";
    }

    /**
     * The VALUES rows for a batch: one bound row per entry, joined by commas.
     *
     * @param array<int, array<string, mixed>> $entries
     * @param array<int, string> $validatedColumns
     */
    private function buildValueRows(array $entries, array $validatedColumns): string {
        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = $this->boundRow($entry, $validatedColumns);
        }
        return implode(', ', $rows);
    }

    /**
     * One parenthesised VALUES row with each cell bound on its own: NULL stays the SQL literal NULL
     * (a placeholder cannot produce it) and a value is bound as an integer or a string.
     *
     * @param array<string, mixed> $entry
     * @param array<int, string> $validatedColumns
     */
    private function boundRow(array $entry, array $validatedColumns): string {
        $cells = [];
        foreach ($validatedColumns as $col) {
            $cells[] = $this->boundCell($entry[$col]);
        }
        return '(' . implode(', ', $cells) . ')';
    }

    /**
     * @param mixed $value A sanitized log value: null, an integer or a string.
     * @throws ABJ404_Solution_StatementPreparationException When wpdb refuses to bind the value.
     */
    private function boundCell($value): string {
        global $wpdb;
        if ($value === null) {
            return 'NULL';
        }
        // DAO-bypass-approved: queue flusher binds each log cell through wpdb prepare (read-only string formatting) and executes the batch on the same connection to inspect wpdb last_error.
        $bound = is_int($value) ? $wpdb->prepare('%d', $value) : $wpdb->prepare('%s', $value);
        if (!is_string($bound) || $bound === '') {
            throw new ABJ404_Solution_StatementPreparationException('a log entry value');
        }
        return $bound;
    }

    /**
     * @param array<int, array<string, mixed>> $sanitizedEntries
     * @param array<int, string> $validatedColumns
     */
    private function recoverFailedBatch(
        string $tableName,
        string $columnList,
        string $prepared,
        array $sanitizedEntries,
        array $validatedColumns,
        string $batchError
    ): void {
        global $wpdb;

        if ($this->recovery->isTableFullError($batchError)) {
            $trimmed = $this->recovery->autoTrimLogsv2IfNeeded($tableName, $batchError);
            if ($trimmed) {
                if ($this->dbCore->connectionManager()->resetForRetry($batchError)) {
                    // DAO-bypass-approved: table-full recovery retries the already-prepared batch on the same wpdb connection.
                    $retryResult = ABJ404_Solution_DatabaseDriverCall::query($wpdb, $prepared);
                    $this->recovery->clearLogsv2FullNoticeAfterWrite([
                        'result' => $retryResult,
                        'rows_affected' => isset($wpdb->rows_affected) ? $wpdb->rows_affected : null,
                        'last_error' => isset($wpdb->last_error) ? $wpdb->last_error : null,
                    ]);
                    if ($retryResult !== false) {
                        return;
                    }
                    $batchError = (string)$wpdb->last_error;
                }
            }
            $this->recovery->setLogsv2FullNotice($batchError);
        }

        $commandsOutOfSync = $this->dbCore->errorClassifier()
            ->taxonomy()
            ->connectivity()
            ->isCommandsOutOfSyncError($batchError);
        if ($commandsOutOfSync && $this->dbCore->connectionManager()->resetForRetry($batchError)) {
            // DAO-bypass-approved: centralized connection recovery drained error 2014 before this retry.
            $retryResult = ABJ404_Solution_DatabaseDriverCall::query($wpdb, $prepared);
            $this->recovery->clearLogsv2FullNoticeAfterWrite([
                'result' => $retryResult,
                'rows_affected' => isset($wpdb->rows_affected) ? $wpdb->rows_affected : null,
                'last_error' => isset($wpdb->last_error) ? $wpdb->last_error : null,
            ]);
            if ($retryResult !== false) {
                $context = $this->recovery->getWpdbRecentQueryContextForLogs();
                $suffix = ($context !== '') ? " | savequeries_context={$context}" : '';
                $this->logger->warn("flushLogQueue batch INSERT recovered on the shared DB connection.{$suffix}");
                return;
            }
            $batchError = (string)$wpdb->last_error;
        }

        $this->recoverEntriesIndividually($tableName, $columnList, $sanitizedEntries, $validatedColumns, $batchError);
    }

    /**
     * @param array<int, array<string, mixed>> $sanitizedEntries
     * @param array<int, string> $validatedColumns
     */
    private function recoverEntriesIndividually(
        string $tableName,
        string $columnList,
        array $sanitizedEntries,
        array $validatedColumns,
        string $batchError
    ): void {
        global $wpdb;
        $successCount = 0;
        $failCount = 0;
        $failureDetails = [];
        $lastSuccessfulWriteEvidence = null;

        foreach ($sanitizedEntries as $index => $entry) {
            $singleSql = $this->insertHead($tableName, $columnList) . $this->boundRow($entry, $validatedColumns);
            $connectionReady = $this->dbCore->connectionManager()->resetForRetry($batchError);
            // DAO-bypass-approved: row-level retry must preserve same-handle last_error for per-row recovery.
            $singleResult = $connectionReady ? ABJ404_Solution_DatabaseDriverCall::query($wpdb, $singleSql) : false;

            if ($singleResult === false) {
                $lastError = !empty($wpdb->last_error)
                    ? (string)$wpdb->last_error
                    : 'Connection reset failed before the row-level retry could execute.';
                $failCount++;
                $payload = function_exists('wp_json_encode') ? wp_json_encode($entry) : json_encode($entry);
                if (is_string($payload) && strlen($payload) > 1024) {
                    $payload = substr($payload, 0, 1024) . '...';
                }
                $failureDetails[] = ['index' => $index, 'error' => $lastError, 'payload' => $payload];
            } else {
                $successCount++;
                $lastSuccessfulWriteEvidence = [
                    'result' => $singleResult,
                    'rows_affected' => isset($wpdb->rows_affected) ? $wpdb->rows_affected : null,
                    'last_error' => isset($wpdb->last_error) ? $wpdb->last_error : null,
                ];
            }
        }

        if ($failCount > 0) {
            $detailsParts = [];
            foreach (array_slice($failureDetails, 0, 3) as $detail) {
                $detailsParts[] = "entry {$detail['index']}: {$detail['error']} | payload={$detail['payload']}";
            }
            $detailsSuffix = count($failureDetails) > 3 ? ' | (additional failures omitted)' : '';
            $context = $this->recovery->getWpdbRecentQueryContextForLogs();
            $contextSuffix = ($context !== '') ? (" | savequeries_context=" . $context) : '';
            if ($this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($batchError)) {
                $this->logger->warn("flushLogQueue recovery incomplete: {$successCount} inserted, {$failCount} failed. | batch_error=" . $batchError . " | failures=" . implode(' || ', $detailsParts) . $detailsSuffix . $contextSuffix);
            } else {
                $this->logger->errorMessage("flushLogQueue recovery incomplete: {$successCount} inserted, {$failCount} failed. | batch_error=" . $batchError . " | failures=" . implode(' || ', $detailsParts) . $detailsSuffix . $contextSuffix);
            }
        } else {
            if (is_array($lastSuccessfulWriteEvidence)) {
                $this->recovery->clearLogsv2FullNoticeAfterWrite($lastSuccessfulWriteEvidence);
            }
            $this->logger->warn("flushLogQueue batch INSERT failed but recovered: all {$successCount} entries inserted individually. | batch_error=" . $batchError);
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsQueueFlusher::class);
}
