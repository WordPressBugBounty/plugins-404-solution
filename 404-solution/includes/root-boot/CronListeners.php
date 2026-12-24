<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Secondary cron-action listeners for the plugin.
 *
 * Each function is a WP-Cron action callback that lazily loads Loader.php and
 * dispatches to the relevant service: log canonical-URL backfill, permalink
 * cache rebuild, n-gram cache rebuild, multisite network activation/upgrade
 * batches, the email digest, and the Google Search Console fetch/refresh.
 *
 * The add_action() registrations for ALL cron actions stay in 404-solution.php
 * so the entry-point self-heal audit discovers them; this file only defines the
 * callbacks. Each lazily loads Loader.php via ABJ404_FILE so the autoloader can
 * resolve the plugin classes they dispatch to.
 */
// allow-no-test-found: boot-time WP-Cron action callbacks wired via add_action in 404-solution.php; no same-named unit file. The cron listener dispatch and wiring are exercised in FeedbackTransportCronListenerTest and CronListenerServiceWiringTest.

if (!function_exists('abj404_dailyMaintenanceCronJobListener')) {
/**
 * @param mixed $passId
 * @return void
 */
function abj404_dailyMaintenanceCronJobListener($passId = null) {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        $retentionService = ABJ404_Solution_ServiceLocator::get('redirects_retention_service');
        $retentionService->runScheduledMaintenance($passId);
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron maintenance failed', $e);
    }
}
}

if (!function_exists('abj404_updateLogsHitsTableListener')) {
/** @return void */
function abj404_updateLogsHitsTableListener() {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        $logsRepo = ABJ404_Solution_ServiceLocator::get('logs_repository');
        $logsRepo->createRedirectsForViewHitsTable();
        ABJ404_Solution_ServiceLocator::get('stats_rollup')->continueRefresh();
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron logs/hits refresh failed', $e);
    }
}
}

if (!function_exists('abj404_repairCollationsListener')) {
/** Run schema-wide plugin-table collation correction outside foreground requests, under the repair lock. @return void */
function abj404_repairCollationsListener(): void {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        (new ABJ404_Solution_QueuedCollationRepair(
            ABJ404_Solution_ServiceLocator::get('database_upgrades')->components()->collationDriftUpgrade()))->runScheduled();
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron collation repair failed', $e);
    }
}
}

if (!function_exists('abj404_adminTableRepairListener')) {
/** Run the deferred admin-table index and denorm repair. @return void */
function abj404_adminTableRepairListener(): void {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        ABJ404_Solution_ServiceLocator::get('database_upgrades')->components()->selfHealUpgrade()->repairAdminTables();
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron admin table repair failed', $e);
    }
}
}

if (!function_exists('abj404_legacySuggestionPageRecoveryListener')) {
/** Continue a bounded legacy-page batch using the site's current saved destination. @return void */
function abj404_legacySuggestionPageRecoveryListener(): void {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        (new ABJ404_Solution_LegacySuggestionPageRecovery())->continuePendingBatch(true);
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron legacy suggestion page recovery failed', $e);
    }
}
}

if (!function_exists('abj404_refreshStatusCountsListener')) {
/**
 * Recompute one status-count cache outside the foreground admin request.
 *
 * @param mixed $scope
 */
function abj404_refreshStatusCountsListener($scope): void {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        if (!is_string($scope)) {
            throw new \InvalidArgumentException('Status-count refresh scope must be a string.');
        }
        $viewReadService = ABJ404_Solution_ServiceLocator::get('view_read_service');
        $viewReadService->refreshStatusCounts($scope);
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron status-count refresh failed', $e);
    }
}
}

