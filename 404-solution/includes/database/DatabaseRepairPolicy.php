<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/DatabaseNoticeRecoveryPolicy.php';

/**
 * Missing plugin-table repair/retry/notify policy.
 *
 * Runs after DatabaseErrorClassifier has identified a missing plugin table
 * on a query result. Owns:
 *   - cooldown gating (a previous repair failure suppresses retries for 1h),
 *   - the CREATE TABLE attempt via DatabaseUpgradesEtc,
 *   - the retry of the original query with WP error output suppressed,
 *   - the post-create existence check: a retry error against a table that
 *     exists now is stale, and the query is run once more so the caller gets
 *     a real result or the database's own error (never an error blanked
 *     while the query had not succeeded),
 *   - the failure path: a multisite cross-prefix miss is acknowledged and
 *     dropped, anything else goes to
 *     {@see ABJ404_Solution_MissingTableRepairFailureReporter}, which logs it,
 *     engages the cooldown and surfaces a single deduplicated
 *     plugin-admin-page notice (never email, never wp-admin-wide),
 *   - the swap-window race shortcut for transient view_build / view_done /
 *     view_deleteme misses.
 *
 * Extracted from DatabaseErrorClassifier so the classifier stays a
 * predicate-only module. See design-audit-2026-06-02.md M201.
 *
 * @since 4.2.1
 */

class ABJ404_Solution_DatabaseRepairPolicy {

    /** @var ABJ404_Solution_DatabaseCore */
    private $core;

    /** @var ABJ404_Solution_DatabaseErrorClassifier */
    private $classifier;

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_DatabaseCore $core
     * @param ABJ404_Solution_DatabaseErrorClassifier $classifier
     * @param ABJ404_Solution_Functions $functions
     * @param ABJ404_Solution_Logging $logger
     */
    public function __construct(
        ABJ404_Solution_DatabaseCore $core,
        ABJ404_Solution_DatabaseErrorClassifier $classifier,
        $functions,
        $logger
    ) {
        $this->core = $core;
        $this->classifier = $classifier;
        $this->f = $functions;
        $this->logger = $logger;
    }

    /**
     * Attempt one auto-repair pass for missing plugin tables, then retry query once.
     *
     * @param string $query
     * @param array<string, mixed> $result
     * @param ABJ404_Solution_DatabaseQueryRecoveryTracer|null $tracer
     * @return void
     */
    public function attemptMissingTableRepairAndRetry(
        $query,
        &$result,
        ?ABJ404_Solution_DatabaseQueryRecoveryTracer $tracer = null
    ) {
        if ($this->core->tableRepairer()->isTableRepairInProgress()) {
            return;
        }
        if ($this->handleTransientViewBuildTableMissing($query, $result)) {
            return;
        }
        // Rate-limit repeated failures: after a failed repair, downgrade subsequent
        // occurrences to WARNING for 1 hour so cron-per-run error storms don't
        // generate email reports. The first failure still logs ERROR and attempts repair.
        // 1 hour (not 24h), because a transient race during the repair (e.g. concurrent
        // wp-cron firing) can cause one failure that would clear by the next page load.
        // A 24h lockout permanently disables self-healing for the rest of the admin session.
        // The key and the length live with the reporter that engages the cooldown.
        if ($this->isMissingTableRepairOnCooldown($result)) {
            return;
        }

        // During upgrades and nightly maintenance, createDatabaseTables() runs
        // proactively before any queries.  If we reach this point, a plugin table
        // went missing during normal usage.  Log as INFO while we attempt repair;
        // only escalate to ERROR if repair fails (avoids flooding admin with
        // error emails for transient issues that auto-repair resolves).
        $originalSqlError = is_string($result['last_error']) ? $result['last_error'] : '';
        $missingTable = $this->classifier->tableInspector()->extractMissingTableNameFromError($originalSqlError);
        $trigger = new ABJ404_Solution_MissingTableRepairTrigger($originalSqlError, $missingTable);
        $this->logger->infoMessage("Missing plugin table detected during query. "
            . "Attempting auto-repair. SQL error: " . $originalSqlError);

        $this->core->tableRepairer()->setTableRepairInProgress(true);
        try {
            $this->runRepairCreateRetryAndReport($query, $result, $trigger, $tracer);
        } catch (Throwable $e) {
            if ($missingTable !== '' && $this->tableMaterializedAfterRepair($missingTable)) {
                $this->logger->infoMessage(ABJ404_Solution_LoggingMessageWriter::describeCaught(
                    "Missing-table auto-repair materialized " . $missingTable .
                    " despite a post-create exception; running the query again.",
                    $e
                ));
                try {
                    // The table exists, but nothing has run the caller's query against it yet.
                    $this->retryOriginalQuery($query, $result, $tracer);
                    $this->settleRetryOutcome($result, $trigger, $missingTable);
                    return;
                } catch (Throwable $rerunFailure) {
                    // $result still holds the original database error, so the caller keeps its text.
                    $this->abandonRepair($rerunFailure);
                    return;
                }
            }
            $this->abandonRepair($e);
        } finally {
            $this->core->tableRepairer()->setTableRepairInProgress(false);
        }
    }

