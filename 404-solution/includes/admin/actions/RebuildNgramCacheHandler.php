<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Handles action 'rebuildNgramCache': schedules a background WP-cron job to
 * rebuild the n-gram spelling cache. Per-user rate limit via transient
 * (10-second window) so an impatient admin can't queue dozens of rebuilds.
 *
 * Behavior preserved verbatim from PluginLogicAdminActions::handlePluginAction
 * branch (covered by NgramCacheRebuildActionTest).
 */
class ABJ404_Solution_RebuildNgramCacheHandler implements ABJ404_Solution_AdminActionHandlerInterface {

    public function nonceAction(): string {
        return 'abj404_rebuildNgramCache';
    }

    public function nonceArg(): string {
        return '_wpnonce';
    }

    public function useCheckAdminReferer(): bool {
        return true;
    }

    // KD-549: $post is optional so the 4.4.2 dispatcher, still in memory while an update replaces the files, can call
    // with the two arguments that release passed. This handler does not read it. Delete with 4.4.2 update support.
    public function handle(string $action, string &$sub, ?RequestSource $post = null): string {
        $userId = get_current_user_id();
        $transientKey = 'abj404_ngram_rebuild_request_' . $userId;
        $recentRequest = ABJ404_Solution_ExpiringKeyStore::get($transientKey);

        if ($recentRequest) {
            return __('N-gram cache rebuild is already scheduled or in progress. Please wait for it to complete.', '404-solution');
        }

        ABJ404_Solution_ExpiringKeyStore::set($transientKey, ABJ404_Solution_ServiceLocator::clock()->now(), 10);

        $dbUpgrades = ABJ404_Solution_ServiceLocator::get('database_upgrades');
        $nGramUpgrade = $dbUpgrades->components()->nGramUpgrade();
        $scheduled = $nGramUpgrade->scheduleNGramCacheRebuild();

        if ($scheduled) {
            return __('N-gram cache rebuild has been scheduled and will run in the background. This may take several minutes on large sites. You can continue using the plugin normally.', '404-solution');
        }

        // Asked of the component that owns the chain rather than probed here.
        // WP-Cron identifies an event by hook AND args, and an in-flight
        // single-site chain reschedules itself carrying its offset as an
        // argument, so the bare no-args probe this used to make answered "not
        // queued" for a rebuild that was queued -- telling the admin to go and
        // check a WP-Cron configuration that was working.
        if ($nGramUpgrade->nGramRebuildIsArmed()) {
            return __('N-gram cache rebuild is already scheduled or in progress. Please wait for it to complete.', '404-solution');
        }
        return __('Failed to schedule N-gram cache rebuild. Please try again or check your WordPress cron configuration.', '404-solution');
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RebuildNgramCacheHandler::class);
}