if (!function_exists('abj404_sendQueuedReportListener')) {
/**
 * Released-caller stand-in. A request that booted on 4.4.2 or older and reads these files during the update hands this
 * name to add_action('abj404_send_queued_report', ...). The current release sends queued reports through the shared
 * runtime, which that request does not run, so this does nothing. Delete with 4.4.x update support
 * (docs/adr/mixed-generation-update-boundary.md).
 *
 * @param mixed $uuid
 * @return null
 */
function abj404_sendQueuedReportListener($uuid = null) {
    return null;
}
}

if (!function_exists('abj404_logsv2CanonicalUrlBackfillListener')) {
/** Continue both canonical-url backlogs under one shared fifteen-second budget. @return void */
function abj404_logsv2CanonicalUrlBackfillListener(): void {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        $dbUpgrades = ABJ404_Solution_DatabaseUpgradesEtc::getInstance();
        $backfill = $dbUpgrades->components()->canonicalUrlBackfillUpgrade();
        // An in-flight plugin update can retain the previous component API.
        if (method_exists($backfill, 'continueCanonicalUrlBackfills')) {
            $backfill->continueCanonicalUrlBackfills();
        } else {
            $backfill->backfillLogsv2CanonicalUrl();
        }
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron canonical URL backfill continuation failed', $e);
    }
}
}
if (!function_exists('abj404_logsv2MinLogIdBackfillListener')) {
/** Continue the bounded min_log_id backfill after the foreground upgrade slice. @return void */
function abj404_logsv2MinLogIdBackfillListener(): void {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        ABJ404_Solution_DatabaseUpgradesEtc::getInstance()->components()
            ->addedColumnBackfillUpgrade()->runScheduledMinLogIdBackfill();
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron min_log_id backfill failed', $e);
    }
}
}
if (!function_exists('abj404_redirectsDenormReconcileResumeListener')) {
/**
 * Continue an existing nightly sweep under its normal per-invocation budget.
 * @param mixed $passId
 */
function abj404_redirectsDenormReconcileResumeListener($passId): void {
    if (!is_string($passId) || $passId === '') {
        return;
    }
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        ABJ404_Solution_DatabaseUpgradesEtc::getInstance()->components()
            ->dailyMaintenanceUpgrade()->resumeNightlyReconcilePass($passId);
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron nightly reconcile continuation failed', $e);
    }
}
}
if (!function_exists('abj404_redirectsDenormBackfillListener')) {
/**
 * Drain of the main redirects denorm backlog (dest_for_view,
 * published_status, logshits, last_used) for an event on the legacy denorm
 * hook. Nothing in this release schedules that hook: the admin redirect-table
 * read queues abj404_admin_table_repair instead, whose listener runs this same
 * pass and whose queued event ordinary admin views also consume when WP-Cron
 * is stalled. Kept so an event queued by an earlier release still drains. The
 * sort-key drains run immediately after so Destination/URL sort gates can open
 * in the same deferred pass once the main source columns are populated.
 *
 * @return void
 */
function abj404_redirectsDenormBackfillListener() {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        $denorm = ABJ404_Solution_DatabaseUpgradesEtc::getInstance()
            ->components()->redirectsDenormBackfillUpgrade();
        // One shared time budget across the three drains (see
        // runDeferredDenormBackfillPass): this cron listener and the
        // browser-triggered AJAX drain must not consume 3x the budget back to
        // back.
        $denorm->runDeferredDenormBackfillPass();
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron redirects denorm backfill failed', $e);
    }
}
}
if (!function_exists('abj404_redirectsSortKeyBackfillListener')) {
/**
     * Drain of the redirects narrow sort-key columns (dest_sort_key /
     * url_sort_key). Light-path: the drains route through queryAndGetResults and
     * no-op on a missing/empty table, so a fresh-install or
     * deactivated-but-installed state degrades gracefully.
 *
 * @return void
 */
function abj404_redirectsSortKeyBackfillListener() {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        $sortKey = ABJ404_Solution_DatabaseUpgradesEtc::getInstance()
            ->components()->redirectsSortKeyBackfillUpgrade();
        // Shared time budget across both sort-key drains (see
        // runDeferredSortKeyBackfillPass) so a browser-triggered or cron pass
        // is capped at one budget, not two back to back.
        $sortKey->runDeferredSortKeyBackfillPass();
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron redirects sort-key backfill failed', $e);
    }
}
}
if (!function_exists('abj404_updatePermalinkCacheListener')) {
/**
 * @param int $maxExecutionTime
 * @param int $executionCount
 * @return void
 */
function abj404_updatePermalinkCacheListener($maxExecutionTime, $executionCount = 1) {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        $permalinkCache = ABJ404_Solution_PermalinkCache::getInstance();
        $permalinkCache->updatePermalinkCache($maxExecutionTime, $executionCount);
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron permalink cache update failed', $e);
    }
}
}
if (!function_exists('abj404_rebuildNGramCacheListener')) {
/**
 * @param int $offset
 * @return void
 */
function abj404_rebuildNGramCacheListener($offset = 0) {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        $dbUpgrades = ABJ404_Solution_DatabaseUpgradesEtc::getInstance();
        $dbUpgrades->components()->nGramUpgrade()->rebuildNGramCacheAsync($offset);
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron ngram cache rebuild failed', $e);
    }
}
}
if (!function_exists('abj404_networkActivationListener')) {
/** @return void */
function abj404_networkActivationListener() {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        (new ABJ404_Solution_NetworkMaintenanceContinuation())->runScheduled(ABJ404_Solution_CronScheduler::HOOK_NETWORK_ACTIVATION);
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron network activation failed', $e);
    }
}
}
if (!function_exists('abj404_networkActivationBackgroundListener')) {
/** @return void */
function abj404_networkActivationBackgroundListener() {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        (new ABJ404_Solution_NetworkMaintenanceContinuation())->runScheduled(ABJ404_Solution_CronScheduler::HOOK_NETWORK_ACTIVATION_BACKGROUND);
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron multisite activation batch failed', $e);
    }
}
}
if (!function_exists('abj404_networkUpgradeBackgroundListener')) {
/** @return void */
function abj404_networkUpgradeBackgroundListener() {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        (new ABJ404_Solution_NetworkMaintenanceContinuation())->runScheduled(ABJ404_Solution_CronScheduler::HOOK_NETWORK_UPGRADE_BACKGROUND);
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron multisite upgrade batch failed', $e);
    }
}
}
if (!function_exists('abj404_sendDigestCronListener')) {
/** @return void */
function abj404_sendDigestCronListener() {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        $dao = ABJ404_Solution_DataAccess::getInstance();
        $logger = ABJ404_Solution_Logging::getInstance();
        $emailDigest = new ABJ404_Solution_EmailDigest($dao, $logger);
        $emailDigest->onCronSendDigest();
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron email digest failed', $e);
    }
}
}

if (!function_exists('abj404_gscFetchCronListener')) {
/** Nightly cron: fetch GSC data and cache it. @return void */
function abj404_gscFetchCronListener(): void {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        $gscLogger = ABJ404_Solution_Logging::getInstance();
        $gsc = new ABJ404_Solution_GoogleSearchConsole($gscLogger);
        $gsc->searchAnalytics()->fetchAndCacheGscData();
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron GSC fetch failed', $e);
    }
}
}

if (!function_exists('abj404_gscBackgroundRefreshListener')) {
/** On-demand background refresh triggered when an admin views the Options tab with stale data. @return void */
function abj404_gscBackgroundRefreshListener(): void {
    try {
        ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
        $gscLogger = ABJ404_Solution_Logging::getInstance();
        $gsc = new ABJ404_Solution_GoogleSearchConsole($gscLogger);
        $gsc->searchAnalytics()->fetchAndCacheGscData();
    } catch (\Throwable $e) {
        abj404_logRuntimeWarning('Cron GSC background refresh failed', $e);
    }
}
}
