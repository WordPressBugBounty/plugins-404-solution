<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../DatabaseCollationHelper.php';
require_once __DIR__ . '/../PluginTableCollationPolicy.php';

/**
 * Permanent-DDL discovery, execution, and materialization verification for
 * plugin tables.
 *
 * Owns discovering the permanent (non-Temp) CREATE-TABLE DDL files on disk
 * (discoverPermanentDDLFiles), running them with charset/collation rewriting
 * applied (runInitialCreateTables / createMissingPermanentTables /
 * applyPluginTableCharsetCollate), and verifying each CREATE actually
 * materialized the table on disk (verifyTableMaterialized).
 *
 * Extracted from the table-bootstrap orchestrator (DatabaseUpgradeBootstrap)
 * for the same reason as the lowercase-rename collaborator: DDL execution is
 * a distinct concern from bootstrap orchestration, with its own file-glob
 * discovery and per-table materialization verification.
 *
 * Seeding the DATA a newly added column needs is deliberately NOT here: that
 * is {@see ABJ404_Solution_DatabaseUpgradeAddedColumnBackfill}, reached from
 * the schema-diff component that knows a column was actually added.
 *
 * Collaborator of ABJ404_Solution_DatabaseUpgradeBootstrap, which constructs
 * it fresh on every call (never cached) with the upgrade coordinator and the
 * current DB core / logger, so it always observes whichever dependencies are
 * current at call time (dbCore / logger can be swapped at runtime via
 * replaceDatabaseUpgradeDependencies() on the owning component).
 */
class ABJ404_Solution_DatabaseTableDdlExecutor {

