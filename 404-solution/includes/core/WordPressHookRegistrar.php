<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron\AfterResponse;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Registers WordPress lifecycle, admin, AJAX, and async suggestion hooks.
 */
class ABJ404_Solution_WordPressHookRegistrar {

    /**
     * @param array<string, callable-string> $callbacks
     * @return void
     */
    public static function registerAll(array $callbacks): void {
        self::registerLifecycleHooks();
        self::registerAdminHooks($callbacks);
        self::registerPublicAjaxHooks($callbacks);
    }

    /** Register the lazy permalink-option listener in every WordPress context. */
    public static function registerPermalinkCacheHooks(): void {
        // Retain this newer entry for loaders already linked before an update.
        ABJ404_Solution_PermalinkCache::init();
    }

    /**
     * Lazy WordPress boundary for permalink-option changes in every context.
     * @param string $option
     * @param mixed $oldStructure
     * @param mixed $newStructure
     */
    public static function dispatchPermalinkCacheChange($option, $oldStructure, $newStructure): void {
        if ($option === 'permalink_structure') {
            ABJ404_Solution_ServiceLocator::get('permalink_cache')->permalinkStructureChanged($option, $oldStructure, $newStructure);
        }
    }

    /** @return void */
    private static function registerLifecycleHooks(): void {
        register_deactivation_hook(ABJ404_NAME, 'ABJ404_Solution_PluginLogicLifecycle::runOnPluginDeactivation');
        register_activation_hook(ABJ404_NAME, 'ABJ404_Solution_PluginLogicLifecycle::runOnPluginActivation');
        // Both functions register the callback themselves, on a hook named after the plugin file.
        $plugin = plugin_basename(ABJ404_NAME);
        ABJ404_Solution_GuardedHooks::contain('deactivate_' . $plugin,
            'ABJ404_Solution_PluginLogicLifecycle::runOnPluginDeactivation');
        ABJ404_Solution_GuardedHooks::contain('activate_' . $plugin,
            'ABJ404_Solution_PluginLogicLifecycle::runOnPluginActivation');

        if (is_multisite()) {
            foreach (self::siteLifecycleHooks(function_exists('wp_initialize_site')) as $hook) {
                ABJ404_Solution_GuardedHooks::addAction($hook['hook'], $hook['callback'], $hook['priority'], $hook['accepted_args']);
            }
        }
    }

