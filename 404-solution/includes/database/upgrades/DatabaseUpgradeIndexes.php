<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Index verification and repair for ABJ404_Solution_DatabaseUpgradesEtc: for
 * every create*Table.sql, bring the live table's indexes into agreement with
 * the shipped definition -- adding what is missing, and rebuilding what exists
 * under the right name with the wrong definition.
 *
 * What is missing or drifted, and in what order to repair it, is decided
 * read-only by {@see ABJ404_Solution_IndexRepairPlanner}; the DDL is issued
 * by {@see ABJ404_Solution_TableIndexWriter}. This class owns what neither
 * does: the data an index needs before it can be built, the cooldown and the
 * once-a-month rebuild marker, and the order of the steps.
 *
 * Extracted from DatabaseUpgradesEtc.php in 4.1.12. The eager targeted
 * column-add helpers it also carried for a while now live with the components
 * that own those columns' backfills: canonical_url on
 * {@see ABJ404_Solution_DatabaseUpgradeCanonicalUrlBackfill}, the Step 3a
 * denorm columns on {@see ABJ404_Solution_DatabaseUpgradeRedirectsDenormBackfill}.
 */
class ABJ404_Solution_DatabaseUpgradeIndexes extends ABJ404_Solution_DatabaseUpgradeComponent {

    /** Transient name prefix for the per-index rebuild-attempt marker. */
    private const REBUILD_GUARD_PREFIX = 'abj404_index_rebuilt_';

    /** How long a rebuild attempt suppresses a repeat of the same rebuild. */
    private const REBUILD_GUARD_SECONDS = 30 * 24 * 60 * 60;

    /** @return void */
    function createIndexes() {
	foreach ($this->upgrades()->bootstrapUpgrade()->discoverPermanentDDLFiles() as $ddlEntry) {
		$tableName = $this->dbCore->doTableNameReplacements($ddlEntry['placeholder']);
		$query = $this->dbCore->doTableNameReplacements($ddlEntry['ddlContent']);
		$this->verifyIndexes($tableName, $query);
	}
    }