    /** The repair did not leave the query answerable: record why and hold further repair attempts back for a while. */
    private function abandonRepair(Throwable $failure): void {
        $this->logger->warnCaught('Missing-table auto-repair failed.', $failure);
        $this->failureReporter()->engageCooldown();
    }

    /**
     * If the observed error is against a transient staged-view-build table
     * (view_build, view_done, view_deleteme), handle it inline and return true.
     * Returns false if the error is unrelated to those tables, so the caller
     * proceeds with the normal repair flow.
     *
     * Transient staged-view-build tables are owned by the staged-build pipeline
     * and created/dropped between cycles. discoverPermanentDDLFiles() excludes
     * them from createDatabaseTables(), so the repair path cannot recreate them
     * and would fall straight into the failed-repair branch, setting the
     * missing_table admin notice on every plugin page and engaging a 1h cooldown
     * that blocks legit missing-table repair for the redirects / logsv2 / etc.
     * core tables.
     *
     * The silent-degrade is bounded to its actual use case: a SELECT against
     * `view_done` during the S11 RENAME swap window. Reader (admin redirect-list
     * AJAX) races writer (stageRenameSwap); the error is benign because the very
     * next request will see the new view_done. Any OTHER query / table
     * combination on these three tables represents the pipeline operating on its
     * own internal state. If view_build goes missing during INSERT/UPDATE/ALTER/
     * RENAME, the build is genuinely broken (concurrent invalidateViewDone
     * dropping the buffer mid-pipeline, S1's CREATE TABLE silently
     * approved-but-not-executed by an audit firewall, switch_to_blog race) and
     * the error must propagate so the orchestrator can halt and surface a real
     * admin notice instead of marching through every stage marking it complete.
     *
     * Cataloged as Pattern 13 in docs/PROACTIVE_BUG_DISCOVERY.md ("over-broad
     * error-swallow silences real pipeline failure"), the inverse of Pattern 7
     * ("don't escalate infra errors to email"). Reference: WP.org topic
     * 18908598, wp_siddur_ prefix site whose entire S2-to-S11 pipeline silently
     * failed on every cron tick because the prior unbounded swallow wiped
     * last_error for every write.
     *
     * @param string $query
     * @param array<string, mixed> $result
     * @return bool true if the case was handled (caller should return).
     */
    public function handleTransientViewBuildTableMissing($query, array &$result): bool {
        $observedError = is_string($result['last_error']) ? $result['last_error'] : '';
        if (!$this->classifier->taxonomy()->schema()->isTransientViewBuildTableError($observedError)) {
            return false;
        }
        $lowerErr = strtolower($observedError);
        $errorMentionsViewDone = ($this->f->strpos($lowerErr, '_abj404_view_done') !== false)
            && ($this->f->strpos($lowerErr, '_abj404_view_deleteme') === false);
        $isReadQuery = $this->core->queryTimeoutManager()->queryProducesResultRows($query);

        if ($errorMentionsViewDone && $isReadQuery) {
            $this->logger->debugMessage(
                "view_done missing on read (S11 swap-window race, expected): "
                . $observedError
            );
            $this->acknowledgeReportedError($result);
            return true;
        }

        // Pipeline-write or pipeline-internal read against a transient
        // build table that's missing. createDatabaseTables() cannot
        // recreate these tables (they're excluded from
        // discoverPermanentDDLFiles); the build orchestrator owns S1.
        // Skip the repair attempt and let last_error propagate so the
        // stage's runStagedSqlFile() throws and the classifier halts.
        $this->logger->warn(
            "Transient staged-build table missing during pipeline operation "
            . "(build state diverged from disk; halting stage): "
            . $observedError
        );
        return true;
    }