    /**
     * Register site creation for the generation of WordPress that is running.
     *
     * WordPress 5.1 still fires the old creation action if anything listens.
     * Choose one generation so initialization runs once per site.
     *
     * @param bool $wordPressInitializesSites Whether wp_initialize_site() exists (WordPress 5.1+).
     * @return array<int,array{type:string,hook:string,callback:callable-string,priority:int,accepted_args:int}>
     */
    public static function siteLifecycleHooks(bool $wordPressInitializesSites): array {
        if ($wordPressInitializesSites) {
            return array(
                array('type' => 'action', 'hook' => 'wp_initialize_site',
                    'callback' => 'ABJ404_Solution_PluginLogicLifecycle::activateNewSiteModern', 'priority' => 10, 'accepted_args' => 2),
            );
        }
        return array(
            array('type' => 'action', 'hook' => 'wpmu_new_blog',
                'callback' => 'ABJ404_Solution_PluginLogicLifecycle::activateNewSite', 'priority' => 10, 'accepted_args' => 6),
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

        ABJ404_Solution_GuardedHooks::addFilter('plugin_action_links',
            self::callback($callbacks, 'settings_link'), 10, 2);
        ABJ404_Solution_GuardedHooks::addFilter('plugin_row_meta',
            self::callback($callbacks, 'plugin_row_meta'), 10, 2);
        ABJ404_Solution_GuardedHooks::addAction('admin_notices',
            self::callback($callbacks, 'review_notice'));
        ABJ404_Solution_GuardedHooks::addAction('admin_init',
            self::callback($callbacks, 'review_redirects'));
        // Network-active
        // plugins load before WordPress sets $pagenow, so check at wp_loaded.
        self::registerNGramFallbackReadiness();
        ABJ404_Solution_GuardedHooks::addAction('admin_init', array(__CLASS__, 'armMaintenanceCronFallback'), PHP_INT_MAX);
        ABJ404_Solution_GuardedHooks::addAction('wp_loaded', static function (): void {
            if (!ABJ404_Solution_CoreAdminListRequest::isRequested()) {
                return;
            }
            remove_action('admin_init', 'abj404_loadSomethingWhenWordPressIsReady');
            remove_action('admin_init', array(__CLASS__, 'armNGramCronFallback'), PHP_INT_MAX);
            remove_action('admin_init', array(__CLASS__, 'armMaintenanceCronFallback'), PHP_INT_MAX);
        });
        ABJ404_Solution_GuardedHooks::addAction('admin_menu',
            self::callback($callbacks, 'settings_page'));
        ABJ404_Solution_GuardedHooks::addAction('admin_enqueue_scripts',
            self::callback($callbacks, 'admin_assets'), 11);
        ABJ404_Solution_GuardedHooks::addAction('admin_enqueue_scripts',
            self::callback($callbacks, 'plugins_page_assets'), 11);
        ABJ404_Solution_GuardedHooks::addAction('admin_head',
            self::callback($callbacks, 'admin_theme_css'), 1);
        // Grants delegated plugin admins (plugin_admin_users) manage_options on
        // the plugin's own screens only. Registered here, at boot, because
        // PluginLogic is resolved from the DI container on a normal load.
        ABJ404_Solution_GuardedHooks::addFilter('user_has_cap',
            'ABJ404_Solution_PluginAdminAccessPolicy::wpUserHasCapFilter', 10, 4);

        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_view_logs_for'), self::callback($callbacks, 'ajax_view_logs'));
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_trash_link'), self::callback($callbacks, 'ajax_trash_link'));
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_redirect_to_pages'), self::callback($callbacks, 'ajax_redirect_to_pages'));
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_update_options'), self::callback($callbacks, 'ajax_update_options'));
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_load_gsc_section'), self::callback($callbacks, 'ajax_load_gsc_section'));
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404getTrendData'), self::callback($callbacks, 'ajax_trend_data'));
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_crossPluginPreview'), self::callback($callbacks, 'ajax_cross_plugin_preview'));
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_gsc_oauth_callback'), self::callback($callbacks, 'ajax_gsc_oauth_callback'));
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_gsc_revoke'), self::callback($callbacks, 'ajax_gsc_revoke'));

        ABJ404_Solution_Ajax_EngineProfiles::registerActions();
        ABJ404_Solution_Ajax_SettingsModeToggle::init();
        ABJ404_Solution_Ajax_RestoreDefaults::init();
        ABJ404_Solution_Ajax_PrivacyExport::init();
        ABJ404_Solution_Ajax_PrivacyDelete::init();
        ABJ404_Solution_Ajax_SupportRequest::init();
        ABJ404_Solution_Ajax_SupportRequestPreview::init();
        ABJ404_Solution_UninstallPreferencesSaver::init();
        ABJ404_Solution_SetupWizard::init();
        if (class_exists('ABJ404_Solution_Privacy')) {
            ABJ404_Solution_Privacy::init();
        }
    }

    /** @return void */
    public static function armNGramCronFallback(): void {
        try {
            $upgrades = ABJ404_Solution_ServiceLocator::get('database_upgrades');
            $upgrades->components()->nGramUpgrade()->armNGramCronFallback();
        } catch (Throwable $e) {
            abj404_logRuntimeWarning('Admin ngram fallback admission failed', $e);
        }
    }

    /** Register the ordinary admin-page readiness boundary for n-gram recovery. */
    public static function registerNGramFallbackReadiness(): void {
        ABJ404_Solution_GuardedHooks::addAction('admin_init', array(__CLASS__, 'armNGramCronFallback'), PHP_INT_MAX);
    }

    /** Register the public overdue-maintenance backstop for this page. */
    public static function armPublicMaintenanceFallback(): void {
        try {
            ABJ404_Solution_ServiceLocator::get('maintenance_drain')->armPublicContinuation();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Public maintenance fallback admission failed', $error);
        }
    }

    /**
     * The automatic worker reads its authority exclusively from the saved pass.
     *
     * An authentic worker answers before it does anything else. Its caller is a visitor's page request when the
     * server has no finish function (mod_php), and on cURL that request waits for the answer for up to a second, so
     * the pass must not come first. The acknowledgement also lets the pass outlive the caller.
     */
    public static function runPublicMaintenanceWorker(): void {
        if (ABJ404_Solution_PublicMaintenanceDispatch::isAuthenticRequest()) {
            AfterResponse::acknowledge(202);
            ABJ404_Solution_ServiceLocator::get('maintenance_drain')->runPublicWorker();
            wp_die('', '', array('response' => 202));
        } else {
            wp_send_json_error(null, 403);
        }
    }

    /** Independent admission: daily retention and its exact persisted pass continuation. */
    public static function armMaintenanceCronFallback(): void {
        try {
            ABJ404_Solution_ServiceLocator::get('maintenance_drain')->armAdminContinuation();
        } catch (Throwable $error) {
            abj404_logRuntimeWarning('Admin maintenance fallback admission failed', $error);
        }
    }

    /**
     * @param array<string, callable-string> $callbacks
     * @return void
     */
    private static function registerPublicAjaxHooks(array $callbacks): void {
        ABJ404_Solution_WPUtils::safeAddAction(
            ABJ404_Solution_PluginAjaxActions::hook('abj404_public_maintenance'),
            array(__CLASS__, 'runPublicMaintenanceWorker'));
        ABJ404_Solution_WPUtils::safeAddAction(
            ABJ404_Solution_PluginAjaxActions::noprivHook('abj404_public_maintenance'),
            array(__CLASS__, 'runPublicMaintenanceWorker'));
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_poll_suggestions'), self::callback($callbacks, 'ajax_poll_suggestions'));
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::noprivHook('abj404_poll_suggestions'), self::callback($callbacks, 'ajax_poll_suggestions'));
    }

    /**
     * @param array<string, callable-string> $callbacks
     * @return callable-string
     */
    private static function callback(array $callbacks, string $key): string {
        return $callbacks[$key];
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_WordPressHookRegistrar::class);
}