    /**
     * Whether the shipped definitions still want an index this install lacks,
     * answered from the index metadata alone: it writes nothing and rebuilds
     * nothing, so a foreground request may ask it where it may not build.
     *
     * Counts exactly what createIndexes() would act on: an index missing under
     * its name, or one proven drifted whose rebuild is neither cooling down nor
     * already attempted this month. An index whose columns the table does not
     * carry yet, and an index the engine reports in a form this version cannot
     * compare, are not work this pass could do and are not counted, so a
     * repair queued on this answer always has something it can finish.
     *
     * @return bool
     */
    function hasPendingIndexWork(): bool {
        foreach ($this->upgrades()->bootstrapUpgrade()->discoverPermanentDDLFiles() as $ddlEntry) {
            $tableName = $this->dbCore->doTableNameReplacements($ddlEntry['placeholder']);
            $plan = $this->planner()->plan($tableName, $this->dbCore->doTableNameReplacements($ddlEntry['ddlContent']));
            if ($plan === null) {
                continue;
            }
            foreach ($plan['missing'] as $indexName) {
                $spec = $plan['goal'][$indexName] ?? null;
                if (!empty($spec) && ABJ404_Solution_IndexDefinitionComparator::missingIndexColumns($spec, $plan['columns']) === array()) {
                    return true;
                }
            }
            foreach ($plan['drifted'] as $indexName) {
                $spec = $plan['goal'][$indexName] ?? null;
                if (!empty($spec) && ABJ404_Solution_IndexDefinitionComparator::missingIndexColumns($spec, $plan['columns']) === array()
                        && !$this->rebuildIsBlocked($tableName, $spec)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param string $tableName
     * @param string $createTableStatementGoal
     * @return void
     */
    function verifyIndexes($tableName, $createTableStatementGoal) {
        $plan = $this->planner()->plan($tableName, $createTableStatementGoal);
        if ($plan === null) {
            return;
        }
        $goalSpecsByName = $plan['goal'];

        if (count($plan['missing']) > 0) {
            $this->logger->infoMessage($this->getUpgradeRuntimeId() . ": On {$tableName} I'm adding missing indexes: " . implode(', ', $plan['missing']));
        }

        $missingSpecs = array();
        foreach ($plan['missing'] as $indexName) {
            $spec = $goalSpecsByName[$indexName] ?? null;
            if (empty($spec) || !$this->indexColumnsAllExist($tableName, $spec, $plan['columns'])) {
                continue;
            }
            $this->prepareDataForUniqueIndex($tableName, $spec);
            $missingSpecs[] = $spec;
        }

        $driftedSpecs = array();
        foreach ($plan['drifted'] as $indexName) {
            $spec = $goalSpecsByName[$indexName] ?? null;
            if (empty($spec) || !$this->indexColumnsAllExist($tableName, $spec, $plan['columns'])) {
                continue;
            }
            $driftedSpecs[] = $spec;
        }
        $this->repairIndexBatch($tableName, $missingSpecs, $driftedSpecs, $plan['live']);
    }

	    /**
	     * Repair missing and drifted indexes together so a cold upgrade scans the table once.
	     *
	     * DROP and ADD go in a single ALTER so the index is never absent between
	     * two statements, and so the engine makes one pass over the table
	     * instead of two. The online-DDL hints are tried first and fall back to
	     * a plain ALTER exactly as the missing-index add does.
	     *
	     * Two guards keep this from ever becoming a recurring cost on a large
	     * table:
	     *
	     *  - the non-essential-write cooldown, so a host that is already out of
	     *    disk or in read-only is not handed a table rewrite; and
	     *  - a per-(table, index, goal) marker written BEFORE the attempt and
	     *    cleared only once the engine confirms it now reports what we asked
	     *    for. An engine that describes an index differently from the way we
	     *    wrote it (or an ALTER that dies partway) therefore costs one
	     *    rebuild per month, not one per upgrade tick. Changing the DDL
	     *    changes the goal signature, which re-arms the repair.
	     *
	     * @param string $tableName
     * @param list<array{name: string, columns: string, unique: bool}> $missingSpecs
     * @param list<array{name: string, columns: string, unique: bool}> $driftedSpecs
	     * @param array<string, array{columns: array<int, array{column: string, prefix: int|null}>, unique: bool}> $liveDefinitions
	     * @return void
	     */
	    private function repairIndexBatch($tableName, array $missingSpecs, array $driftedSpecs, array $liveDefinitions): void {
	        $pending = array();
	        foreach ($missingSpecs as $spec) {
	            // Shipped missing specs carry no replacement intent. Only the
	            // proven drift branch below adds that destructive instruction.
	            $pending[] = $spec;
	        }

	        $guards = array();
	        $signatures = array();
	        $driftedPending = array();
	        foreach ($driftedSpecs as $spec) {
	            if ($this->dbCore->noticeState()->shouldSkipNonEssentialDbWrites()) {
	                $this->logger->debugMessage("Deferring the rebuild of {$spec['name']} on {$tableName} " .
	                    "until the database write cooldown ends.");
	                continue;
	            }
	            $goalSignature = ABJ404_Solution_IndexDefinitionComparator::signatureOfDdlSpec($spec);
	            if ($goalSignature === null) {
	                // verifyIndexes() already refuses an unreadable goal, so this is
	                // the belt to that braces: a rebuild whose target definition
	                // nobody could read has no target, and there is no version of
	                // "drop the real index first" that is safe without one.
	                continue;
	            }
	            $guardName = $this->rebuildGuardName($tableName, $spec, $goalSignature);
	            if (ABJ404_Solution_ExpiringKeyStore::get($guardName) !== null) {
	                continue;
	            }
	            ABJ404_Solution_ExpiringKeyStore::set($guardName, 1, self::REBUILD_GUARD_SECONDS);

	            $this->logger->infoMessage($this->getUpgradeRuntimeId() . ": On {$tableName} I'm rebuilding " .
	                "{$spec['name']}: the table has (" .
	                ABJ404_Solution_TableIndexDefinitions::describeColumns($liveDefinitions[strtolower($spec['name'])]) .
	                ") but the schema defines " . trim((string)$spec['columns']) . ".");

	            $this->prepareDataForUniqueIndex($tableName, $spec);
	            $spec['replace_existing'] = true;
	            $pending[] = $spec;
	            $driftedPending[] = $spec;
	            $guards[$spec['name']] = $guardName;
	            $signatures[$spec['name']] = $goalSignature;
	        }
	        if (empty($pending)) {
	            return;
	        }
	        // The one batch carries per-index replacement intent: missing members
	        // are ADD-only while only proven drifted members are DROP+ADD.
	        $this->indexWriter()->addIndexes($tableName, $pending);

	        if (empty($driftedPending)) {
	            return;
	        }
	        $after = (new ABJ404_Solution_TableIndexDefinitions($this->dbCore))->readLive($tableName);
	        foreach ($driftedPending as $spec) {
	            $rebuilt = is_array($after) ? ($after[strtolower((string)$spec['name'])] ?? null) : null;
	            if (is_array($rebuilt)
	                    && ABJ404_Solution_IndexDefinitionComparator::signatureOfLiveDefinition($rebuilt) === $signatures[$spec['name']]) {
	                ABJ404_Solution_ExpiringKeyStore::delete($guards[$spec['name']]);
	                continue;
	            }
	            $this->logger->warn("After rebuilding {$spec['name']} on {$tableName} the server still describes it " .
	                "differently from " . trim((string)$spec['columns']) . ". Treating that as a difference in how this " .
	                "server reports indexes rather than as schema drift, and not rebuilding it again.");
	        }
	    }

	    /**
	     * Whether every column an index spec names exists on the table. Applies
	     * to the rebuild path as much as the add path: dropping a drifted index
	     * whose replacement cannot be created would leave the table with neither.
	     *
	     * @param string $tableName
	     * @param array{name: string, columns: string, unique: bool} $spec
	     * @param array<int, string> $existingColumns
	     * @return bool
	     */
    private function indexColumnsAllExist($tableName, array $spec, array $existingColumns): bool {
        $missingCols = ABJ404_Solution_IndexDefinitionComparator::missingIndexColumns($spec, $existingColumns);
        if (empty($missingCols)) {
            return true;
        }
        $this->logger->warn("Skipping index {$spec['name']} on {$tableName}: " .
            "column(s) " . implode(', ', $missingCols) . " do not exist in the table.");
        return false;
    }

    /**
     * The per-(table, index, goal) marker that keeps one rebuild attempt per
     * month. Changing the shipped DDL changes the goal signature, which re-arms it.
     *
     * @param array{name: string, columns: string, unique: bool} $spec
     */
    private function rebuildGuardName(string $tableName, array $spec, string $goalSignature): string {
        return self::REBUILD_GUARD_PREFIX . md5(strtolower($tableName) . '|' .
            strtolower((string)$spec['name']) . '|' . $goalSignature);
    }

    /**
     * Whether repairIndexBatch() would decline to rebuild this drifted index
     * right now: the host is in its non-essential-write cooldown, the shipped
     * goal could not be read, or this exact rebuild was already attempted.
     *
     * @param array{name: string, columns: string, unique: bool} $spec
     */
    private function rebuildIsBlocked(string $tableName, array $spec): bool {
        if ($this->dbCore->noticeState()->shouldSkipNonEssentialDbWrites()) {
            return true;
        }
        $goalSignature = ABJ404_Solution_IndexDefinitionComparator::signatureOfDdlSpec($spec);
        if ($goalSignature === null) {
            return true;
        }
        return ABJ404_Solution_ExpiringKeyStore::get($this->rebuildGuardName($tableName, $spec, $goalSignature)) !== null;
    }

	    /**
	     * Adding (or rebuilding) a UNIQUE index fails if the table already holds
	     * duplicate rows, which is exactly the state a missing unique index
	     * allows. The two tables that can be in that state each have their own
	     * answer: the spelling cache is emptied (emptying a cache costs nothing),
	     * and the lookup table's duplicate logins are folded into their oldest row
	     * with every log row kept attributed (the sweep is bounded and stops on its
	     * time budget, so running it here, on every tick that finds the key
	     * missing, is also what finishes a sweep the upgrade left unfinished).
	     *
	     * @param string $tableName
	     * @param array{name: string, columns: string, unique: bool} $spec
	     * @return void
	     */
	    private function prepareDataForUniqueIndex($tableName, array $spec): void {
	        if (empty($spec['unique'])) {
	            return;
	        }
	        $spellingCacheTableName = $this->dbCore->doTableNameReplacements('{wp_abj404_spelling_cache}');
	        $lookupTableName = $this->dbCore->doTableNameReplacements('{wp_abj404_lookup}');
	        if (strtolower($tableName) == $spellingCacheTableName) {
	            $error = $this->contentRepo->deleteSpellingCache();
	            if ($error !== '') {
	                $this->logger->warn("Could not empty the spelling cache before adding a unique index to {$tableName}; "
	                    . "the index may fail on duplicate keys: " . $error);
	            }
	        } else if (strtolower($tableName) == $lookupTableName) {
	            $this->logsRepo->correctDuplicateLookupValues();
	        }
	    }

	    /**
	     * @param string $logsTable
	     * @param string|null $createSqlOverride
	     * @return void
	     */
	    public function ensureLogsCompositeIndex($logsTable, $createSqlOverride = null) {
	        $indexName = 'idx_requested_url_timestamp';
	        $createSql = is_string($createSqlOverride) ? $createSqlOverride : ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../../sql/createLogTable.sql");
	        $specsByName = ABJ404_Solution_CreateTableIndexParser::fromCreateTableSql($createSql);
	        $spec = $specsByName[$indexName] ?? null;
	        if (empty($spec)) {
	            $this->logger->errorMessage("Failed to add {$indexName} to {$logsTable}: index definition not found in createLogTable.sql");
	            return;
	        }
	        if (ABJ404_Solution_IndexDefinitionComparator::signatureOfDdlSpec($spec) === null) {
	            $this->logger->errorMessage("Failed to add {$indexName} to {$logsTable}: its definition in " .
	                "createLogTable.sql did not parse into a column list.");
	            return;
	        }

	        // Same rule as verifyIndexes(): the NAME being present proves nothing.
	        // A logsv2 table whose requested_url column was ever dropped carries
	        // this composite narrowed to (timestamp) alone.
	        $definitions = new ABJ404_Solution_TableIndexDefinitions($this->dbCore);
	        $liveDefinitions = $definitions->readLive($logsTable);
	        if ($liveDefinitions === null) {
	            return;
	        }
	        $live = $liveDefinitions[strtolower($indexName)] ?? null;
	        if (is_array($live)
	                && !ABJ404_Solution_IndexDefinitionComparator::isDriftedFromDdlSpec($live, $spec)) {
	            // Present, and no difference from the DDL was established --
	            // either because it agrees, or because the engine described it in
	            // a form this version cannot compare. Both mean the same thing to
	            // a DROP INDEX + ADD INDEX on logsv2, which unlike the
	            // verifyIndexes() repair carries no once-per-month marker and
	            // would therefore re-run on every upgrade tick.
	            return;
	        }
	        // Preflight the columns on the emit path itself, the same gate
	        // verifyIndexes() applies to both of its loops. Established drift is
	        // not authorization to build: the comment above says this composite
	        // narrows when requested_url is dropped, and a table that lost the
	        // column presents exactly that way. Emitting anyway answers
	        // "Key column 'requested_url' doesn't exist in table" -- the line
	        // production reports carry -- and because the repair is a DROP and an
	        // ADD in one ALTER, an engine that applied it in halves would leave
	        // logsv2 with neither index. Probing here rather than beside the
	        // readLive() call keeps the read off the ticks that return early, and
	        // leaves no path to the builder that skips the check.
	        $existingColumns = $definitions->readColumnNames($logsTable);
	        if ($existingColumns === null) {
	            $this->logger->debugMessage("Skipping {$indexName} on {$logsTable}: its column metadata could not be read.");
	            return;
	        }
	        if (!$this->indexColumnsAllExist($logsTable, $spec, $existingColumns)) {
	            return;
	        }

	        // try_online_first is off because this repair has always been issued
	        // plainly: it is a DROP and an ADD in one statement over a table that
	        // is multi-GB on busy sites, and which algorithm an engine picks for
	        // that is not something to change while fixing how its answer is read.
	        $this->indexWriter()->addIndex($logsTable, $spec, array(
	            'replace_existing' => is_array($live),
	            'try_online_first' => false,
	        ));
	    }

    /** Drop secondary indexes before an engine or collation conversion. */
    public function deleteIndexes(string $tableName): void {
        $this->indexWriter()->dropNonPrimaryIndexes($tableName, $this->f);
    }

	    /**
	     * The engine-facing half of index repair: what statement this server
	     * takes, and what its answer means. Built per call from the two
	     * collaborators this component already holds, the same way it builds
	     * ABJ404_Solution_TableIndexDefinitions.
	     *
	     * @return ABJ404_Solution_TableIndexWriter
	     */
	    private function indexWriter(): ABJ404_Solution_TableIndexWriter {
	        return new ABJ404_Solution_TableIndexWriter($this->dbCore, $this->logger);
	    }

    /**
     * The read-only half of index repair: what is missing or drifted on a
     * table, in the order to repair it. Built per call, like the writer.
     *
     * @return ABJ404_Solution_IndexRepairPlanner
     */
    private function planner(): ABJ404_Solution_IndexRepairPlanner {
        return new ABJ404_Solution_IndexRepairPlanner($this->dbCore, $this->logger);
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseUpgradeIndexes::class);
}
