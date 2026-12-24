<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The one-time migration of stored redirect URLs from absolute to relative paths (upgrade from versions before 2.37.0),
 * for sites whose WordPress home URL has a subdirectory. It owns the migration and the resume record it keeps between
 * upgrade passes; ABJ404_Solution_DatabaseUpgradeBootstrap runs it on every createDatabaseTables() pass until it
 * reports itself complete.
 */
class ABJ404_Solution_DatabaseUpgradeRelativePathMigration {

    /**
     * Where migrate() keeps its place between passes: array(subdirectory, after_id, updated, pending?). Present
     * only while the migration is unfinished; the subdirectory lets a changed home URL start over. pending is the
     * batch saved before its UPDATE ran and cleared once the cursor moved past it: a map of row id to the length
     * (CHAR_LENGTH) of the url the row held when the batch was read.
     */
    const RELATIVE_PATHS_PROGRESS_OPTION = 'abj404_relative_paths_progress';

    /** The flag that ends the migration: the bootstrap runs migrate() on every pass until it holds '1'. */
    const COMPLETE_FLAG_OPTION = 'abj404_migrated_to_relative_paths';

    /** What the finished migration reports; display-only, nothing reads it back. */
    const RESULTS_OPTION = 'abj404_migration_results';

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    public function __construct(ABJ404_Solution_DatabaseCore $dbCore) {
        $this->dbCore = $dbCore;
    }