    /** @var ABJ404_Solution_DatabaseUpgradeCoordinator */
    private $coordinator;

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_DatabaseUpgradeCoordinator $coordinator
     * @param ABJ404_Solution_DatabaseCore $dbCore Deliberately untyped at the
     *   PHP level (matching ABJ404_Solution_DatabaseUpgradeComponent::$dbCore):
     *   this collaborator needs methods from both DatabaseCoreInterface
     *   (tableNameResolver) and DatabaseQueryInterface (queryAndGetResults,
     *   doTableNameReplacements), and PHP 7.4 (the plugin's floor version) has
     *   no intersection types. Test doubles (e.g. Abj404NullDatabaseCore)
     *   implement those interfaces without extending the concrete class, so a
     *   native type hint here would break them.
     * @param ABJ404_Solution_Logging $logger
     */
    public function __construct(ABJ404_Solution_DatabaseUpgradeCoordinator $coordinator,
            $dbCore, ABJ404_Solution_Logging $logger) {
        $this->coordinator = $coordinator;
        $this->dbCore = $dbCore;
        $this->logger = $logger;
    }

    /**
     * Discover all permanent (non-Temp) DDL files and extract table metadata.
     *
     * @param-out string|null $bundledLogsDdl The log table definition before extension filters.
     * @return array<int, array{placeholder: string, bareTableName: string, ddlContent: string}>
     */
    public function discoverPermanentDDLFiles(?string &$bundledLogsDdl = null): array {
        $bundledLogsDdl = null;
        $sqlDir = __DIR__ . '/../../sql';
        $files = glob($sqlDir . '/create*Table.sql') ?: [];
        sort($files);

        $result = [];
        foreach ($files as $file) {
            if (stripos(basename($file), 'Temp') !== false) {
                continue;
            }
            $ddlContent = ABJ404_Solution_FileSystemService::readFileContents($file);
            $invalidReason = null;
            if (!is_string($ddlContent) || trim($ddlContent) === '') {
                $invalidReason = 'empty or unreadable.';
            } elseif (!preg_match('/\{(wp_(abj404_\w+))\}/', $ddlContent, $m)) {
                $invalidReason = 'malformed: no {wp_abj404_*} table-name placeholder found.';
            }
            if ($invalidReason !== null) {
                // Tie the diagnostic to this specific file: the zero-entries
                // guard in runInitialCreateTables() only fires when EVERY
                // file fails, so a lone empty/unreadable file among otherwise
                // healthy ones would otherwise leave its table missing with
                // no trail explaining why.
                $this->logger->errorMessage(
                    'discoverPermanentDDLFiles() found ' . basename($file) . ' ' . $invalidReason
                    . ' The table this file defines will not be created or repaired until the file is restored. '
                    . 'Likely cause: a corrupted or incomplete plugin installation.'
                );
                continue;
            }
            // Transient staged-build tables (view_build, view_done, view_deleteme)
            // are owned by the staged view-build collaborators.
            // stageCreateBuildTable() creates view_build on demand, stageRenameSwap()
            // renames it to view_done, and view_deleteme is the ephemeral previous-
            // generation served table that gets dropped right after the swap. None
            // of them should participate in the permanent-DDL bootstrap, repair, or
            // missing-table check loops. Their absence between builds is normal,
            // not a corruption signal.
            if (in_array($m[2], array('abj404_view_build', 'abj404_view_done', 'abj404_view_deleteme'), true)) {
                continue;
            }
            if (basename($file) === 'createLogTable.sql') {
                $bundledLogsDdl = $ddlContent;
            }
            $result[] = [
                'placeholder' => '{' . $m[1] . '}',
                'bareTableName' => $m[2],
                'ddlContent' => $ddlContent,
            ];
        }
        // Extension point: add-ons can register extra permanent abj404_* tables
        // (same entry shape as above) to join the create/verify loops; malformed
        // entries from a misbehaving callback are dropped.
        $filtered = apply_filters('abj404_permanent_ddl_files', $result);
        if (!is_array($filtered)) {
            return $result;
        }
        $validated = array();
        foreach ($filtered as $entry) {
            if (is_array($entry)
                    && isset($entry['placeholder'], $entry['bareTableName'], $entry['ddlContent'])
                    && is_string($entry['placeholder']) && trim($entry['placeholder']) !== ''
                    && is_string($entry['bareTableName']) && trim($entry['bareTableName']) !== ''
                    && is_string($entry['ddlContent']) && trim($entry['ddlContent']) !== '') {
                $validated[] = array('placeholder' => $entry['placeholder'],
                    'bareTableName' => $entry['bareTableName'], 'ddlContent' => $entry['ddlContent']);
            }
        }
        return $validated;
    }

    /** @return void */
    public function runInitialCreateTables() {
        // Re-add a stripped `id` PRIMARY KEY (via ALTER) BEFORE any CREATE TABLE
        // IF NOT EXISTS runs.  Without this step, an existing-but-broken table
        // (missing the file's `id` PRIMARY KEY) would survive the IF NOT EXISTS
        // check and verifyColumns would only ALTER ADD the missing non-PK
        // columns, leaving the table without its primary key.  Lives here (not
        // just in correctIssuesBefore) so cron callers of createDatabaseTables()
        // (which don't pass the $updatingToNewVersion flag) also repair
        // stripped tables instead of propagating the broken state.
        $this->coordinator->tableRepairUpgrade()->repairStrippedViewCacheTable();

        $ngramTable = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
        $ngramEpochMigrationSafe = $this->coordinator->nGramUpgrade()->ensureLastUpdatedEpochColumn($ngramTable);

        $bundledLogsDdl = null;
        $ddlEntries = $this->discoverPermanentDDLFiles($bundledLogsDdl);
        if (empty($ddlEntries)) {
            // Zero DDL files discovered means no plugin table can be created
            // or repaired this run -- the plugin cannot function. Per the
            // defensive-coding standard ("Can the plugin still do its job
            // after this failure?"), this is a real error, not a warning:
            // silently doing nothing here would leave a fresh install with
            // no tables and no diagnostic trail explaining why.
            $this->logger->errorMessage(
                'discoverPermanentDDLFiles() found zero permanent CREATE-TABLE '
                . 'files (glob: includes/sql/create*Table.sql). No plugin tables '
                . 'can be created or repaired until this is resolved. Likely '
                . 'causes: a corrupted/incomplete plugin installation, the '
                . 'includes/sql/ directory missing or unreadable, or glob() '
                . 'disabled via php.ini disable_functions.'
            );
        }
        foreach ($ddlEntries as $ddlEntry) {
            if (!is_array($ddlEntry)) {
                continue;
            }
            $placeholder = isset($ddlEntry['placeholder']) && is_string($ddlEntry['placeholder'])
                ? $ddlEntry['placeholder'] : '';
            $bareTableName = isset($ddlEntry['bareTableName']) && is_string($ddlEntry['bareTableName'])
                ? $ddlEntry['bareTableName'] : '';
            $ddlContent = isset($ddlEntry['ddlContent']) && is_string($ddlEntry['ddlContent'])
                ? $ddlEntry['ddlContent'] : '';

            $tableName = $this->dbCore->doTableNameReplacements($placeholder);
            $query = $this->executePermanentCreate($ddlContent, $tableName);

            // Per-table post-CREATE verification: confirm the table actually
            // exists on disk. queryAndGetResults logs SQL errors generically,
            // but a silently-failing CREATE (concurrent DROP, swallowed parse
            // error, prefix drift, or insufficient privileges) is invisible
            // without an explicit existence check. Log per-table so the debug
            // log identifies which DDL didn't materialize and why downstream
            // auto-repair attempts will keep failing.
            if ($query === null || !$this->verifyTableMaterialized(array('tableName' => $tableName, 'placeholder' => $placeholder))) {
                // Don't abort the loop. Other tables can still get created.
                continue;
            }

            // Targeted online-DDL column add(s) before the generic verifyColumns()
            // flow runs a bare ALTER. On large logsv2 tables (multi-GB on
            // busy sites) bare ADD COLUMN can block the table for tens of
            // seconds; the targeted helper uses ALGORITHM=INPLACE, LOCK=NONE
            // so InnoDB 5.6 or newer picks the lockless online-DDL path. If the
            // engine doesn't support it the helper falls back silently and
            // verifyColumns() picks up the column add as a safety net.
            if ($bareTableName === 'abj404_logsv2') {
                $this->coordinator->canonicalUrlBackfillUpgrade()->ensureLogsv2CanonicalUrlColumn($tableName);
            }
            // Same logic for the redirects side. canonical_url is required by
            // setupRedirect() and was added in 4.1.11; on a small fraction of
            // sites dbDelta silently fails to add it, so every captured 404
            // emits "Unknown column 'canonical_url' in 'field list'" until
            // verifyColumns eventually retries. Eagerly running the targeted
            // add closes that window.
            if ($bareTableName === 'abj404_redirects') {
                $this->coordinator->canonicalUrlBackfillUpgrade()->ensureRedirectsCanonicalUrlColumn($tableName);
                // Denorm Step 3a (i459): same eager online-DDL add for the four
                // derived columns (logshits, last_used, dest_for_view,
                // published_status) so they exist before verifyColumns() and
                // before the chunked backfill reads them. Idempotent: each
                // column is SHOW COLUMNS-guarded, so this is a no-op once added.
                $this->coordinator->redirectsDenormBackfillUpgrade()->ensureRedirectsDenormColumns($tableName);
            }
            if ($bareTableName === 'abj404_ngram_cache' && !$ngramEpochMigrationSafe) {
                continue;
            }

            $this->coordinator->schemaDiffUpgrade()->verifyColumns($tableName, $query, $bundledLogsDdl);
        }

        // Check the log index against the bundled DDL already read during discovery.
        $logsTable = $this->dbCore->doTableNameReplacements("{wp_abj404_logsv2}");
        $this->coordinator->indexesUpgrade()->ensureLogsCompositeIndex($logsTable, $bundledLogsDdl);
    }

    /**
     * Materialize ONLY the permanent plugin tables that are currently missing,
     * and nothing else.
     *
     * This is the bounded counterpart to runInitialCreateTables(), for the
     * per-query missing-table auto-repair path
     * (DatabaseRepairPolicy::attemptMissingTableRepairAndRetry). That path runs
     * inline inside whatever request happened to issue the failing query --
     * frontend 404 dispatch, admin AJAX, REST -- so it must do the minimum work
     * that makes the caller's retry succeed and no more.
     *
     * The work here is bounded by construction:
     *   - one SHOW TABLES probe per permanent DDL file (metadata only),
     *   - one CREATE TABLE IF NOT EXISTS per table that is actually missing,
     *   - one post-CREATE materialization probe for each of those.
     * Every create*Table.sql file carries its full column list AND its full
     * index list, so a table created here is complete: it needs no follow-up
     * ALTER, no verifyColumns() diff (there is nothing to diff against a table
     * built from the current DDL), and no index pass.
     *
     * Deliberately absent, versus runInitialCreateTables() /
     * reallyCreateDatabaseTables(): the schema-wide collation sweep, the
     * MyISAM-to-InnoDB engine conversion, createIndexes(), the canonical_url
     * and denorm backfills, the lowercase-rename / orphan-adoption scan, the
     * permalink-cache rebuild, and the relative-path URL migration. Those are
     * drift correction and data backfill across tables that are NOT missing;
     * they are the daily maintenance cron's job (runSelfHealPrologue), never a
     * user-facing request's. Running them inline is what turned a single
     * missing table on a large site into a multi-minute admin-AJAX stall.
     *
     * @return array<int, string> Fully-qualified names of the tables that were
     *   missing on entry and that this pass materialized. Empty when nothing
     *   was missing, or when every CREATE failed to materialize.
     */
    public function createMissingPermanentTables(): array {
        $created = array();
        foreach ($this->discoverPermanentDDLFiles() as $ddlEntry) {
            if (!is_array($ddlEntry)) {
                continue;
            }
            $placeholder = isset($ddlEntry['placeholder']) && is_string($ddlEntry['placeholder'])
                ? $ddlEntry['placeholder'] : '';
            $ddlContent = isset($ddlEntry['ddlContent']) && is_string($ddlEntry['ddlContent'])
                ? $ddlEntry['ddlContent'] : '';
            if ($placeholder === '' || $ddlContent === '') {
                continue;
            }
            $tableName = $this->dbCore->doTableNameReplacements($placeholder);
            if (!is_string($tableName) || $tableName === '') {
                continue;
            }
            // Skip tables that already exist: the repair exists to close the
            // gap for the one table the failing query named, not to re-run DDL
            // for the whole schema on every recovered query.
            if ($this->tableExistsOnDisk($tableName)) {
                continue;
            }

            if ($this->executePermanentCreate($ddlContent, $tableName) !== null
                && $this->verifyTableMaterialized(array('tableName' => $tableName, 'placeholder' => $placeholder))) {
                $created[] = $tableName;
            }
        }
        return $created;
    }

    /**
     * Metadata-only existence probe for a fully-qualified plugin table.
     *
     * Routed through queryAndGetResults() (not a raw $wpdb->get_var()) so it
     * carries the DAO's query-timeout wrapper: a concurrent CREATE/ALTER/DROP
     * can hold a metadata lock that SHOW TABLES waits on, and an unbounded wait
     * inside a user-facing request is exactly what this repair path exists to
     * avoid.
     *
     * @param string $tableName Fully-qualified table name (with prefix).
     * @return bool
     */
    private function tableExistsOnDisk(string $tableName): bool {
        if ($tableName === '') {
            return false;
        }
        // @utf8-audit: opt-out - $tableName is a fully-qualified plugin table
        // name from doTableNameReplacements / $wpdb->prefix; never user input.
        // Bound, not spliced: the executor rewrites `{wp_...}` tokens over the
        // statement text before it binds query_params, so a name spliced into
        // the text would be rewritten along with the template.
        $result = $this->dbCore->queryAndGetResults(
            "SHOW TABLES LIKE %s",
            array('query_params' => array($tableName))
        );
        if (!isset($result['rows']) || !is_array($result['rows']) || !isset($result['rows'][0])) {
            return false;
        }
        $row = $result['rows'][0];
        $found = is_array($row) ? reset($row) : $row;
        return $found === $tableName;
    }

    /**
     * Verify that a CREATE TABLE actually materialized the named table on disk.
     * Returns true if the table exists, false (and logs a per-table error) if not.
     *
     * Distinguishes silently-failing CREATEs from generic SQL errors so the
     * debug log identifies which specific DDL didn't materialize. Common causes:
     * concurrent DROP from a parallel cron, SQL parse error swallowed by
     * queryAndGetResults, prefix drift between request and table_prefix in
     * wp-config, or missing CREATE TABLE privileges on the DB user.
     *
     * Takes a single associative array (rather than two positional strings)
     * so the fully-qualified table name and the original placeholder --
     * both plain strings -- cannot be silently transposed at the call site.
     *
     * @param array{tableName: string, placeholder: string} $context
     *   tableName: Fully-qualified table name (with prefix).
     *   placeholder: Original placeholder (e.g. "{wp_abj404_redirects}") for diagnostic context.
     * @return bool True if table exists post-CREATE, false otherwise.
     */
    private function verifyTableMaterialized(array $context): bool {
        $tableName = isset($context['tableName']) && is_string($context['tableName']) ? $context['tableName'] : '';
        $placeholder = isset($context['placeholder']) && is_string($context['placeholder']) ? $context['placeholder'] : '';
        if ($tableName === '') {
            return false;
        }
        // Shares tableExistsOnDisk()'s queryAndGetResults() probe (same pattern
        // as DatabaseUpgradeCollationDrift::correctCollations()) rather than a
        // raw $wpdb->get_var(), so this metadata probe carries the DAO's
        // query-timeout wrapper: a concurrent CREATE/ALTER/DROP racing this
        // freshly-run CREATE TABLE can hold a metadata lock that SHOW TABLES
        // waits on, and an unbounded wait here would block schema bootstrap
        // indefinitely instead of surfacing as a logged, recoverable error.
        if ($this->tableExistsOnDisk($tableName)) {
            return true;
        }
        $this->logger->errorMessage(
            "CREATE TABLE did not materialize '" . $tableName . "' "
            . "(placeholder " . $placeholder . "). "
            . "Table is still missing on disk after CREATE TABLE IF NOT EXISTS ran. "
            . "Likely causes: concurrent DROP from a parallel request, "
            . "SQL parse error suppressed by queryAndGetResults, "
            . "prefix mismatch between request and wp-config table_prefix, "
            . "or insufficient CREATE TABLE privileges on the DB user."
        );
        return false;
    }

    /** Send the charset-completed CREATE, or tie a refused CREATE to its table. */
    private function executePermanentCreate(string $ddlContent, string $tableName): ?string {
        $query = $this->applyPluginTableCharsetCollate($ddlContent);
        if ($query === null) {
            $this->logger->errorMessage("CREATE TABLE for '" . $tableName . "' was not sent: no charset and "
                . "collation pair exists to create it in (cause logged just above).");
            return null;
        }
        $this->dbCore->queryAndGetResults($query);
        return $query;
    }

    /**
     * Complete a CREATE TABLE statement with the plugin's charset and collation.
     *
     * Fills the {CHARSET} / {COLLATION} placeholders and, when the statement
     * names no table charset or collation of its own, appends the table default.
     * Both come from ONE pair, so a column and the table default never disagree.
     *
     * The pair keeps redirect matching case-insensitive (KD-476) and belongs
     * to one charset: utf8mb4 on capable engines or the connection charset
     * otherwise (KD-597). With no usable pair, this returns null so the caller
     * can refuse the CREATE and continue to the remaining tables (KD-643).
     *
     * @param string $createTableSql
     * @return string|null The statement to send, or null when there is nothing safe to send.
     */
    public function applyPluginTableCharsetCollate($createTableSql): ?string {
        global $wpdb;
        if (!is_string($createTableSql) || $createTableSql === '') {
            return null;
        }

        if (ABJ404_Solution_PluginTableCollationPolicy::engineLacksUtf8mb4($wpdb)) {
            $pair = $this->legacyEnginePluginTablePair();
        } else {
            // Prefer utf8mb4 on capable engines, regardless of site defaults,
            // in the collation the drift repair also converts to.
            $rawCollate = isset($wpdb->collate) && is_scalar($wpdb->collate) ? (string)$wpdb->collate : '';
            $pair = array(
                'charset' => 'utf8mb4',
                'collation' => ABJ404_Solution_PluginTableCollationPolicy::utf8mb4Collation($rawCollate),
            );
        }
        if ($pair === null) {
            return null;
        }
        $charset = $pair['charset'];
        $collate = $pair['collation'];

        $createTableSql = strtr($createTableSql, array('{CHARSET}' => $charset, '{COLLATION}' => $collate));
        // Already specified AS A TABLE OPTION? Then don't override.
        if (ABJ404_Solution_CreateTableOptionsParser::declaresTableCharsetOrCollation($createTableSql)) {
            return $createTableSql;
        }

        return rtrim(rtrim($createTableSql) . " DEFAULT CHARACTER SET {$charset} COLLATE {$collate}");
    }

    /**
     * The charset and collation for the plugin's tables on an engine without utf8mb4, as one pair.
     *
     * The create path and the collation-drift repair both ask here, so a table is never created in one
     * pair and then converted to another. The server's own default collation for the connection's charset
     * is read only when the site's DB_COLLATE cannot be used (empty, case-sensitive or of another
     * charset), so a site that names a good collation costs no query.
     *
     * @return array{charset: string, collation: string}|null Null when no case-insensitive pair exists (logged).
     */
    public function legacyEnginePluginTablePair(): ?array {
        global $wpdb;
        $rawCharset = isset($wpdb->charset) && is_scalar($wpdb->charset) ? (string)$wpdb->charset : '';
        $rawCollate = isset($wpdb->collate) && is_scalar($wpdb->collate) ? (string)$wpdb->collate : '';
        $catalog = new ABJ404_Solution_CharacterSetCatalog(array($this->dbCore, 'queryAndGetResults'));
        $serverDefault = null;
        $pair = ABJ404_Solution_PluginTableCollationPolicy::connectionCharsetPair(
            $rawCharset,
            $rawCollate,
            static function (string $charset) use ($catalog, &$serverDefault): string {
                $serverDefault = $catalog->defaultCollation($charset);
                return $serverDefault;
            }
        );
        if ($pair === null) {
            $version = is_object($wpdb) && method_exists($wpdb, 'db_server_info') ? $wpdb->db_server_info() : '';
            if ((!is_string($version) || trim($version) === '') && is_object($wpdb) && method_exists($wpdb, 'db_version')) {
                $version = $wpdb->db_version();
            }
            $version = is_string($version) ? sanitize_text_field($version) : '';
            $error = new UnexpectedValueException(
                "No case-insensitive charset and collation pair exists for database engine version "
                . ($version !== '' ? $version : 'unknown') . ", so the "
                . "plugin tables are neither created nor repaired. Connection charset: '"
                . ABJ404_Solution_DatabaseCollationHelper::sanitizeCollationName($rawCharset)
                . "', site collation (DB_COLLATE): '"
                . ABJ404_Solution_DatabaseCollationHelper::sanitizeCollationName($rawCollate)
                . "', the server's default collation for that charset: '"
                . ABJ404_Solution_DatabaseCollationHelper::sanitizeCollationName($serverDefault)
                . "' (empty means the server catalog did not answer)."
            );
            $this->logger->errorMessage($error->getMessage(), $error);
        }
        return $pair;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseTableDdlExecutor::class);
}
