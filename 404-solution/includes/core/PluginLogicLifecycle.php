<?php


if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin activation, deactivation, multisite lifecycle, and cron registration.
 * Standalone class extracted from PluginLogicTrait_Lifecycle.
 */
class ABJ_404_Solution_PluginLogicLifecycle {

    /**
     * Create database tables. Register crons. etc.
     *
     * @param bool $network_wide Whether this is a network-wide activation
     * @return void
     */
    static function runOnPluginActivation(bool $network_wide = false): void {
        if (is_multisite() && $network_wide) {
            // Each site's own choice is discarded as its activation runs.
            delete_site_option(ABJ_404_Solution_StorageOptionContracts::OPTION_UNINSTALL_PREFERENCES);
            $sites = get_sites(array('fields' => 'ids', 'number' => 0));

            update_site_option('abj404_pending_network_activation', $sites);
            update_site_option('abj404_network_activation_total', count($sites));

            ABJ_404_Solution_ServiceLocator::cronScheduler()->scheduleSingle(
                ABJ_404_Solution_CronScheduler::HOOK_NETWORK_ACTIVATION
            );

            add_action('network_admin_notices', function() {
                $pendingRaw = ABJ_404_Solution_OptionShapeRead::networkArrayValue('abj404_pending_network_activation', array());
                $pending = is_array($pendingRaw) ? $pendingRaw : array();
                $totalRaw = ABJ_404_Solution_OptionShapeRead::networkScalar('abj404_network_activation_total', 0);
                $total = is_scalar($totalRaw) ? (int)$totalRaw : 0;
                $completed = $total - count($pending);

                if (!empty($pending)) {
                    $template = ABJ_404_Solution_FileSystemService::readFileContents(
                        dirname(__DIR__) . '/html/networkActivationNotice.html',
                        false
                    );
                    echo wp_kses_post(strtr($template, array(
                        '{completed}' => esc_html((string)$completed),
                        '{total}' => esc_html((string)$total),
                    )));
                }
            });
        } else {
            self::activateSingleSite();
        }
    }

    /**
     * Activate plugin for a single site.
     * @return void
     */
    private static function activateSingleSite(): void {
        // Uninstall honours what the modal saved on the deactivation before
        // delete, a site's own choice ahead of the network's, so a choice
        // left over from an earlier deactivation must not survive into this
        // activation and outvote the next one.
        delete_option(ABJ_404_Solution_StorageOptionContracts::OPTION_UNINSTALL_PREFERENCES);
        $upgradesEtc = ABJ_404_Solution_ServiceLocator::get('database_upgrades');
        $upgradesEtc->components()->bootstrapUpgrade()->createDatabaseTables();

        $upgradesEtc->components()->selfHealUpgrade()->runSelfHealPrologue();

        self::doRegisterCrons();

        ABJ_404_Solution_ServiceLocator::get('version_upgrade')->stampDbVersion();
    }

    /**
     * Background cron handler for network activation.
     * @return void
     */
    static function networkActivationCronHandler(): void {
        $pendingRaw = ABJ_404_Solution_OptionShapeRead::networkArrayValue('abj404_pending_network_activation', array());
        $pending = is_array($pendingRaw) ? $pendingRaw : array();

        if (empty($pending)) {
            delete_site_option('abj404_pending_network_activation');
            delete_site_option('abj404_network_activation_total');
            return;
        }

        $blog_id = array_shift($pending);
        $blog_id_int = is_scalar($blog_id) ? (int)$blog_id : 0;

        try {
            switch_to_blog($blog_id_int);
            self::activateSingleSite();
            restore_current_blog();
        } catch (Exception $e) {
            $remaining = max(0, count($pending));
            $errorLine = '404 Solution: Network activation failed for site ' . $blog_id_int .
                ': ' . $e->getMessage() . '. Remaining sites=' . $remaining .
                '. Action: skipping this site, continuing with next.';
            $logger = ABJ_404_Solution_ServiceLocator::get('logging');
            if ($logger !== null) {
                $logger->errorMessage($errorLine, $e);
            }
            restore_current_blog();
        }

        update_site_option('abj404_pending_network_activation', $pending);

        if (!empty($pending)) {
            ABJ_404_Solution_ServiceLocator::cronScheduler()->scheduleSingle(
                ABJ_404_Solution_CronScheduler::HOOK_NETWORK_ACTIVATION,
                10
            );
        } else {
            delete_site_option('abj404_pending_network_activation');
            delete_site_option('abj404_network_activation_total');
        }
    }

