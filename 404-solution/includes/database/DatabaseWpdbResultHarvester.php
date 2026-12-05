<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Copies wpdb execution state into the plugin's standard query result array.
 *
 * The query pipeline and recovery paths all need the same fields after each
 * initial query or retry. Centralizing the adapter keeps the result contract
 * consistent across SELECT, mutation, timeout fallback, table recovery,
 * and table-repair retry paths.
 *
 * wpdb records a mutation's affected rows and insert id only when the SQL
 * starts with its DML keyword (wpdb::query(), `^\s*(insert|delete|update|replace)\s`).
 * MariaDB's SET STATEMENT timeout wrapper and a leading SQL comment hide that
 * keyword, so for those statements wpdb returns 0 and keeps the previous
 * insert id even though the server changed rows. For exactly that case the
 * harvester asks the server for the statement's receipt, ROW_COUNT() and
 * LAST_INSERT_ID(), on the same connection (see readMutationReceipt()); the
 * receipt's rules live in ABJ_404_Solution_DatabaseMutationReceipt.
 *
 * A hidden write whose receipt cannot be established (the read failed, or ran
 * on another connection) has an unknown effect, and everything wpdb still
 * holds for it belongs to an earlier statement. The result then reports no row
 * count (query_rows_affected null, rows_affected 0) and no id (insert_id 0,
 * the value every caller already reads as "no id"), never the id a previous
 * INSERT left in wpdb: a caller that checks only last_error would attach its
 * data to another row.
 */
class ABJ_404_Solution_DatabaseWpdbResultHarvester {

    /** The statements whose affected rows wpdb::query() itself records. */
    private const WPDB_WRITE = '/^\s*(?:insert|delete|update|replace)\s/i';

    /** The statements whose insert id wpdb itself records. */
    private const WPDB_INSERT = '/^\s*(?:insert|replace)\s/i';

    /**
     * @param array<string, mixed> $result
     * @param mixed $driverResult Raw return value from wpdb::get_results() or
     *   wpdb::query(). Null is treated as a failed driver return.
     * @param bool $producesRows True for a read return, false for a mutation
     *   return. Legacy callers omit the raw return and retain read routing.
     * @return void
     */
    public function harvestWpdbResult(array &$result, $driverResult = null, bool $producesRows = true): void {
        global $wpdb;
        $result['last_error'] = (string)($wpdb->last_error ?? '');
        $result['last_result'] = $wpdb->last_result ?? array();
        $result['rows_affected'] = $wpdb->rows_affected ?? 0;
        $result['insert_id'] = $wpdb->insert_id ?? 0;
        $driverSucceeded = $this->driverResultSucceeded($driverResult, $producesRows);
        $result['query_succeeded'] = $driverSucceeded && $result['last_error'] === '';
        $result['query_rows_affected'] = null;
        if ($producesRows) {
            return;
        }
        if (!$driverSucceeded) {
            // wpdb::query() returns false on a database error before it resets rows_affected, so the property still
            // holds the previous statement's count. A mutation the driver refused changed no rows: report 0, never
            // the stale count, or a caller adding up what its statements changed (the paced write sweeps) counts
            // rows a refused statement never touched.
            $result['rows_affected'] = 0;
            return;
        }
        $result['query_rows_affected'] = is_int($driverResult) ? $driverResult : null;
        if ($result['last_error'] === '') {
            $this->correctUnrecordedWrite($result, $wpdb);
        }
    }