    /**
     * Migrate existing redirects from absolute paths to relative paths.
     * This is a one-time migration for upgrading from versions prior to 2.37.0.
     * Fixes Issue #24: Redirects now survive WordPress subdirectory changes.
     *
     * Rewrites the rows in id order, one bounded batch at a time (KD-510): a single UPDATE over every matching row of a
     * large table holds its locks until it finishes and is killed half way by a host's statement time limit. Each batch
     * is the next ids after the last row already rewritten (a read), then one UPDATE of exactly those ids, paced by the
     * shared ABJ404_Solution_BoundedWriteSweep (batch halves after a slow statement, 20 s budget). A rewritten row can
     * still match the subdirectory (a stored "/blog/blog/x" becomes "/blog/x"), so the table cannot be its own place
     * marker the way it is for a delete, and a batch must never be rewritten twice (KD-594). The place is therefore
     * kept in PROGRESS_OPTION until the migration finishes, and the batch is written ahead: its ids and url lengths are
     * saved BEFORE the UPDATE, the UPDATE only touches rows whose url still has the saved length, and the cursor moves
     * only after it. The length is the fingerprint because every rewrite shortens the url (it drops the subdirectory,
     * at least one character), so a row that still has the length it had when it was read has not been rewritten. It
     * needs no hash function (the newest MySQL has neither MD5() nor SHA1()) and no copy of the url, and the database
     * counts it in the column's own character set. A pass that dies or cannot save between those steps leaves a
     * record the next pass replays harmlessly. Every save is confirmed by reading it back; one that did not store
     * stops the pass with a logged error. The completion flag is confirmed before the record is deleted, so a flag
     * that did not store leaves the cursor in place instead of sending the next pass back to the first row. A pass
     * that stops on its budget leaves the flag unset so the next createDatabaseTables() pass (upgrade or activation,
     * the same trigger that retries a failed run) continues where it stopped. The reported count is the rows
     * confirmed rewritten and recorded; rows a pass that died rewrote before it could record them are not counted
     * again.
     *
     * @return array<string, mixed> Migration results with counts
     */
    public function migrate(): array {
        global $wpdb;

        $abj404logging = ABJ404_Solution_ServiceLocator::get('logging');

        // Get current WordPress subdirectory
        $homeURL = get_home_url();
        $urlPath = parse_url($homeURL, PHP_URL_PATH);

        if ($urlPath === false || $urlPath === null) {
            $urlPath = '';
        }

        $decodedPath = rawurldecode(rtrim($urlPath, '/'));
        $subdirectory = preg_replace('/[\x00-\x1F\x7F]/', '', $decodedPath);

        $results = array(
            'redirects_updated' => 0,
            'subdirectory' => $subdirectory,
            'errors' => array()
        );

        // Skip if WordPress is at domain root (no subdirectory)
        if (empty($subdirectory) || $subdirectory === '/') {
            $abj404logging->debugMessage("No subdirectory detected. Migration skipped.");
            return $results;
        }

        $startTime = ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        $tableNames = $this->dbCore->tableNameResolver();
        $redirectsTable = $tableNames->getPrefixedTableName('abj404_redirects');
        // Use a read-only inventory so this optional column check cannot repair
        // a missing table ahead of the non-repairing migration UPDATE.
        $printer = ABJ404_Solution_DatabaseDriverCall::suppressPrinter($wpdb, true);
        try {
            $columns = $tableNames->getTableColumnNames($redirectsTable);
        } finally {
            ABJ404_Solution_DatabaseDriverCall::restorePrinter($wpdb, $printer);
        }
        $columns = array_map('strtolower', $columns);
        $derivedKeyReset = '';
        foreach (array('regex_scope', 'query_order_key') as $column) {
            if (in_array($column, $columns, true)) {
                $derivedKeyReset .= ', ' . $column . ' = NULL';
            }
        }

        $abj404logging->infoMessage("Migrating redirects table to relative paths...");

        $pass = $this->rewriteRowsUnderSubdirectory($subdirectory, $derivedKeyReset);
        $finished = $pass['finished'];
        $updated = $pass['updated'];
        $afterId = $pass['after_id'];
        if ($pass['error'] !== '') {
            $results['errors'][] = $pass['error'];
        }
        $results['redirects_updated'] = $updated;

        if ($results['errors'] === array() && $finished) {
            $duration = ABJ404_Solution_ServiceLocator::clock()->nowFloat() - $startTime;
            $abj404logging->infoMessage(sprintf(
                "Migrated %d redirects in %.4f seconds.",
                $results['redirects_updated'],
                $duration
            ));

            // Note: Log entries are intentionally NOT migrated for performance.
            // Historical logs with absolute paths are display-only and don't affect functionality.

            $completionError = $this->recordCompletion($results);
            if ($completionError !== '') {
                $results['errors'][] = $completionError;
            } else {
                $abj404logging->infoMessage("Migration to relative paths completed successfully.");
            }
        } elseif ($results['errors'] === array()) {
            $abj404logging->infoMessage(sprintf(
                "Migration to relative paths used its time budget after %d redirects; the next upgrade pass continues after id %d.",
                $updated,
                $afterId
            ));
        }

        return $results;
    }

    /**
     * Mark the migration complete. The flag is confirmed before the resume record goes: the flag is what stops the next
     * pass and the record is what keeps that pass from starting over, so the record outlives a flag that did not store.
     *
     * @param array<string, mixed> $results What the migration reports.
     * @return string Empty when the flag is stored; otherwise the logged failure.
     */
    private function recordCompletion(array $results): string {
        // @cache-write-audit: opt-out - stores an upgrade completion flag.
        if (!$this->confirmOptionWrite(self::COMPLETE_FLAG_OPTION, '1', update_option(self::COMPLETE_FLAG_OPTION, '1'))) {
            return $this->logFailure('The relative path migration finished but its completion flag (' . self::COMPLETE_FLAG_OPTION
                . ') did not store. Its progress record is kept, so the next pass rewrites nothing twice and sets the flag.');
        }
        // @cache-write-audit: opt-out - stores upgrade bookkeeping.
        if (!$this->confirmOptionWrite(self::RESULTS_OPTION, $results, update_option(self::RESULTS_OPTION, $results))) {
            ABJ404_Solution_ServiceLocator::get('logging')->warn('The relative path migration could not store its results ('
                . self::RESULTS_OPTION . '); the migration itself is complete.');
        }
        delete_option(self::RELATIVE_PATHS_PROGRESS_OPTION);
        return '';
    }

