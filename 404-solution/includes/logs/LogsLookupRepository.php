<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Repository for the wp_abj404_lookup table (lkup_value to id mapping).
 *
 * The lookup table stores small repeating strings (currently user names) by id
 * so the wide logsv2 table can keep a compact integer reference instead of
 * repeating the string per log row. Three operations: insert-or-get-id by
 * value, reverse-lookup by value, and duplicate cleanup (used during
 * fresh-install repair).
 *
 * Extracted from LogsRepository under M201. Consumed by LogsWriter during log
 * writes (insertLookupValueAndGetID) and by DatabaseUpgradeTableRepair (via
 * the LogsRepository facade) for duplicate cleanup.
 */
class ABJ404_Solution_LogsLookupRepository {

    /** Duplicated logins one listing of still-referenced duplicate lookup rows returns. */
    const DUPLICATE_SWEEP_LIST_SIZE = 100;

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Logging|null $logging
     */
    public function __construct(ABJ404_Solution_DatabaseCore $dbCore, $logging = null) {
        $this->dbCore = $dbCore;
        $this->logger = $logging !== null ? $logging : ABJ404_Solution_ServiceLocator::get('logging');
    }

    /**
     * Insert a lookup value (or fetch its existing id) and return the id.
     *
     * @param string $valueToInsert
     * @return int 0 when no id could be established: the statement failed, or the
     *   server's receipt for it was unreadable (the harvester then reports 0,
     *   never an earlier row's id). Lookup ids start at 1; a log row written
     *   with 0 carries no username.
     */
    public function insertLookupValueAndGetID($valueToInsert) {
        $query = "INSERT INTO {wp_abj404_lookup} (lkup_value) VALUES (%s) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)";
        $result = $this->dbCore->queryAndGetResults($query, array('query_params' => array($valueToInsert)));
        // The query envelope snapshots native mutation metadata before nested
        // diagnostics can replace wpdb's fields. It also handles timeout-wrapped
        // INSERTs that WordPress does not recognize as mutations.
        if (!empty($result['last_error'])) { return 0; }
        $insertId = $result['insert_id'] ?? 0;
        return is_scalar($insertId) ? intval($insertId) : 0;
    }

    /**
     * Reverse-lookup the oldest id for an existing value while legacy duplicates may remain.
     * Returns -1 if missing.
     *
     * @param string $userName
     * @return int
     */
    public function getLookupIDForUser($userName) {
        $query = "select id from {wp_abj404_lookup} where lkup_value = %s ORDER BY id LIMIT 1";
        $results = $this->dbCore->queryAndGetResults($query, array('query_params' => array($userName)));
        $lookupRows = is_array($results['rows']) ? $results['rows'] : array();
        if (count($lookupRows) > 0) {
            $row1 = is_array($lookupRows[0]) ? $lookupRows[0] : array();
            $id = isset($row1['id']) ? $row1['id'] : 0;
            return is_scalar($id) ? intval($id) : 0;
        }
        return -1;
    }

