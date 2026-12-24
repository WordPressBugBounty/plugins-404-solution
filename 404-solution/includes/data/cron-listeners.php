<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The plugin's own WP-Cron hooks, as DATA: hook name => the root-boot listener function that runs it and the number
 * of arguments the hook passes. The listener functions are defined in includes/root-boot/CronListeners.php.
 *
 * Two readers keep one list: abj404_full_boot() registers every row, and the lean boot registrar lists the same
 * hooks as stubs on any request that can run cron (a cron request, WP-CLI, or any visit under ALTERNATE_WP_CRON)
 * so a hook of ours firing is what starts the full boot. 'runtimeHooks' are hooks whose callback the shared runtime
 * registers itself (so there is no listener row), but which a cron run must still start the full boot for.
 *
 * @return array{listeners: array<string, array{0: string, 1: int}>, runtimeHooks: array<int, string>}
 */
return array(
    'listeners' => array(
        'abj404_cleanupCronAction' => array('abj404_dailyMaintenanceCronJobListener', 1),
        'abj404_updateLogsHitsTableAction' => array('abj404_updateLogsHitsTableListener', 1),
        'abj404_refresh_status_counts' => array('abj404_refreshStatusCountsListener', 1),
        'abj404_repair_collations' => array('abj404_repairCollationsListener', 1),
        'abj404_admin_table_repair' => array('abj404_adminTableRepairListener', 1),
        'abj404_legacy_page_recovery' => array('abj404_legacySuggestionPageRecoveryListener', 1),
        'abj404_logsv2_canonical_backfill' => array('abj404_logsv2CanonicalUrlBackfillListener', 1),
        'abj404_logsv2_min_log_id_backfill' => array('abj404_logsv2MinLogIdBackfillListener', 1),
        'abj404_redirects_denorm_backfill' => array('abj404_redirectsDenormBackfillListener', 1),
        'abj404_redirects_denorm_reconcile_resume' => array('abj404_redirectsDenormReconcileResumeListener', 1),
        'abj404_redirects_sort_key_backfill' => array('abj404_redirectsSortKeyBackfillListener', 1),
        'abj404_updatePermalinkCacheAction' => array('abj404_updatePermalinkCacheListener', 2),
        'abj404_send_digest' => array('abj404_sendDigestCronListener', 1),
        'abj404_rebuild_ngram_cache_hook' => array('abj404_rebuildNGramCacheListener', 1),
        'abj404_network_activation_hook' => array('abj404_networkActivationListener', 1),
        'abj404_network_activation_background' => array('abj404_networkActivationBackgroundListener', 1),
        'abj404_network_upgrade_background' => array('abj404_networkUpgradeBackgroundListener', 1),
        'abj404_gsc_fetch_cron' => array('abj404_gscFetchCronListener', 1),
        'abj404_gsc_background_refresh' => array('abj404_gscBackgroundRefreshListener', 1),
    ),
    'runtimeHooks' => array(
        'abj404_send_queued_report',
    ),
);