    /**
     * One pass of the relative-path migration: rewrite the rows under the subdirectory in id order, a bounded batch at
     * a time, until none are left or the sweep's budget is spent. Each batch is saved before its UPDATE and its cursor
     * after it, and a batch the record still lists as pending is replayed (guarded) before any new one is read.
     *
     * @param string $subdirectory The decoded subdirectory, such as "/blog".
     * @param string $derivedKeyReset SET assignments clearing available URL-derived keys.
     * @return array{finished: bool, updated: int, after_id: int, error: string} finished is true only when no row
     *     under the subdirectory is left after after_id; an empty error with finished false means the budget ran out.
     */
    private function rewriteRowsUnderSubdirectory(string $subdirectory, string $derivedKeyReset): array {
        global $wpdb;

        // Uses CHAR_LENGTH() for UTF-8 multibyte character safety
        $subdirectoryWithSlash = $subdirectory . '/';

        // canonical_url stays in lockstep with url: the same CASE expression
        // applied to both columns so the captured-page JOIN keeps matching
        // logs_hits.requested_url after the path rewrite. Wrapped in
        // CONCAT('/', TRIM(BOTH '/' FROM ...)) to preserve the canonical form
        // (no leading-slash duplication, no trailing slash). The CASE WHEN
        // canonical_url IS NOT NULL guard avoids overwriting NULL rows
        // (post-upgrade, pre-backfill) which the daily backfill will fill.
        $canonicalCase = "CASE
                 WHEN url = %s OR url = %s THEN '/'
                 WHEN url LIKE %s THEN CONCAT('/', SUBSTRING(url, CHAR_LENGTH(%s) + 1))
                 ELSE url
             END";

        // The rows the migration rewrites: the subdirectory itself, with or without the slash, and everything under it.
        $underSubdirectory = "(url = %s OR url = %s OR url LIKE %s)";
        $underSubdirectoryParams = array(
            $subdirectory,                                  // exact match /blog
            $subdirectoryWithSlash,                         // with slash /blog/
            $wpdb->esc_like($subdirectoryWithSlash) . '%'  // with path /blog/*
        );
        $caseParams = array(
            $subdirectory,                                  // CASE: exact match /blog
            $subdirectoryWithSlash,                         // CASE: with slash /blog/
            $wpdb->esc_like($subdirectoryWithSlash) . '%', // CASE: with path /blog/*
            $subdirectoryWithSlash,                         // SUBSTRING length
        );

        $progress = $this->relativePathsProgress($subdirectory);
        $afterId = $progress['after_id'];
        $updated = $progress['updated'];
        $pending = $progress['pending'];
        // skip_repair: this optional step must not repair a missing table ahead of the schema pass that owns that.
        $sweep = new ABJ404_Solution_BoundedWriteSweep($this->dbCore, array('skip_repair' => true));
        $finished = false;
        $error = '';

        while (!$sweep->isSpent()) {
            $readLimit = null;
            if ($pending === array()) {
                $readLimit = $sweep->batchSize();
                $found = $this->readNextBatch($sweep, $underSubdirectory, $underSubdirectoryParams, $afterId, $readLimit);
                if ($found['error'] !== '') {
                    $error = 'Failed to update redirects: ' . $found['error'];
                    break;
                }
                $pending = $found['pending'];
                if ($pending === array()) {
                    $finished = true;
                    break;
                }
                // Write ahead: no row is rewritten while the batch cannot be recorded, so a pass that dies after the
                // UPDATE leaves the next pass the means to tell rewritten rows from rows still to do.
                if (!$this->saveProgress($subdirectory, $afterId, $updated, $pending)) {
                    $error = $this->logFailure('The relative path migration could not save the batch it was about to rewrite ('
                        . self::RELATIVE_PATHS_PROGRESS_OPTION . ' did not store). No row was rewritten; the next pass tries again.');
                    break;
                }
            }

            // Each row is rewritten only while its url still has the length the record names (id and length paired
            // exactly): a row the earlier statement of a dead pass already rewrote is shorter and is skipped.
            // canonical_url is assigned BEFORE url so that both read the url as stored, never the one just assigned.
            $guardCases = array();
            $guardParams = array();
            foreach ($pending as $id => $urlLength) {
                $guardCases[] = 'WHEN %d THEN %d';
                $guardParams[] = $id;
                $guardParams[] = $urlLength;
            }
            $written = $sweep->write(
                "UPDATE {wp_abj404_redirects}
             SET canonical_url = CASE
                     WHEN canonical_url IS NULL THEN NULL
                     ELSE CONCAT('/', TRIM(BOTH '/' FROM (" . $canonicalCase . ")))
                 END,
                 url = " . $canonicalCase . $derivedKeyReset . "
             WHERE id IN (" . implode(',', array_keys($pending)) . ")
                 AND CHAR_LENGTH(url) = CASE id " . implode(' ', $guardCases) . " END
                 AND " . $underSubdirectory,
                array_merge($caseParams, $caseParams, $guardParams, $underSubdirectoryParams),
                'relative path migration'
            );
            if ($written['error'] !== '') {
                $error = 'Failed to update redirects: ' . $written['error'];
                break;
            }
            $updated += $written['affected'];
            $afterId = max(array_keys($pending));
            $batchSize = count($pending);
            $pending = array();
            if (!$this->saveProgress($subdirectory, $afterId, $updated, $pending)) {
                $error = $this->logFailure('The relative path migration rewrote a batch of redirects but could not save its progress ('
                    . self::RELATIVE_PATHS_PROGRESS_OPTION . ' did not store). The batch stays recorded as pending, and the next pass checks it before going on.');
                break;
            }
            if ($readLimit !== null && $batchSize < $readLimit) {
                $finished = true;
                break;
            }
        }

        return array('finished' => $finished, 'updated' => $updated, 'after_id' => $afterId, 'error' => $error);
    }

