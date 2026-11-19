<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Registers WordPress lifecycle, admin, AJAX, and async suggestion hooks.
 */
class ABJ_404_Solution_WordPressHookRegistrar {

    /**
     * @param array<string, callable-string> $callbacks
     * @return void
     */
    public static function registerAll(array $callbacks): void {
        self::registerLifecycleHooks();
        // A request WordPress dispatched as cron retires any recorded stall,
        // in every context (wp-cron.php is not an admin request).
        add_action('init', array('ABJ_404_Solution_CronDispatchStallEvidence', 'observeRequest'), 0, 0);
        self::registerAdminHooks($callbacks);
        self::registerPublicAjaxHooks($callbacks);
        ABJ_404_Solution_PluginLogicLifecycle::doRegisterCrons();
    }

    /** Register the lazy permalink-option listener in every WordPress context. */
    public static function registerPermalinkCacheHooks(): void {
        // Retain this newer entry for loaders already linked before an update.
        ABJ_404_Solution_PermalinkCache::init();
    }

    /**
     * Lazy WordPress boundary for permalink-option changes in every context.
     * @param string $option
     * @param mixed $oldStructure
     * @param mixed $newStructure
     */
    public static function dispatchPermalinkCacheChange($option, $oldStructure, $newStructure): void {
        if ($option === 'permalink_structure') {
            abj_service('permalink_cache')->permalinkStructureChanged($option, $oldStructure, $newStructure);
        }
    }

    /** @return void */
    private static function registerLifecycleHooks(): void {
        register_deactivation_hook(ABJ404_NAME, 'ABJ_404_Solution_PluginLogicLifecycle::runOnPluginDeactivation');
        register_activation_hook(ABJ404_NAME, 'ABJ_404_Solution_PluginLogicLifecycle::runOnPluginActivation');

        if (is_multisite()) {
            foreach (self::siteLifecycleHooks(function_exists('wp_initialize_site')) as $hook) {
                if ($hook['type'] === 'filter') {
                    add_filter($hook['hook'], $hook['callback'], $hook['priority'], $hook['accepted_args']);
                } else {
                    add_action($hook['hook'], $hook['callback'], $hook['priority'], $hook['accepted_args']);
                }
            }
        }
    }

    /**
     * The hooks through which creating and deleting a site on a network
     * reach the plugin, for the generation of WordPress that is running.
     *
     * WordPress 5.1 replaced wpmu_new_blog and delete_blog with
     * wp_initialize_site and wp_uninitialize_site, but still fires the old
     * pair through do_action_deprecated() whenever anything listens. Listening
     * to both would activate every new site twice and log a deprecation
     * notice on every site created or deleted, so exactly one generation is
     * registered. From 5.1 the deleted site's plugin tables join core's own
     * drop through wpmu_drop_tables; its options and cron go with its
     * options table.
     *
     * @param bool $wordPressInitializesSites Whether wp_initialize_site() exists (WordPress 5.1+).
     * @return array<int,array{type:string,hook:string,callback:callable-string,priority:int,accepted_args:int}>
     */
    public static function siteLifecycleHooks(bool $wordPressInitializesSites): array {
        if ($wordPressInitializesSites) {
            return array(
                array('type' => 'action', 'hook' => 'wp_initialize_site',
                    'callback' => 'ABJ_404_Solution_PluginLogicLifecycle::activateNewSiteModern', 'priority' => 10, 'accepted_args' => 2),
                array('type' => 'filter', 'hook' => 'wpmu_drop_tables',
                    'callback' => 'ABJ_404_Solution_PluginLogicLifecycle::addPluginTablesToDrop', 'priority' => 10, 'accepted_args' => 2),
            );
        }
        return array(
            array('type' => 'action', 'hook' => 'wpmu_new_blog',
                'callback' => 'ABJ_404_Solution_PluginLogicLifecycle::activateNewSite', 'priority' => 10, 'accepted_args' => 6),
            array('type' => 'action', 'hook' => 'delete_blog',
                'callback' => 'ABJ_404_Solution_PluginLogicLifecycle::deleteBlogData', 'priority' => 10, 'accepted_args' => 2),
        );
    }