    /**
     * Repair the lookup table after duplicate lkup_value rows accumulate
     * (pre-4.1.8 installs could insert duplicates before the unique key).
     * Runs with log_errors=false / skip_repair=true so a missing table during
     * fresh-install doesn't spam the debug log or trigger repair recursion.
     *
     * Each duplicated value keeps its oldest row. The log rows of the newer
     * copies are attributed to that row first, and a copy a log row still
     * points at is never removed, so no 404 log row loses its login (KD-497).
     * The repoint runs only when the lookup table (small: one row per login)
     * holds a duplicate, so an ordinary upgrade never walks the logs table.
     *
     * It runs inside admin requests and cron on logs tables of any size, so both phases send LIMIT-bounded
     * statements (KD-507): one UPDATE over every log row of a login would hold its row locks until it finished
     * and could be killed half way by a host's statement limit. Phase one moves the log rows of each still-referenced
     * duplicate in batches until a statement moves fewer than its limit; phase two,
     * which starts only once a listing finds no referenced duplicate left, removes the duplicates nothing points
     * at, in batches. The pace (batch size, shrinking after a slow statement, the time and statement budget) is
     * ABJ404_Solution_BoundedWriteSweep's, and a sweep that ends on its budget is not a failure: the
     * sweep keeps no state of its own, because the tables are its state (a login's log rows either point at its
     * oldest row or they do not), so the next run starts from whatever this one left and the unique key can be
     * added once a run finishes.
     *
     * A failure is logged and ends the sweep, never thrown: the upgrade that called it must go on, and every log
     * row stays attributed to a login whether or not the sweep finished.
     *
     * @return void
     */
    public function correctDuplicateLookupValues(): void {
        $options = array('log_errors' => false, 'skip_repair' => true);
        $found = $this->dbCore->queryAndGetResults(
            'SELECT lkup_value FROM {wp_abj404_lookup} GROUP BY lkup_value HAVING COUNT(*) > 1 LIMIT 1', $options);
        if (empty($found['rows'])) {
            return;
        }

        $sweep = new ABJ404_Solution_BoundedWriteSweep($this->dbCore, $options);
        $sql = array();
        foreach (array('listReferencedDuplicateLookupRows.sql', 'repointDuplicateLookupReferences.sql',
                'deleteUnreferencedDuplicateLookupRows.sql') as $file) {
            $sql[$file] = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . '/../sql/' . $file);
        }

        $repointed = $this->repointReferencedDuplicates($sweep, $sql);
        $error = $repointed['error'];
        if ($error === '' && $repointed['complete']) {
            $error = $sweep->drain($sql['deleteUnreferencedDuplicateLookupRows.sql'], array(),
                'duplicate lookup rows cleanup')['error'];
        }
        if ($error !== '') {
            $this->logger->warn('correctDuplicateLookupValues: ' . $error);
        }
    }

    /**
     * Phase one: move the log rows of every duplicate lookup row that a log row still points at onto the login's
     * oldest row, batch by batch.
     *
     * @param ABJ404_Solution_BoundedWriteSweep $sweep The sweep's pace; every statement goes through it.
     * @param array<string, string> $sql The sweep's statement templates by file name.
     * @return array{error: string, complete: bool} complete is true only when a listing found no referenced
     *     duplicate left, which is what lets phase two start; an empty error with complete false means the sweep
     *     spent its budget and the next run resumes.
     */
    private function repointReferencedDuplicates(ABJ404_Solution_BoundedWriteSweep $sweep, array $sql): array {
        while (!$sweep->isSpent()) {
            $listed = ABJ404_Solution_DatabaseReadResultValidator::confirm(
                $sweep->send($sql['listReferencedDuplicateLookupRows.sql'], array(self::DUPLICATE_SWEEP_LIST_SIZE)),
                'The duplicate lookup rows listing');
            if ($listed['last_error'] !== '') {
                return array('error' => $listed['last_error'], 'complete' => false);
            }
            if ($listed['rows'] === array()) {
                return array('error' => '', 'complete' => true);
            }
            foreach ($listed['rows'] as $pair) {
                $pair = is_array($pair) ? $pair : array();
                $duplicateId = ABJ404_Solution_ExactInteger::read($pair['duplicate_id'] ?? null, 1);
                $keptId = ABJ404_Solution_ExactInteger::read($pair['kept_id'] ?? null, 1);
                if ($duplicateId === null || $keptId === null) {
                    return array('error' => 'The duplicate lookup rows listing returned a row without readable ids.',
                        'complete' => false);
                }
                $moved = $sweep->drain($sql['repointDuplicateLookupReferences.sql'], array($keptId, $duplicateId),
                    'duplicate lookup repoint');
                if ($moved['error'] !== '') {
                    return array('error' => $moved['error'], 'complete' => false);
                }
                if (!$moved['complete']) {
                    return array('error' => '', 'complete' => false);
                }
            }
        }
        return array('error' => '', 'complete' => false);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsLookupRepository::class);
}