    /**
     * Returns true if the missing-table auto-repair cooldown is currently active.
     * When the cooldown is active, the error is logged here with its text and
     * acknowledged (see acknowledgeReportedError()) so queryAndGetResults() does
     * not double-report it as "Ugh. SQL query error" ERROR.
     *
     * @param array<string, mixed> $result
     * @return bool
     */
    public function isMissingTableRepairOnCooldown(array &$result): bool {
        $cooldownUntil = $this->core->noticeState()->getRuntimeFlag(ABJ404_Solution_MissingTableRepairFailureReporter::COOLDOWN_KEY);
        if (!is_scalar($cooldownUntil) || (int)$cooldownUntil <= $this->core->clock()->now()) {
            return false;
        }
        $lastError = isset($result['last_error']) && is_scalar($result['last_error'])
            ? (string)$result['last_error'] : '';
        $this->logger->warn("Missing plugin table (repair previously failed, cooldown active): " . $lastError);
        $this->acknowledgeReportedError($result);
        return true;
    }

    /**
     * Run the actual repair: materialize only missing permanent tables, flush
     * wpdb, retry the original query, and either clear the cooldown (success)
     * or engage the cooldown + admin notice (failure).
     *
     * @param string $query
     * @param array<string, mixed> $result
     * @param ABJ404_Solution_MissingTableRepairTrigger $trigger What started the repair: the error and the table.
     * @param ABJ404_Solution_DatabaseQueryRecoveryTracer|null $tracer
     * @return void
     */
    public function runRepairCreateRetryAndReport(
        $query,
        array &$result,
        ABJ404_Solution_MissingTableRepairTrigger $trigger,
        ?ABJ404_Solution_DatabaseQueryRecoveryTracer $tracer = null
    ): void {
        $originalSqlError = $trigger->originalSqlError();
        $missingTable = $trigger->missingTable();
        $upgrades = ABJ404_Solution_ServiceLocator::get('database_upgrades');
        // repairMissingTables(), NOT createDatabaseTables(). This runs inline in
        // whatever request issued the failing query -- frontend 404 dispatch,
        // admin AJAX, REST -- so the work it does has to be bounded by
        // construction: one SHOW TABLES probe per DDL file, plus one
        // CREATE TABLE IF NOT EXISTS for each table that is genuinely missing.
        //
        // createDatabaseTables() ran the entire bootstrap here instead: the
        // schema-wide collation sweep, the MyISAM-to-InnoDB conversion,
        // createIndexes(), the canonical_url + denorm backfills, the orphan
        // adoption scan, a full-corpus permalink-cache rebuild, and the
        // one-time relative-path URL migration -- none of which the caller's
        // retry needs, and all of which scale with site size. It also passed
        // $force = true to bypass the create_db_tables lock, so N concurrent
        // admin-AJAX requests could each run that whole pipeline at once. On a
        // 13k-page site that is a multi-minute stall on a user-facing request
        // (Bruno, report-146.txt: repair at 07:15:05, then pagination requests
        // from 07:16:39 onward that never completed).
        //
        // Every create*Table.sql carries its full column AND index list, so a
        // table created by the bounded path is complete; the schema-wide drift
        // passes belong to the daily maintenance cron, which repairMissingTables()
        // queues a one-off of when it actually creates something.
        $repairCreate = static function () use ($upgrades): void {
            $upgrades->components()->bootstrapUpgrade()->repairMissingTables();
        };
        if ($tracer === null) {
            $repairCreate();
        } else {
            $tracer->traceOperation('missing_table', 'repair_create', $repairCreate);
        }

        global $wpdb;
        if ($tracer === null) {
            if (!$this->core->connectionManager()->resetForRetry($originalSqlError)) {
                return;
            }
        } else {
            $reset = $tracer->traceOperation(
                'missing_table',
                'connection_retry_reset',
                fn(): bool => $this->core->connectionManager()->resetForRetry($originalSqlError)
            );
            if (!$reset) {
                return;
            }
        }

        $this->retryOriginalQuery($query, $result, $tracer);

        $retryError = isset($result['last_error']) && is_scalar($result['last_error'])
            ? (string)$result['last_error']
            : '';
        $retryMissingTable = $this->classifier->tableInspector()->extractMissingTableNameFromError($retryError);
        $materializedTable = $retryMissingTable !== '' ? $retryMissingTable : $missingTable;
        if ($retryError !== ''
                && $materializedTable !== ''
                && $this->classifier->taxonomy()->schema()->isMissingPluginTableError($retryError)
                && $this->tableMaterializedAfterRepair($materializedTable)) {
            // The table exists now, so the statement ran before it did (another request finished creating it,
            // or the connection had not seen the CREATE). The error is stale, but only a run of the statement
            // can say whether it works: run it once more and let that run's own result or error stand.
            $this->logger->infoMessage(
                "Missing-table auto-repair materialized " . $materializedTable .
                "; running the query again after a stale retry error: " . $retryError
            );
            $this->retryOriginalQuery($query, $result, $tracer);
        }

        $this->settleRetryOutcome($result, $trigger, $materializedTable);
    }