    /**
     * Replace what wpdb recorded with what the statement did, for the
     * statements wpdb::query() does not harvest.
     *
     * A write whose keyword sits behind a leading comment or the SET STATEMENT
     * timeout wrapper returns 0 and leaves the previous statement's insert id
     * in wpdb, so its receipt is read from the server; when the receipt cannot
     * be established the id is 0, never the one wpdb kept. Any other statement
     * but INSERT and REPLACE generated no insert id, while wpdb keeps the
     * previous one. A hidden write the driver itself counted (a positive count
     * or true, not wpdb's 0 for a statement it did not recognise) was parsed by
     * that driver, so its own figures stand.
     *
     * @param array<string, mixed> $result A succeeded mutation's result.
     * @param object $wpdb
     */
    private function correctUnrecordedWrite(array &$result, $wpdb): void {
        $statement = isset($wpdb->last_query) && is_string($wpdb->last_query) ? $wpdb->last_query : '';
        $isHiddenDml = ABJ_404_Solution_DatabaseMutationReceipt::writeCommand($statement) !== null
            && preg_match(self::WPDB_WRITE, $statement) !== 1;
        if (!$isHiddenDml) {
            if (preg_match(self::WPDB_INSERT, $statement) !== 1) {
                $result['insert_id'] = 0;
            }
            return;
        }
        if ($result['query_rows_affected'] !== 0) {
            return;
        }
        // Read before any nested query (diagnostics, hook restoration)
        // replaces the connection's last statement.
        $receipt = $this->readMutationReceipt($wpdb, $statement);
        if ($receipt === null) {
            $result['query_rows_affected'] = null;
            $result['rows_affected'] = 0;
            $result['insert_id'] = 0;
            return;
        }
        $result['query_rows_affected'] = $receipt->rowCount();
        $result['rows_affected'] = $receipt->rowCount();
        $result['insert_id'] = $receipt->insertId();
    }

    /**
     * Read ROW_COUNT() and LAST_INSERT_ID() for the statement wpdb just ran.
     *
     * Both values belong to one server session, so the read counts only when
     * it ran on the connection object the mutation used: wpdb replaces
     * $wpdb->dbh when it reconnects, and routing drop-ins set it to the
     * connection each statement was sent to. A changed connection, a failed
     * read or a ROW_COUNT() of -1 (the previous statement returned rows) means
     * the count is unknown, never a count of 0.
     *
     * The read is the plugin's bookkeeping, so wpdb goes on reporting the
     * mutation (last_query, last_result, num_rows and the rest) to whatever
     * reads it next.
     *
     * @param object $wpdb
     * @param string $statement The write wpdb just ran.
     * @return ABJ_404_Solution_DatabaseMutationReceipt|null Null when unknown.
     */
    private function readMutationReceipt($wpdb, string $statement): ?ABJ_404_Solution_DatabaseMutationReceipt {
        $connection = $wpdb->dbh ?? null;
        $read = ABJ_404_Solution_DatabaseDriverCallFallback::preservingResult($wpdb, static function () use ($wpdb, $connection): array {
            // DAO-bypass-approved: ROW_COUNT() must be read on the mutation's own session before anything else runs; the query pipeline would reconnect, retry or time-wrap it.
            $row = ABJ_404_Solution_DatabaseDriverCall::getRow($wpdb, ABJ_404_Solution_DatabaseMutationReceipt::QUERY, ARRAY_A);
            return array(
                'row' => $row,
                'error' => $wpdb->last_error ?? '',
                'sameConnection' => ($wpdb->dbh ?? null) === $connection,
            );
        });
        if (!$read['sameConnection'] || $read['error'] !== '') {
            return null;
        }
        return ABJ_404_Solution_DatabaseMutationReceipt::fromRow($statement, $read['row']);
    }

    /**
     * wpdb reads succeed only when they return an array, including an empty
     * array. Mutations accept the documented integer count (including zero)
     * or boolean true. False, null, negative, and other values are failures.
     *
     * @param mixed $driverResult
     * @param bool $producesRows
     * @return bool
     */
    private function driverResultSucceeded($driverResult, bool $producesRows): bool {
        if ($producesRows) {
            return is_array($driverResult);
        }
        if ($driverResult === true) {
            return true;
        }
        return is_int($driverResult) && $driverResult >= 0;
    }
}