    /**
     * @param array<string, callable-string> $callbacks
     * @return void
     */
    private static function registerAdminHooks(array $callbacks): void {
        if (!is_admin()) {
            return;
        }

        add_filter("plugin_action_links_" . ABJ404_NAME,
            self::callback($callbacks, 'settings_link'));
        add_filter('plugin_row_meta',
            self::callback($callbacks, 'plugin_row_meta'), 10, 2);
        add_action('admin_notices',
            self::callback($callbacks, 'review_notice'));
        add_action('admin_init',
            self::callback($callbacks, 'review_redirects'));
        // Ordinary admin readiness is the fallback admission boundary. The
        // n-gram component performs the request-kind and plugin-admin checks
        // before it can register post-response work.
        self::registerNGramFallbackReadiness();
        add_action('admin_init', array(__CLASS__, 'armMinLogIdCronFallback'), PHP_INT_MAX);
        add_action('admin_init', array(__CLASS__, 'armAdminTableRepairCronFallback'), PHP_INT_MAX);
        add_action('admin_init', array(__CLASS__, 'armLegacyPageRecoveryCronFallback'), PHP_INT_MAX);
        add_action('admin_init', array(__CLASS__, 'armCollationRepairCronFallback'), PHP_INT_MAX);
        add_action('admin_init', array(__CLASS__, 'armStatusCountsCronFallback'), PHP_INT_MAX);
        add_action('admin_init', array(__CLASS__, 'armMaintenanceCronFallback'), PHP_INT_MAX);
        add_action('admin_init', array(__CLASS__, 'armPermalinkCacheCronFallback'), PHP_INT_MAX);
        add_action('admin_init', array(__CLASS__, 'armNightlyReconcileCronFallback'), PHP_INT_MAX);
        add_action('admin_init', array(__CLASS__, 'armGscCronFallback'), PHP_INT_MAX);
        add_action('admin_init', array(__CLASS__, 'armNetworkCronFallback'), PHP_INT_MAX);
        add_action('admin_init', array(__CLASS__, 'armQueuedReportCronFallback'), PHP_INT_MAX);
        add_action('admin_menu',
            self::callback($callbacks, 'settings_page'));
        add_action('admin_enqueue_scripts',
            self::callback($callbacks, 'admin_assets'), 11);
        add_action('admin_enqueue_scripts',
            self::callback($callbacks, 'plugins_page_assets'), 11);
        add_action('admin_head',
            self::callback($callbacks, 'admin_theme_css'), 1);
        // Grants delegated plugin admins (plugin_admin_users) manage_options on
        // the plugin's own screens only. Registered here, at boot, because
        // PluginLogic is resolved from the DI container on a normal load.
        add_filter('user_has_cap',
            'ABJ_404_Solution_PluginAdminAccessPolicy::wpUserHasCapFilter', 10, 4);

        ABJ_404_Solution_WPUtils::safeAddAction(ABJ_404_Solution_PluginAjaxActions::hook('echoViewLogsFor'), self::callback($callbacks, 'ajax_view_logs'));
        ABJ_404_Solution_WPUtils::safeAddAction(ABJ_404_Solution_PluginAjaxActions::hook('trashLink'), self::callback($callbacks, 'ajax_trash_link'));
        ABJ_404_Solution_WPUtils::safeAddAction(ABJ_404_Solution_PluginAjaxActions::hook('echoRedirectToPages'), self::callback($callbacks, 'ajax_redirect_to_pages'));
        ABJ_404_Solution_WPUtils::safeAddAction(ABJ_404_Solution_PluginAjaxActions::hook('updateOptions'), self::callback($callbacks, 'ajax_update_options'));
        ABJ_404_Solution_WPUtils::safeAddAction(ABJ_404_Solution_PluginAjaxActions::hook('abj404_load_gsc_section'), self::callback($callbacks, 'ajax_load_gsc_section'));
        ABJ_404_Solution_WPUtils::safeAddAction(ABJ_404_Solution_PluginAjaxActions::hook('abj404getTrendData'), self::callback($callbacks, 'ajax_trend_data'));
        ABJ_404_Solution_WPUtils::safeAddAction(ABJ_404_Solution_PluginAjaxActions::hook('abj404_crossPluginPreview'), self::callback($callbacks, 'ajax_cross_plugin_preview'));
        ABJ_404_Solution_WPUtils::safeAddAction(ABJ_404_Solution_PluginAjaxActions::hook('abj404_gsc_oauth_callback'), self::callback($callbacks, 'ajax_gsc_oauth_callback'));
        ABJ_404_Solution_WPUtils::safeAddAction(ABJ_404_Solution_PluginAjaxActions::hook('abj404_gsc_revoke'), self::callback($callbacks, 'ajax_gsc_revoke'));

        ABJ_404_Solution_Ajax_EngineProfiles::registerActions();
        ABJ_404_Solution_Ajax_SettingsModeToggle::init();
        ABJ_404_Solution_Ajax_RestoreDefaults::init();
        ABJ_404_Solution_Ajax_PrivacyExport::init();
        ABJ_404_Solution_Ajax_PrivacyDelete::init();
        ABJ_404_Solution_Ajax_SupportRequest::init();
        ABJ_404_Solution_Ajax_SupportRequestPreview::init();
        ABJ_404_Solution_UninstallModal::init();
        ABJ_404_Solution_SetupWizard::init();
        if (class_exists('ABJ_404_Solution_Privacy')) {
            ABJ_404_Solution_Privacy::init();
        }
    }