    /**
     * Read the next batch of rows under the subdirectory: their ids and the length (CHAR_LENGTH) of the url each holds
     * now. The length is counted by the database, in the column's own character set, so the guarded UPDATE later
     * compares like with like whatever the connection charset.
     *
     * @param ABJ404_Solution_BoundedWriteSweep $sweep Sends the statement.
     * @param string $underSubdirectory The WHERE condition selecting the rows the migration rewrites.
     * @param array<int, string> $underSubdirectoryParams Values for that condition's placeholders.
     * @param int $afterId Only rows with a greater id are read.
     * @param int $limit The most rows to read.
     * @return array{error: string, pending: array<int, int>} pending maps id to url length, in id order.
     */
    private function readNextBatch(ABJ404_Solution_BoundedWriteSweep $sweep, string $underSubdirectory,
            array $underSubdirectoryParams, int $afterId, int $limit): array {
        $result = $sweep->send(
            sprintf('SELECT id, CHAR_LENGTH(url) AS url_length FROM {wp_abj404_redirects} WHERE %s AND id > %%d ORDER BY id LIMIT %%d', $underSubdirectory),
            array_merge($underSubdirectoryParams, array($afterId, $limit))
        );
        $error = ABJ404_Solution_DatabaseMutationResultValidator::errorOf(
            $result,
            'The relative path migration read did not confirm success.'
        );
        if ($error !== '') {
            return array('error' => $error, 'pending' => array());
        }
        $pending = array();
        $rows = isset($result['rows']) && is_array($result['rows']) ? $result['rows'] : array();
        foreach ($rows as $row) {
            $id = is_array($row) ? ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1) : null;
            $urlLength = is_array($row) ? ABJ404_Solution_ExactInteger::read($row['url_length'] ?? null, 1) : null;
            if ($id === null || $urlLength === null) {
                return array('error' => 'The relative path migration read returned a row without a usable id and url length.',
                    'pending' => array());
            }
            $pending[$id] = $urlLength;
        }
        return array('error' => '', 'pending' => $pending);
    }

    /**
     * Where an unfinished relative-path migration stopped.
     *
     * @param string $subdirectory The subdirectory this pass migrates; a record kept for another one is stale.
     * @return array{after_id: int, updated: int, pending: array<int, int>}
     */
    private function relativePathsProgress(string $subdirectory): array {
        $stored = ABJ404_Solution_OptionShapeRead::arrayValue(self::RELATIVE_PATHS_PROGRESS_OPTION, array());
        if (!is_array($stored) || ($stored['subdirectory'] ?? null) !== $subdirectory) {
            return array('after_id' => 0, 'updated' => 0, 'pending' => array());
        }
        return array(
            'after_id' => ABJ404_Solution_ExactInteger::readOr($stored['after_id'] ?? null, 0, 0),
            'updated' => ABJ404_Solution_ExactInteger::readOr($stored['updated'] ?? null, 0, 0),
            'pending' => $this->readPendingBatch($stored['pending'] ?? null),
        );
    }

    /**
     * The saved batch, exactly as written or not at all: a record that is not a map of positive ids to positive url
     * lengths is discarded with a warning (the database row is the only copy, so there is nothing to repair it from).
     *
     * @param mixed $stored The record's pending entry.
     * @return array<int, int>
     */
    private function readPendingBatch($stored): array {
        if ($stored === null || $stored === array()) {
            return array();
        }
        $pending = array();
        $readable = is_array($stored);
        if (is_array($stored)) {
            foreach ($stored as $id => $value) {
                $key = ABJ404_Solution_ExactInteger::read($id, 1);
                $urlLength = ABJ404_Solution_ExactInteger::read($value, 1);
                if ($key === null || $urlLength === null) {
                    $readable = false;
                    break;
                }
                $pending[$key] = $urlLength;
            }
        }
        if (!$readable) {
            ABJ404_Solution_ServiceLocator::get('logging')->warn('The relative path migration found an unreadable pending batch in '
                . self::RELATIVE_PATHS_PROGRESS_OPTION . ' and discarded it.');
            return array();
        }
        return $pending;
    }

    /**
     * Record where the migration is. The record is written only to be read by the next pass, so a write that did not
     * store is a failure the caller must act on.
     *
     * @param array<int, int> $pending The batch about to be (or just) rewritten; empty once the cursor moved past it.
     * @return bool True only when the record is stored.
     */
    private function saveProgress(string $subdirectory, int $afterId, int $updated, array $pending): bool {
        $record = array('subdirectory' => $subdirectory, 'after_id' => $afterId, 'updated' => $updated);
        if ($pending !== array()) {
            $record['pending'] = $pending;
        }
        return $this->confirmOptionWrite(
            self::RELATIVE_PATHS_PROGRESS_OPTION,
            $record,
            // @cache-write-audit: opt-out - stores the upgrade resume record.
            update_option(self::RELATIVE_PATHS_PROGRESS_OPTION, $record, false)
        );
    }

    /**
     * Confirm a native option write. A false result can also mean the row already holds the value.
     * @param mixed $value
     */
    private function confirmOptionWrite(string $name, $value, bool $written): bool {
        if ($written) {
            return true;
        }
        ABJ404_Solution_OptionCacheInvalidator::site($name);
        $stored = ABJ404_Solution_OptionShapeRead::read(array(
            'name' => $name,
            'shape' => is_array($value) ? ABJ404_Solution_OptionShapeRead::SHAPE_ARRAY : ABJ404_Solution_OptionShapeRead::SHAPE_SCALAR,
            'default' => null,
        ));
        return $stored === $value;
    }

    /** Log a failure that stops the pass and hand its text back for the pass's result. */
    private function logFailure(string $message): string {
        ABJ404_Solution_ServiceLocator::get('logging')->errorMessage($message);
        return $message;
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseUpgradeRelativePathMigration::class);
}