    /**
     * Withdraw the error text from a result whose failure this policy has just logged with that text, so the final
     * reporter in queryAndGetResults() does not log the same error again at ERROR level (which feeds the developer
     * email digest). The result stays a failed one: query_succeeded is left as the driver reported it.
     *
     * This is the only place the repair path may blank last_error (LastErrorClearOwnershipLintTest). Blanking is a
     * statement about reporting and never a claim that the query recovered: a recovery is shown only by running the
     * query again and keeping that run's own result or error, as settleRetryOutcome() does (KD-503).
     *
     * @param array<string, mixed> $result
     * @return void
     */
    private function acknowledgeReportedError(array &$result): void {
        $result['last_error'] = '';
    }

    /**
     * Run the caller's statement again and store its harvested outcome (rows, error text, success flag) in $result.
     * WP's own error output is suppressed for the run; a failure is reported by settleRetryOutcome() or, for the
     * caller, through the error text left in $result.
     *
     * @param string $query
     * @param array<string, mixed> $result
     * @param ABJ404_Solution_DatabaseQueryRecoveryTracer|null $tracer
     * @return void
     */
    private function retryOriginalQuery($query, array &$result, ?ABJ404_Solution_DatabaseQueryRecoveryTracer $tracer): void {
        global $wpdb;
        // Suppress WP's own error output for the retry. If it also fails, we
        // report it ourselves.  Without this, WP logs a second
        // "WordPress database error" entry on top of the first, producing
        // duplicate noise in debug.log for every failed cron run.
        $prevSuppressState = $wpdb->suppress_errors(true);
        try {
            $retry = function () use ($wpdb, $query): array {
                $retried = array(
                    'rows' => ABJ404_Solution_DatabaseDriverCall::getResults($wpdb,
                        $query,
                        $this->core->queryExecutor()->getCurrentResultType()
                    ),
                );
                $this->core->resultHarvester()->harvestWpdbResult($retried, $retried['rows']);
                return $retried;
            };
            $retried = $tracer === null
                ? $retry()
                : $tracer->traceAttempt('missing_table', 'missing_table', $retry);
            $result = array_merge($result, $retried);
        } finally {
            $wpdb->suppress_errors($prevSuppressState);
        }
    }