    /** @return void */
    public static function armNGramCronFallback(): void {
        try {
            $upgrades = abj_service('database_upgrades');
            $upgrades->components()->nGramUpgrade()->armNGramCronFallback();
        } catch (Throwable $e) {
            abj404_logRuntimeWarning('Admin ngram fallback admission failed', $e);
        }
    }

    /** Register the ordinary admin-page readiness boundary for n-gram recovery. */
    public static function registerNGramFallbackReadiness(): void {
        add_action('admin_init', array(__CLASS__, 'armNGramCronFallback'), PHP_INT_MAX);
    }

    /** Independent admission: a busy n-gram chain cannot strand log migration. */
    public static function armMinLogIdCronFallback(): void {
        try {
            abj_service('database_upgrades')->components()->addedColumnBackfillUpgrade()->armMinLogIdCronFallback();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Admin min_log_id fallback admission failed', $error);
        }
    }

    /** Independent admission: the queued admin-table repair (denorm backfill). */
    public static function armAdminTableRepairCronFallback(): void {
        try {
            abj_service('database_upgrades')->components()->selfHealUpgrade()->armAdminTableRepairCronFallback();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Admin table repair fallback admission failed', $error);
        }
    }

    /** Independent admission: the queued legacy generated-page recovery. */
    public static function armLegacyPageRecoveryCronFallback(): void {
        try {
            (new ABJ_404_Solution_LegacySuggestionPageRecovery())->armAdminContinuation();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Admin legacy page recovery fallback admission failed', $error);
        }
    }

    /** Independent admission: the queued plugin-table collation repair. */
    public static function armCollationRepairCronFallback(): void {
        try {
            (new ABJ_404_Solution_QueuedCollationRepair(
                abj_service('database_upgrades')->components()->collationDriftUpgrade()))->arm();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Admin collation repair fallback admission failed', $error);
        }
    }

    /** Independent admission: the queued per-scope status-count refreshes. */
    public static function armStatusCountsCronFallback(): void {
        try {
            abj_service('view_read_service')->armStatusCountsAdminContinuations();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Admin status-count refresh fallback admission failed', $error);
        }
    }

    /** Register the public overdue-maintenance backstop for this page. */
    public static function armPublicMaintenanceFallback(): void {
        try {
            abj_service('maintenance_drain')->armPublicContinuation();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Public maintenance fallback admission failed', $error);
        }
    }

    /** Start the automatic worker without keeping the visitor's connection open. */
    public static function dispatchPublicMaintenance(): void {
        $timestamp = (string)abj_clock()->now();
        $result = wp_remote_post(admin_url('admin-ajax.php'), array(
            'timeout' => 0.5,
            'blocking' => false,
            'body' => array('action' => 'abj404_public_maintenance',
                'timestamp' => $timestamp, 'signature' => self::publicMaintenanceSignature($timestamp)),
        ));
        if (is_wp_error($result)) {
            abj_service('logging')->warn('Public maintenance dispatch failed: ' . $result->get_error_code()
                . ': ' . $result->get_error_message());
        }
    }

    /** The automatic worker reads its authority exclusively from the saved pass. */
    public static function runPublicMaintenanceWorker(): void {
        if (self::validPublicMaintenanceDispatch($_POST)) {
            ignore_user_abort(true);
            abj_service('maintenance_drain')->runPublicWorker();
            wp_send_json_success();
        } else {
            wp_send_json_error(null, 403);
        }
    }

