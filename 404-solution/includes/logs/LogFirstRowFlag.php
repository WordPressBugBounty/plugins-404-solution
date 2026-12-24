<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: covered by tests/LogRetentionFirstRowMarkerRealDbTest.php, through the retention and auto-trim callers.
/**
 * Owns the invariant behind the Logs tab URL dropdown: every URL that still has log rows has exactly one row
 * flagged `min_log_id`.
 *
 * Writers flag a URL's first row. Every code path that deletes log rows (age and size retention, the table-full
 * auto-trim) runs {@see self::carrySql()} first with the ids it is about to delete, so the flag always moves to a
 * row that stays. The upgrade backfill flags the first rows of a table that predates the column through
 * {@see self::flagFirstRowsSql()}. Every statement here only ever SETS a flag and works from the table as it is when
 * the statement runs: a statement that cleared flags, or wrote values read earlier, could undo the flag a delete
 * path had just carried and drop a URL from the dropdown (KD-846). A stray extra flag is harmless: the dropdown
 * lists a URL once however many of its rows are flagged.
 *
 * This lives on a class of its own, not on the retention repository, so a request still running
 * the previous release's code can call the new statement through the autoloader of the release that is installed.
 */
final class ABJ404_Solution_LogFirstRowFlag {

    /**
     * The statement that keeps the Logs tab URL dropdown whole while log rows are deleted.
     *
     * The dropdown lists the rows flagged `min_log_id`: one per URL, set by the writer on a URL's first row.
     * Deleting that row would drop the URL from the dropdown while its newer rows remain. This statement runs
     * BEFORE a delete of $ids and flags, for each URL whose flagged row is in $ids, one row of that URL that is
     * not. A URL with no row left gets nothing, which is right: it has nothing to show.
     *
     * Which surviving row carries the flag does not matter: the dropdown only reads the URL from it. The
     * subquery therefore has no ORDER BY, so it walks the requested_url index and stops at the first row that
     * stays (at most one slice of ids skipped). Asking for the lowest id instead made the optimizer scan the
     * primary key per URL: 93 s against 12 ms for 1000 cold URLs in a 300000 row table (MariaDB 11.8).
     *
     * It touches only rows named through the primary key ($ids) and one index lookup per flagged URL, never the
     * table. The survivors are chosen in a derived table that is joined to the table by primary key, with the
     * derived table read first (STRAIGHT_JOIN). The derived table lets MySQL and MariaDB update the table the
     * subquery reads (error 1093 otherwise), and DISTINCT keeps the optimizer from merging it back into the update.
     *
     * The earlier shape, `UPDATE t SET ... WHERE id IN (SELECT survivor FROM (...))`, ran as a scan of the whole
     * primary key on MariaDB (every row of the table examined, and so locked, for each slice: 21,000 rows locked
     * to flag one row in the 4.4.4 release run's MariaDB cells), because a single-table UPDATE cannot turn that
     * IN into a lookup there. MySQL 8 turned it into a lookup, which is why only the MariaDB cells showed it.
     *
     * @param string $table Log table as the caller's query layer expands it, e.g. '{wp_abj404_logsv2}'.
     * @param array<int,int> $ids The log ids about to be deleted; at least one.
     * @return string The UPDATE statement.
     * @throws InvalidArgumentException When $ids is empty or holds a non-positive id.
     */
    public static function carrySql(string $table, array $ids): string {
        if ($ids === array()) {
            throw new InvalidArgumentException('carrySql needs at least one log id.');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new InvalidArgumentException('carrySql needs positive integer log ids.');
            }
        }
        $idList = implode(',', $ids);
        return 'UPDATE (SELECT DISTINCT (SELECT later.id FROM ' . $table . ' later'
            . ' WHERE later.requested_url = doomed.requested_url AND later.id NOT IN (' . $idList . ')'
            . ' LIMIT 1) AS survivor'
            . ' FROM ' . $table . ' doomed WHERE doomed.id IN (' . $idList . ') AND doomed.min_log_id = 1'
            . ') carried STRAIGHT_JOIN ' . $table . ' target ON target.id = carried.survivor'
            . ' SET target.min_log_id = 1';
    }

    /**
     * The statement the min_log_id backfill runs for one batch of log ids.
     *
     * Flags every row of $ids that has no earlier row for the same URL, judged when the statement runs, not when
     * the backfill read the ids: a row retention deleted in between is simply not there, and the row that is now
     * its URL's first row gets the flag. A row that is not first keeps a flag it already has (a delete path may
     * have just carried one to it) and otherwise becomes 0, so a finished pass leaves no NULL behind.
     *
     * The first rows are chosen in a materialised derived table: MySQL refuses a subquery over the table being
     * updated (error 1093) unless it is materialised, and DISTINCT keeps the optimizer from merging it back.
     *
     * @param string $table Log table as the caller's query layer expands it, e.g. '{wp_abj404_logsv2}'.
     * @param array<int,int> $ids The log ids of the batch; at least one.
     * @param string $urlIndexHint Optional ` force index (requested_url)` clause (leading space) for an imported
     *        table whose statistics still describe an empty table; empty when the index is not usable.
     * @return string The UPDATE statement.
     * @throws InvalidArgumentException When $ids is empty or holds a non-positive id.
     */
    public static function flagFirstRowsSql(string $table, array $ids, string $urlIndexHint = ''): string {
        if ($ids === array()) {
            throw new InvalidArgumentException('flagFirstRowsSql needs at least one log id.');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new InvalidArgumentException('flagFirstRowsSql needs positive integer log ids.');
            }
        }
        $idList = implode(',', $ids);
        return 'UPDATE ' . $table . ' SET min_log_id = CASE WHEN id IN ('
            . 'SELECT first_id FROM ('
            . 'SELECT DISTINCT candidate.id AS first_id FROM ' . $table . ' candidate WHERE candidate.id IN (' . $idList . ')'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $table . ' earlier_row' . $urlIndexHint
            . ' WHERE earlier_row.requested_url = candidate.requested_url AND earlier_row.id < candidate.id)'
            . ') firsts) THEN 1 ELSE COALESCE(min_log_id, 0) END'
            . ' WHERE id IN (' . $idList . ')';
    }
}