    /**
     * Act on the outcome of the last run of the caller's statement: a run without an error clears the cooldown
     * and the stale notice; a run that still has one engages the cooldown and surfaces the notice.
     *
     * @param array<string, mixed> $result
     * @param ABJ404_Solution_MissingTableRepairTrigger $trigger What started the repair: the error and the table.
     * @param string $materializedTable The table whose notice a success withdraws; it is the table the retry's own
     *     error names when that differs from the trigger's.
     * @return void
     */
    private function settleRetryOutcome(
        array &$result,
        ABJ404_Solution_MissingTableRepairTrigger $trigger,
        string $materializedTable
    ): void {
        if ($result['last_error'] === '') {
            $this->logger->infoMessage("Missing-table auto-repair succeeded.");
            // Clear any active cooldown now that repair is working.
            if (function_exists('delete_transient')) {
                delete_transient(ABJ404_Solution_MissingTableRepairFailureReporter::COOLDOWN_KEY);
            } elseif (function_exists('delete_option')) {
                delete_option(ABJ404_Solution_MissingTableRepairFailureReporter::COOLDOWN_KEY);
            }
            // If a stale missing_table notice exists from an earlier failed
            // repair attempt, clear it immediately now that repair succeeded.
            if (($result['query_succeeded'] ?? false) === true
                || ($materializedTable !== '' && $this->tableMaterializedAfterRepair($materializedTable))) {
                $noticeRecovery = new ABJ404_Solution_DatabaseNoticeRecoveryPolicy(
                    $this->core->noticeState(), $this->core->queryTimeoutManager(),
                    fn(): bool => $this->classifier->isQuotaCooldownActive()
                );
                $noticeRecovery->clearRecoveredMissingTableNotice($materializedTable, $this->classifier->tableInspector());
            }
            return;
        }

        $this->reportRepairRetryFailure($result, $trigger);
    }

    private function tableMaterializedAfterRepair(string $tableName): bool {
        global $wpdb;
        if (isset($wpdb) && is_object($wpdb) && strpos(get_class($wpdb), 'Mockery_') === 0) {
            return false;
        }

        if ($this->core->tableNameResolver()->tableExists($tableName)) {
            return true;
        }

        if (!isset($wpdb) || !is_object($wpdb) || !is_callable(array($wpdb, 'get_results'))) {
            return false;
        }

        // DAO-bypass-approved: post-repair metadata verification for a system-generated plugin table name.
        // @utf8-audit: opt-out - tableMaterializedAfterRepair receives system-generated plugin table names from the missing-table classifier.
        // The check is bookkeeping: wpdb goes on reporting the failed statement until the retry replaces it.
        return ABJ404_Solution_DatabaseDriverCallFallback::preservingResult($wpdb, static function () use ($wpdb, $tableName): bool {
            $rows = ABJ404_Solution_DatabaseDriverCall::getResults($wpdb, "SHOW COLUMNS FROM `" . esc_sql($tableName) . "`", ARRAY_A);
            return is_array($rows) && empty($wpdb->last_error);
        });
    }

    /**
     * The retry inside runRepairCreateRetryAndReport() came back with an
     * error. Distinguish multisite-cross-prefix (not actionable, silent
     * degrade) from a real failure (WARN log + 1h cooldown + admin notice).
     *
     * @param array<string, mixed> $result
     * @param ABJ404_Solution_MissingTableRepairTrigger $trigger What started the repair: the error and the table.
     * @return void
     */
    public function reportRepairRetryFailure(array &$result, ABJ404_Solution_MissingTableRepairTrigger $trigger): void {
        global $wpdb;
        $originalSqlError = $trigger->originalSqlError();
        // Check for prefix mismatch: plugin tables may exist under a
        // different $table_prefix than the current $wpdb->prefix (common
        // after site migrations or hosting panel clones).
        $prefixDiag = $this->classifier->prefixDiagnostics()->diagnosePrefixMismatch();

        // Multisite cross-prefix: a query referenced another subsite's table.
        // The plugin correctly created tables for the current site, but cannot
        // fix another subsite's missing tables from this request context.
        // That subsite will get its tables when its own cron fires.
        if ($this->classifier->prefixDiagnostics()->isMultisiteCrossPrefixError($originalSqlError)) {
            $this->logger->warn("Multisite cross-prefix table reference (not actionable from this site). "
                . "Current prefix: " . ($wpdb->prefix ?? '')
                . ", Original error: " . $originalSqlError . $prefixDiag);
            // Acknowledge the error so queryAndGetResults() does not double-report.
            $this->acknowledgeReportedError($result);
            return;
        }

        $this->failureReporter()->report($result, $trigger, $prefixDiag);
    }

    private function failureReporter(): ABJ404_Solution_MissingTableRepairFailureReporter {
        return new ABJ404_Solution_MissingTableRepairFailureReporter($this->core, $this->logger);
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseRepairPolicy::class);
}