    /** Sign the fixed action and site-bound dispatch time with the existing site secret. */
    private static function publicMaintenanceSignature(string $timestamp): string {
        return hash_hmac('sha256', 'abj404_public_maintenance|' . get_current_blog_id() . '|' . $timestamp, wp_salt('nonce'));
    }

    /** @param array<array-key,mixed> $request */
    private static function validPublicMaintenanceDispatch(array $request): bool {
        $action = $request['action'] ?? null;
        $timestamp = $request['timestamp'] ?? null;
        $signature = $request['signature'] ?? null;
        if ($action !== 'abj404_public_maintenance' || !is_string($timestamp)
            || preg_match('/\A[1-9][0-9]{0,18}\z/D', $timestamp) !== 1
            || (string)(int)$timestamp !== $timestamp || !is_string($signature)
            || preg_match('/\A[0-9a-f]{64}\z/D', $signature) !== 1) { return false; }
        if (abs(abj_clock()->now() - (int)$timestamp) > 300) { return false; }
        return hash_equals(self::publicMaintenanceSignature($timestamp), $signature);
    }

    /** Independent admission: daily retention and its exact persisted pass continuation. */
    public static function armMaintenanceCronFallback(): void {
        try {
            abj_service('maintenance_drain')->armAdminContinuation();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Admin maintenance fallback admission failed', $error);
        }
    }

    /** Independent admission: a permalink-cache link whose budget/cursor arguments vary. */
    public static function armPermalinkCacheCronFallback(): void {
        try {
            abj_service('permalink_cache')->armAdminContinuation();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Admin permalink cache fallback admission failed', $error);
        }
    }

    /** Independent admission: a nightly reconcile may outlive its originating daily pass. */
    public static function armNightlyReconcileCronFallback(): void {
        try {
            abj_service('database_upgrades')->components()->dailyMaintenanceUpgrade()->armNightlyReconcileAdminContinuation();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Admin nightly reconcile fallback admission failed', $error);
        }
    }

    /** Independent admission: optional GSC fetches retain their existing renewable fetch lease. */
    public static function armGscCronFallback(): void {
        try {
            (new ABJ_404_Solution_GoogleSearchConsole(abj_service('logging')))->searchAnalytics()->armAdminContinuations();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Admin GSC fallback admission failed', $error);
        }
    }

    /** Existing network setup is admitted only for a network super admin. */
    public static function armNetworkCronFallback(): void {
        try { (new ABJ_404_Solution_NetworkMaintenanceContinuation())->arm(); }
        catch (Throwable $error) { abj404_logRuntimeWarning('Admin network maintenance fallback admission failed', $error); }
    }

    /** Existing consented report envelopes retain their original transport policy. */
    public static function armQueuedReportCronFallback(): void {
        try { ABJ_404_Solution_FeedbackTransport::armAdminContinuation(); }
        catch (Throwable $error) { abj404_logRuntimeWarning('Admin queued-report fallback admission failed', $error); }
    }

    /**
     * @param array<string, callable-string> $callbacks
     * @return void
     */
    private static function registerPublicAjaxHooks(array $callbacks): void {
        ABJ_404_Solution_WPUtils::safeAddAction(
            ABJ_404_Solution_PluginAjaxActions::hook('abj404_public_maintenance'),
            array(__CLASS__, 'runPublicMaintenanceWorker'));
        ABJ_404_Solution_WPUtils::safeAddAction(
            ABJ_404_Solution_PluginAjaxActions::noprivHook('abj404_public_maintenance'),
            array(__CLASS__, 'runPublicMaintenanceWorker'));
        ABJ_404_Solution_WPUtils::safeAddAction(ABJ_404_Solution_PluginAjaxActions::hook('abj404_poll_suggestions'), self::callback($callbacks, 'ajax_poll_suggestions'));
        ABJ_404_Solution_WPUtils::safeAddAction(ABJ_404_Solution_PluginAjaxActions::noprivHook('abj404_poll_suggestions'), self::callback($callbacks, 'ajax_poll_suggestions'));
    }

    /**
     * @param array<string, callable-string> $callbacks
     * @return callable-string
     */
    private static function callback(array $callbacks, string $key): string {
        return $callbacks[$key];
    }
}