    /**
     * Handle new blog creation in multisite (WordPress < 5.1).
     *
     * @param int $blog_id Blog ID of the new blog
     * @param int $user_id User ID of the user creating the blog
     * @param string $domain Domain of the new blog
     * @param string $path Path of the new blog
     * @param int $site_id Site ID (network ID)
     * @param array<string, mixed> $meta Additional meta information
     * @return void
     */
    static function activateNewSite($blog_id, $user_id, $domain, $path, $site_id, $meta): void {
        if (!function_exists('is_plugin_active_for_network')) {
            return;
        }
        if (is_plugin_active_for_network(plugin_basename(ABJ404_FILE))) {
            switch_to_blog($blog_id);
            try {
                self::activateSingleSite();
            } catch (\Throwable $e) {
                $logger = ABJ_404_Solution_ServiceLocator::get('logging');
                if ($logger !== null && method_exists($logger, 'warn')) {
                    $logger->warn(sprintf(
                        '404 Solution: subsite activation failed for blog_id=%d: %s',
                        (int)$blog_id,
                        $e->getMessage()
                    ));
                }
            } finally {
                restore_current_blog();
            }
        }
    }

    /**
     * Handle new blog creation in multisite (WordPress >= 5.1).
     *
     * @param mixed $site The WP_Site object for the new site.
     * @param array<string, mixed> $args Additional arguments passed to the hook
     * @return void
     */
    static function activateNewSiteModern($site, $args): void {
        if (!function_exists('is_plugin_active_for_network')) {
            return;
        }
        if (is_plugin_active_for_network(plugin_basename(ABJ404_FILE))) {
            $siteRef = ABJ_404_Solution_SiteRef::fromWpSite($site);
            if ($siteRef === null) {
                return;
            }
            $blogId = $siteRef->getBlogId();
            switch_to_blog($blogId);
            try {
                self::activateSingleSite();
            } catch (\Throwable $e) {
                $logger = ABJ_404_Solution_ServiceLocator::get('logging');
                if ($logger !== null && method_exists($logger, 'warn')) {
                    $logger->warn(sprintf(
                        '404 Solution: subsite activation failed for blog_id=%d: %s',
                        $blogId,
                        $e->getMessage()
                    ));
                }
            } finally {
                restore_current_blog();
            }
        }
    }

    /**
     * Handle plugin deactivation for both single-site and multisite.
     *
     * @param bool $network_wide Whether this is a network-wide deactivation
     * @return void
     */
    static function runOnPluginDeactivation(bool $network_wide = false): void {
        $runtime = ABJ_404_Solution_SharedRuntime::get();
        if ($runtime !== null) {
            $runtime->clearVolatile($network_wide);
            $outbox = $runtime->outbox();
            add_action('shutdown', static function () use ($network_wide, $outbox): void {
                self::finishReportDelivery($network_wide, $outbox);
            }, PHP_INT_MAX, 0);
        }
    }

    /**
     * The survey AJAX request is deferred. After the deactivation redirect
     * this is the last request that still has the plugin's sending job loaded.
     */
    private static function finishReportDelivery(
        bool $networkWide,
        \ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Outbox $outbox
    ): void {
        try {
            try {
                $option = ABJ_404_Solution_StorageOptionContracts::OPTION_UNINSTALL_PREFERENCES;
                $prefs = $networkWide ? ABJ_404_Solution_OptionShapeRead::networkArrayValue($option)
                    : ABJ_404_Solution_OptionShapeRead::arrayValue($option);
                if (is_array($prefs) && ($prefs['send_feedback'] ?? false) === true) {
                    ABJ_404_Solution_ResponseDetach::detach();
                    $outbox->drain();
                }
            } finally {
                // The package can rearm on shutdown even when no attempt ran.
                // The inactive site keeps the rows, and can retry on reactivation.
                ABJ_404_Solution_ServiceLocator::cronScheduler()->clearHook(ABJ_404_Solution_CronScheduler::HOOK_SEND_QUEUED_REPORT);
            }
        } catch (Throwable $failure) {
            ABJ_404_Solution_FeedbackTransportLog::log(
                'warn', 'abj404_transport: deactivation report drain failed (deactivation_drain_failed; '
                    . get_class($failure) . ' code ' . $failure->getCode() . ').'
            );
        }
    }

    /** @return void */
    static function doRegisterCrons(): void {
        $scheduler = ABJ_404_Solution_ServiceLocator::cronScheduler();
        $scheduler->scheduleDailyInWindowIfMissing(ABJ_404_Solution_CronScheduler::HOOK_CLEANUP, 0, 5);
        $scheduler->scheduleDailyInWindowIfMissing(ABJ_404_Solution_CronScheduler::HOOK_GSC_FETCH, 1, 4);
    }
}
