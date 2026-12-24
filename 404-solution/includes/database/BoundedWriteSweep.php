<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * One paced sweep of bounded write statements over a large table.
 *
 * A single DELETE or UPDATE over every row of a large table holds its locks and its undo log until it finishes and is
 * killed half way by a host's statement time limit, after which the next run starts over (KD-505, KD-507; the audit
 * LargeTableWriteBoundednessAuditTest keeps new ones out). The cure is the same everywhere, so it lives here once:
 * cut the write into statements that each carry a LIMIT, measure each statement, halve the next one's batch when it was
 * slow (measure, then shrink; no timeout ever cuts a statement short), and stop once the sweep has spent its database
 * seconds or its statement count. Stopping on the budget is success, not failure: the sweep keeps no state of its own,
 * because the table is its state (a row either still matches the statement's WHERE or it does not), so the next run
 * picks up exactly where this one stopped.
 *
 * A sweep object is one run's pacing: create one per run, send every statement of the run through it, and let it say
 * when the run is spent. The caller keeps the SQL and what the SQL means; this class keeps only the pace.
 *
 * Reference callers: RedirectConditionsRepository::deleteOrphanedConditions() and
 * LogsLookupRepository::correctDuplicateLookupValues().
 *
 * @phpstan-import-type QueryOptions from ABJ404_Solution_DatabaseQueryInterface
 */
final class ABJ404_Solution_BoundedWriteSweep {

    /** Rows the first statement of a sweep may change. */
    const BATCH_SIZE = 1000;

    /** A statement slower than this many seconds halves the next one's batch (the maintenance drain's threshold). */
    const SLOW_STATEMENT_SECONDS = 5.0;

    /** Database seconds one sweep may spend before it leaves the rest to the next run (the existing 20 s safety net). */
    const BUDGET_SECONDS = 20.0;

    /** Statements one sweep may send, so a database that never converges cannot keep it running. */
    const MAX_STATEMENTS = 1000;

    /** @var ABJ404_Solution_DatabaseQueryInterface */
    private $dbCore;

    /**
     * @var array<string, mixed> Options every statement of the sweep is sent with (query_params is added per statement).
     * @phpstan-var QueryOptions
     */
    private $queryOptions;

    /** @var int The batch the next statement may change. */
    private $batch = self::BATCH_SIZE;

    /** @var float Database seconds the sweep's statements have used. */
    private $seconds = 0.0;

    /** @var int Statements sent so far. */
    private $statements = 0;

    /**
     * @param ABJ404_Solution_DatabaseQueryInterface $dbCore Sends the statements.
     * @param array<string, mixed> $queryOptions Options for every statement, such as log_errors and skip_repair.
     * @phpstan-param QueryOptions $queryOptions
     */
    public function __construct($dbCore, array $queryOptions = array()) {
        $this->dbCore = $dbCore;
        $this->queryOptions = $queryOptions;
    }

    /**
     * The most rows the next statement may change: bind it to the statement's `LIMIT %d` placeholder.
     *
     * @return int
     */
    public function batchSize(): int {
        return $this->batch;
    }

    /**
     * Whether the sweep's statements have used up its time budget or its statement cap.
     *
     * @return bool
     */
    public function isSpent(): bool {
        return $this->seconds >= self::BUDGET_SECONDS || $this->statements >= self::MAX_STATEMENTS;
    }

    /**
     * Send one statement of the sweep and account for what it cost: the statement count, the seconds spent, and the
     * batch, which a slow statement halves for the next one.
     *
     * @param string $sql The statement, with `{wp_*}` table tokens and `%d`/`%s` placeholders.
     * @param array<int, int|string> $params Values bound to the placeholders, in order.
     * @return array<string, mixed> The result envelope, for the caller to confirm as a read or as a write.
     */
    public function send(string $sql, array $params): array {
        $options = $this->queryOptions;
        $options['query_params'] = $params;
        $result = $this->dbCore->queryAndGetResults($sql, $options);
        $this->statements++;
        $elapsed = $result['elapsed_time'] ?? null;
        $seconds = is_int($elapsed) || is_float($elapsed) ? (float)$elapsed : 0.0;
        $this->seconds += $seconds;
        if ($seconds > self::SLOW_STATEMENT_SECONDS) {
            $this->batch = max(1, intdiv($this->batch, 2));
        }
        return $result;
    }

    /**
     * Send one write statement and read back what it did.
     *
     * @param string $sql The statement.
     * @param array<int, int|string> $params Values bound to the placeholders, in order.
     * @param string $what The operation as a noun phrase, for the error text ("orphaned redirect conditions cleanup").
     * @return array{error: string, affected: int} error is '' only when the engine confirmed the statement and
     *     reported how many rows it changed.
     */
    public function write(string $sql, array $params, string $what): array {
        $result = $this->send($sql, $params);
        $error = ABJ404_Solution_DatabaseMutationResultValidator::errorOf(
            $result,
            'The ' . $what . ' did not confirm success.'
        );
        $affected = ABJ404_Solution_ExactInteger::read($result['rows_affected'] ?? null, 0);
        if ($error === '' && $affected === null) {
            $error = 'The ' . $what . ' did not report how many rows it changed.';
        }
        return array('error' => $error, 'affected' => $affected ?? 0);
    }

    /**
     * Send a statement that reads the keys of the next batch (`SELECT id ... ORDER BY id LIMIT %d`), so a write that
     * cannot take a LIMIT of its own (a multi-table UPDATE, or one whose rewritten rows can match again) can name the
     * batch by its keys.
     *
     * @param string $sql The statement, selecting an `id` column.
     * @param array<int, int|string> $params Values bound to the placeholders, in order.
     * @param string $what The operation as a noun phrase, for the error text.
     * @return array{error: string, ids: list<int>} ids holds the positive keys read, in the order read; it is empty
     *     whenever error is not.
     */
    public function readIds(string $sql, array $params, string $what): array {
        $result = $this->send($sql, $params);
        $error = ABJ404_Solution_DatabaseMutationResultValidator::errorOf(
            $result,
            'The ' . $what . ' read did not confirm success.'
        );
        if ($error !== '') {
            return array('error' => $error, 'ids' => array());
        }
        $ids = array();
        $rows = isset($result['rows']) && is_array($result['rows']) ? $result['rows'] : array();
        foreach ($rows as $row) {
            $id = is_array($row) && isset($row['id']) && is_scalar($row['id']) ? (int)$row['id'] : 0;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return array('error' => $error, 'ids' => $ids);
    }

    /**
     * Repeat a write statement until it changes fewer rows than its limit (which proves nothing is left for it to
     * change), the sweep is spent, or a statement fails.
     *
     * @param string $sql The statement. Its LAST placeholder is the batch limit (`... LIMIT %d`).
     * @param array<int, int|string> $params Values bound to the placeholders before the limit, in order.
     * @param string $what The operation as a noun phrase, for the error text.
     * @return array{error: string, complete: bool, affected: int} complete is true only when a statement changed
     *     fewer rows than its limit; an empty error with complete false means the sweep spent its budget and the next
     *     run resumes. affected is the total the repeated statements changed.
     */
    public function drain(string $sql, array $params, string $what): array {
        $total = 0;
        while (!$this->isSpent()) {
            $limit = $this->batch;
            $written = $this->write($sql, array_merge($params, array($limit)), $what);
            $total += $written['affected'];
            if ($written['error'] !== '') {
                return array('error' => $written['error'], 'complete' => false, 'affected' => $total);
            }
            if ($written['affected'] < $limit) {
                return array('error' => '', 'complete' => true, 'affected' => $total);
            }
        }
        return array('error' => '', 'complete' => false, 'affected' => $total);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_BoundedWriteSweep::class);
}
