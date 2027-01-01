<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/LeanBootRegistrar.php';

/** Guarded registration used by the application after it starts. */
final class ABJ404_Solution_GuardedHooks extends ABJ404_Solution_LeanHookRegistration {

    /** @param callable $callback */
    public static function addAction(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): bool {
        return self::register($hook, $callback, $priority, $acceptedArgs);
    }

    /** @param callable $callback */
    public static function addFilter(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): bool {
        return self::register($hook, $callback, $priority, $acceptedArgs);
    }

    /** @param callable $callback */
    private static function register(string $hook, $callback, int $priority, int $acceptedArgs): bool {
        // This table declares names. Every entry registers the same callback and arguments.
        (static function () use ($hook, $callback, $priority, $acceptedArgs): void {
            switch ($hook) {
                case '404_solution_survey_extras': add_filter('404_solution_survey_extras', $callback, $priority, $acceptedArgs); break;
                case 'abj404_admin_table_repair': add_filter('abj404_admin_table_repair', $callback, $priority, $acceptedArgs); break;
                case 'abj404_cleanupCronAction': add_filter('abj404_cleanupCronAction', $callback, $priority, $acceptedArgs); break;
                case 'abj404_gsc_background_refresh': add_filter('abj404_gsc_background_refresh', $callback, $priority, $acceptedArgs); break;
                case 'abj404_gsc_fetch_cron': add_filter('abj404_gsc_fetch_cron', $callback, $priority, $acceptedArgs); break;
                case 'abj404_legacy_page_recovery': add_filter('abj404_legacy_page_recovery', $callback, $priority, $acceptedArgs); break;
                case 'abj404_logsv2_canonical_backfill': add_filter('abj404_logsv2_canonical_backfill', $callback, $priority, $acceptedArgs); break;
                case 'abj404_logsv2_min_log_id_backfill': add_filter('abj404_logsv2_min_log_id_backfill', $callback, $priority, $acceptedArgs); break;
                case 'abj404_network_activation_background': add_filter('abj404_network_activation_background', $callback, $priority, $acceptedArgs); break;
                case 'abj404_network_activation_hook': add_filter('abj404_network_activation_hook', $callback, $priority, $acceptedArgs); break;
                case 'abj404_network_upgrade_background': add_filter('abj404_network_upgrade_background', $callback, $priority, $acceptedArgs); break;
                case 'abj404_rebuild_ngram_cache_hook': add_filter('abj404_rebuild_ngram_cache_hook', $callback, $priority, $acceptedArgs); break;
                case 'abj404_redirects_denorm_backfill': add_filter('abj404_redirects_denorm_backfill', $callback, $priority, $acceptedArgs); break;
                case 'abj404_redirects_denorm_reconcile_resume': add_filter('abj404_redirects_denorm_reconcile_resume', $callback, $priority, $acceptedArgs); break;
                case 'abj404_redirects_sort_key_backfill': add_filter('abj404_redirects_sort_key_backfill', $callback, $priority, $acceptedArgs); break;
                case 'abj404_refresh_status_counts': add_filter('abj404_refresh_status_counts', $callback, $priority, $acceptedArgs); break;
                case 'abj404_repair_collations': add_filter('abj404_repair_collations', $callback, $priority, $acceptedArgs); break;
                case 'abj404_send_digest': add_filter('abj404_send_digest', $callback, $priority, $acceptedArgs); break;
                case 'abj404_send_queued_report': add_filter('abj404_send_queued_report', $callback, $priority, $acceptedArgs); break;
                case 'abj404_updateLogsHitsTableAction': add_filter('abj404_updateLogsHitsTableAction', $callback, $priority, $acceptedArgs); break;
                case 'abj404_updatePermalinkCacheAction': add_filter('abj404_updatePermalinkCacheAction', $callback, $priority, $acceptedArgs); break;
                case 'add_meta_boxes': add_filter('add_meta_boxes', $callback, $priority, $acceptedArgs); break;
                case 'admin_enqueue_scripts': add_filter('admin_enqueue_scripts', $callback, $priority, $acceptedArgs); break;
                case 'admin_footer': add_filter('admin_footer', $callback, $priority, $acceptedArgs); break;
                case 'admin_footer_text': add_filter('admin_footer_text', $callback, $priority, $acceptedArgs); break;
                case 'admin_head': add_filter('admin_head', $callback, $priority, $acceptedArgs); break;
                case 'admin_init': add_filter('admin_init', $callback, $priority, $acceptedArgs); break;
                case 'admin_menu': add_filter('admin_menu', $callback, $priority, $acceptedArgs); break;
                case 'admin_notices': add_filter('admin_notices', $callback, $priority, $acceptedArgs); break;
                case 'after_setup_theme': add_filter('after_setup_theme', $callback, $priority, $acceptedArgs); break;
                case 'all': add_filter('all', $callback, $priority, $acceptedArgs); break;
                case 'allowed_redirect_hosts': add_filter('allowed_redirect_hosts', $callback, $priority, $acceptedArgs); break;
                case 'before_delete_post': add_filter('before_delete_post', $callback, $priority, $acceptedArgs); break;
                case 'created_term': add_filter('created_term', $callback, $priority, $acceptedArgs); break;
                case 'current_screen': add_filter('current_screen', $callback, $priority, $acceptedArgs); break;
                case 'delete_post': add_filter('delete_post', $callback, $priority, $acceptedArgs); break;
                case 'delete_term': add_filter('delete_term', $callback, $priority, $acceptedArgs); break;
                case 'deleted_post': add_filter('deleted_post', $callback, $priority, $acceptedArgs); break;
                case 'doing_it_wrong_run': add_filter('doing_it_wrong_run', $callback, $priority, $acceptedArgs); break;
                case 'edit_form_after_title': add_filter('edit_form_after_title', $callback, $priority, $acceptedArgs); break;
                case 'edit_terms': add_filter('edit_terms', $callback, $priority, $acceptedArgs); break;
                case 'edited_term': add_filter('edited_term', $callback, $priority, $acceptedArgs); break;
                case 'enqueue_block_editor_assets': add_filter('enqueue_block_editor_assets', $callback, $priority, $acceptedArgs); break;
                case 'init': add_filter('init', $callback, $priority, $acceptedArgs); break;
                case 'is_protected_endpoint': add_filter('is_protected_endpoint', $callback, $priority, $acceptedArgs); break;
                case 'load-term.php': add_filter('load-term.php', $callback, $priority, $acceptedArgs); break;
                case 'load_script_translation_file': add_filter('load_script_translation_file', $callback, $priority, $acceptedArgs); break;
                case 'login_init': add_filter('login_init', $callback, $priority, $acceptedArgs); break;
                case 'network_admin_notices': add_filter('network_admin_notices', $callback, $priority, $acceptedArgs); break;
                case 'parse_request': add_filter('parse_request', $callback, $priority, $acceptedArgs); break;
                case 'phpmailer_init': add_filter('phpmailer_init', $callback, $priority, $acceptedArgs); break;
                case 'plugin_action_links': add_filter('plugin_action_links', $callback, $priority, $acceptedArgs); break;
                case 'plugin_loaded': add_filter('plugin_loaded', $callback, $priority, $acceptedArgs); break;
                case 'plugin_row_meta': add_filter('plugin_row_meta', $callback, $priority, $acceptedArgs); break;
                case 'plugins_loaded': add_filter('plugins_loaded', $callback, $priority, $acceptedArgs); break;
                case 'pre_post_update': add_filter('pre_post_update', $callback, $priority, $acceptedArgs); break;
                case 'query': add_filter('query', $callback, $priority, $acceptedArgs); break;
                case 'recovery_mode_email': add_filter('recovery_mode_email', $callback, $priority, $acceptedArgs); break;
                case 'rest_api_init': add_filter('rest_api_init', $callback, $priority, $acceptedArgs); break;
                case 'rest_index_data': add_filter('rest_index_data', $callback, $priority, $acceptedArgs); break;
                case 'safe_style_css': add_filter('safe_style_css', $callback, $priority, $acceptedArgs); break;
                case 'save_post': add_filter('save_post', $callback, $priority, $acceptedArgs); break;
                case 'send_headers': add_filter('send_headers', $callback, $priority, $acceptedArgs); break;
                case 'setup_theme': add_filter('setup_theme', $callback, $priority, $acceptedArgs); break;
                case 'shutdown': add_filter('shutdown', $callback, $priority, $acceptedArgs); break;
                case 'template_redirect': add_filter('template_redirect', $callback, $priority, $acceptedArgs); break;
                case 'transition_post_status': add_filter('transition_post_status', $callback, $priority, $acceptedArgs); break;
                case 'update_footer': add_filter('update_footer', $callback, $priority, $acceptedArgs); break;
                case 'update_option_permalink_structure': add_filter('update_option_permalink_structure', $callback, $priority, $acceptedArgs); break;
                case 'updated_option': add_filter('updated_option', $callback, $priority, $acceptedArgs); break;
                case 'user_has_cap': add_filter('user_has_cap', $callback, $priority, $acceptedArgs); break;
                case 'wp': add_filter('wp', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_cron_recovery': add_filter('wp_ajax_abj404_cron_recovery', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_crossPluginPreview': add_filter('wp_ajax_abj404_crossPluginPreview', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_dismiss_setup_wizard': add_filter('wp_ajax_abj404_dismiss_setup_wizard', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_engine_profiles_delete': add_filter('wp_ajax_abj404_engine_profiles_delete', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_engine_profiles_list': add_filter('wp_ajax_abj404_engine_profiles_list', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_engine_profiles_save': add_filter('wp_ajax_abj404_engine_profiles_save', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_gsc_oauth_callback': add_filter('wp_ajax_abj404_gsc_oauth_callback', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_gsc_revoke': add_filter('wp_ajax_abj404_gsc_revoke', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_load_gsc_section': add_filter('wp_ajax_abj404_load_gsc_section', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_poll_suggestions': add_filter('wp_ajax_abj404_poll_suggestions', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_privacy_delete': add_filter('wp_ajax_abj404_privacy_delete', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_privacy_export': add_filter('wp_ajax_abj404_privacy_export', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_public_maintenance': add_filter('wp_ajax_abj404_public_maintenance', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_redirect_to_pages': add_filter('wp_ajax_abj404_redirect_to_pages', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_refresh_admin_nonces': add_filter('wp_ajax_abj404_refresh_admin_nonces', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_refresh_health_bar': add_filter('wp_ajax_abj404_refresh_health_bar', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_refresh_stats_dashboard': add_filter('wp_ajax_abj404_refresh_stats_dashboard', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_restore_defaults': add_filter('wp_ajax_abj404_restore_defaults', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_run_canary_step': add_filter('wp_ajax_abj404_run_canary_step', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_run_lazy_backfill': add_filter('wp_ajax_abj404_run_lazy_backfill', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_save_uninstall_prefs': add_filter('wp_ajax_abj404_save_uninstall_prefs', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_support_request': add_filter('wp_ajax_abj404_support_request', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_support_request_preview': add_filter('wp_ajax_abj404_support_request_preview', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_toggle_settings_mode': add_filter('wp_ajax_abj404_toggle_settings_mode', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_trash_link': add_filter('wp_ajax_abj404_trash_link', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_update_options': add_filter('wp_ajax_abj404_update_options', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_update_pagination_links': add_filter('wp_ajax_abj404_update_pagination_links', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404_view_logs_for': add_filter('wp_ajax_abj404_view_logs_for', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_abj404getTrendData': add_filter('wp_ajax_abj404getTrendData', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_nopriv_abj404_cron_recovery': add_filter('wp_ajax_nopriv_abj404_cron_recovery', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_nopriv_abj404_poll_suggestions': add_filter('wp_ajax_nopriv_abj404_poll_suggestions', $callback, $priority, $acceptedArgs); break;
                case 'wp_ajax_nopriv_abj404_public_maintenance': add_filter('wp_ajax_nopriv_abj404_public_maintenance', $callback, $priority, $acceptedArgs); break;
                case 'wp_footer': add_filter('wp_footer', $callback, $priority, $acceptedArgs); break;
                case 'wp_head': add_filter('wp_head', $callback, $priority, $acceptedArgs); break;
                case 'wp_initialize_site': add_filter('wp_initialize_site', $callback, $priority, $acceptedArgs); break;
                case 'wp_loaded': add_filter('wp_loaded', $callback, $priority, $acceptedArgs); break;
                case 'wp_page_menu_args': add_filter('wp_page_menu_args', $callback, $priority, $acceptedArgs); break;
                case 'wp_php_error_message': add_filter('wp_php_error_message', $callback, $priority, $acceptedArgs); break;
                case 'wp_privacy_personal_data_erasers': add_filter('wp_privacy_personal_data_erasers', $callback, $priority, $acceptedArgs); break;
                case 'wp_privacy_personal_data_exporters': add_filter('wp_privacy_personal_data_exporters', $callback, $priority, $acceptedArgs); break;
                case 'wp_robots': add_filter('wp_robots', $callback, $priority, $acceptedArgs); break;
                case 'wp_trash_post': add_filter('wp_trash_post', $callback, $priority, $acceptedArgs); break;
                case 'wpmu_new_blog': add_filter('wpmu_new_blog', $callback, $priority, $acceptedArgs); break;
                default: throw new InvalidArgumentException('Unknown WordPress hook ' . esc_html($hook) . '; add a case to GuardedHooks::register.');
            }
        })();
        self::contain($hook, $callback, $priority);
        return true;
    }

    public const SETTINGS_WRITE_HOOK = 'pre_update_option_abj404_settings';

    /**
     * Install the fences and native add witness for one settings write. A failed fence must stop the write, so these
     * callbacks let errors reach the contained entry point that started it.
     *
     * @param callable $enter
     * @param callable $capture
     * @param callable $guardQuery
     * @param callable $observeAdd
     */
    public static function addSettingsWriteFences($enter, $capture, $guardQuery, $observeAdd): void {
        add_filter(self::SETTINGS_WRITE_HOOK, $enter, -PHP_INT_MAX, 3);
        add_filter('pre_update_option', $capture, PHP_INT_MAX, 3);
        add_filter('query', $guardQuery, PHP_INT_MAX, 1);
        add_action('add_option', $observeAdd, -PHP_INT_MAX, 2);
    }

    /**
     * Install the fences and native update witness for consuming one exact cron event.
     *
     * @param callable $enter
     * @param callable $guardQuery
     * @param callable $confirmUpdate
     */
    public static function addCronWriteFences($enter, $guardQuery, $confirmUpdate): void {
        add_filter('pre_update_option', $enter, PHP_INT_MAX, 3);
        add_filter('query', $guardQuery, PHP_INT_MAX, 1);
        add_action('update_option_cron', $confirmUpdate, PHP_INT_MIN, 0);
    }

    /**
     * register_shutdown_function() with containment.
     *
     * @param callable $callback
     * @param mixed ...$arguments
     */
    public static function registerShutdownFunction($callback, ...$arguments): void {
        register_shutdown_function(ABJ404_Solution_GuardedCallback::around($callback, 'shutdown'), ...$arguments);
    }

    /**
     * A callback handed to WordPress as data, whose caller reads WP_Error: REST callback and permission callback,
     * privacy exporter and eraser.
     *
     * @param callable $callback
     * @return array{ABJ404_Solution_GuardedCallback, 'run'}
     */
    public static function errorReturning($callback, string $name): array {
        return ABJ404_Solution_GuardedCallback::around($callback, $name,
            ABJ404_Solution_GuardedCallback::ANSWER_WP_ERROR);
    }

    /**
     * Contain what the bundled shared package registers on its own. Runtime::boot() is where it registers, so
     * ABJ404_Solution_SharedRuntime asks once, right after. One pass over the hook registry, comparing class names.
     *
     * @param string $namespace Class-name prefix of the bundle, with its trailing separator.
     */
    public static function containBundle(string $namespace): void {
        $registries = isset($GLOBALS['wp_filter']) && is_array($GLOBALS['wp_filter']) ? $GLOBALS['wp_filter'] : array();
        foreach ($registries as $hook => $registry) {
            if (!($registry instanceof WP_Hook)) {
                continue;
            }
            foreach ($registry->callbacks as $priority => $entries) {
                foreach ($entries as $entry) {
                    if (strncmp(self::declaringClass($entry['function']), $namespace, strlen($namespace)) === 0) {
                        self::contain((string)$hook, $entry['function'], $priority);
                    }
                }
            }
        }
    }

    /**
     * The class a registered callable belongs to, or '' for a plain function. Loads nothing.
     *
     * @param mixed $callback
     */
    private static function declaringClass($callback): string {
        if ($callback instanceof Closure) {
            $scope = (new ReflectionFunction($callback))->getClosureScopeClass();
            return $scope === null ? '' : $scope->getName();
        }
        if (is_array($callback)) {
            $callback = $callback[0] ?? null;
        }
        if (is_object($callback)) {
            return get_class($callback);
        }
        return is_string($callback) ? $callback : '';
    }

}
