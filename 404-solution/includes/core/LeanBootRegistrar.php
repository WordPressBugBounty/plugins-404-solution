<?php

if (!defined('ABSPATH')) {
    exit;
}

abstract class ABJ404_Solution_LeanHookRegistration {
    /** Released action names used by open admin tabs, PHP callers and diagnostic records. */
    public const RELEASED_AJAX_ACTIONS = array(
        'ajaxUpdatePaginationLinks' => 'abj404_update_pagination_links',
        'ajaxRefreshStatsDashboard' => 'abj404_refresh_stats_dashboard',
        'ajaxRefreshHealthBar' => 'abj404_refresh_health_bar',
        'ajaxRefreshAdminNonces' => 'abj404_refresh_admin_nonces',
        'ajaxRunCanaryStep' => 'abj404_run_canary_step',
        'echoViewLogsFor' => 'abj404_view_logs_for',
        'trashLink' => 'abj404_trash_link',
        'echoRedirectToPages' => 'abj404_redirect_to_pages',
        'updateOptions' => 'abj404_update_options',
    );

    /** @param callable $callback */
    public static function registerHook(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): void {
        (static function () use ($hook, $callback, $priority, $acceptedArgs): void {
            switch ($hook) {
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
                case 'activate_plugin': add_filter('activate_plugin', $callback, $priority, $acceptedArgs); break;
                case 'admin_enqueue_scripts': add_filter('admin_enqueue_scripts', $callback, $priority, $acceptedArgs); break;
                case 'admin_init': add_filter('admin_init', $callback, $priority, $acceptedArgs); break;
                case 'admin_menu': add_filter('admin_menu', $callback, $priority, $acceptedArgs); break;
                case 'before_delete_post': add_filter('before_delete_post', $callback, $priority, $acceptedArgs); break;
                case 'created_term': add_filter('created_term', $callback, $priority, $acceptedArgs); break;
                case 'deactivate_plugin': add_filter('deactivate_plugin', $callback, $priority, $acceptedArgs); break;
                case 'delete_post': add_filter('delete_post', $callback, $priority, $acceptedArgs); break;
                case 'delete_term': add_filter('delete_term', $callback, $priority, $acceptedArgs); break;
                case 'deleted_post': add_filter('deleted_post', $callback, $priority, $acceptedArgs); break;
                case 'edit_form_after_title': add_filter('edit_form_after_title', $callback, $priority, $acceptedArgs); break;
                case 'edit_terms': add_filter('edit_terms', $callback, $priority, $acceptedArgs); break;
                case 'edited_term': add_filter('edited_term', $callback, $priority, $acceptedArgs); break;
                case 'enqueue_block_editor_assets': add_filter('enqueue_block_editor_assets', $callback, $priority, $acceptedArgs); break;
                case 'init': add_filter('init', $callback, $priority, $acceptedArgs); break;
                case 'load-plugins.php': add_filter('load-plugins.php', $callback, $priority, $acceptedArgs); break;
                case 'make_delete_blog': add_filter('make_delete_blog', $callback, $priority, $acceptedArgs); break;
                case 'parse_request': add_filter('parse_request', $callback, $priority, $acceptedArgs); break;
                case 'plugin_locale': add_filter('plugin_locale', $callback, $priority, $acceptedArgs); break;
                case 'plugins_loaded': add_filter('plugins_loaded', $callback, $priority, $acceptedArgs); break;
                case 'pre_option_admin_notification_last_sent': add_filter('pre_option_admin_notification_last_sent', $callback, $priority, $acceptedArgs); break;
                case 'pre_post_update': add_filter('pre_post_update', $callback, $priority, $acceptedArgs); break;
                case 'pre_update_option_cron': add_filter('pre_update_option_cron', $callback, $priority, $acceptedArgs); break;
                case 'rest_api_init': add_filter('rest_api_init', $callback, $priority, $acceptedArgs); break;
                case 'save_post': add_filter('save_post', $callback, $priority, $acceptedArgs); break;
                case 'template_redirect': add_filter('template_redirect', $callback, $priority, $acceptedArgs); break;
                case 'transition_post_status': add_filter('transition_post_status', $callback, $priority, $acceptedArgs); break;
                case 'update_option_permalink_structure': add_filter('update_option_permalink_structure', $callback, $priority, $acceptedArgs); break;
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
                case 'wp_initialize_site': add_filter('wp_initialize_site', $callback, $priority, $acceptedArgs); break;
                case 'wp_page_menu_args': add_filter('wp_page_menu_args', $callback, $priority, $acceptedArgs); break;
                case 'wp_privacy_personal_data_erasers': add_filter('wp_privacy_personal_data_erasers', $callback, $priority, $acceptedArgs); break;
                case 'wp_privacy_personal_data_exporters': add_filter('wp_privacy_personal_data_exporters', $callback, $priority, $acceptedArgs); break;
                case 'wp_robots': add_filter('wp_robots', $callback, $priority, $acceptedArgs); break;
                case 'wp_trash_post': add_filter('wp_trash_post', $callback, $priority, $acceptedArgs); break;
                case 'wp_validate_site_deletion': add_filter('wp_validate_site_deletion', $callback, $priority, $acceptedArgs); break;
                case 'wpmu_new_blog': add_filter('wpmu_new_blog', $callback, $priority, $acceptedArgs); break;
                default: throw new InvalidArgumentException('Unknown WordPress hook ' . esc_html($hook) . '; add a case to LeanHookRegistration::registerHook.');
            }
        })();
        self::contain($hook, $callback, $priority);
    }

    /** @param callable(array<string>, string|null, string): string $callback */
    public static function addPageSuggestionsShortcode($callback): void {
        add_shortcode(ABJ404_SHORTCODE_NAME, self::renderer($callback, 'shortcode ' . ABJ404_SHORTCODE_NAME));
    }

    /** @param callable $callback The WordPress callback to wrap.
     *  @param int|string $priority */
    public static function contain(string $hook, $callback, $priority = 10): void {
        global $wp_filter;
        $registry = is_array($wp_filter) ? ($wp_filter[$hook] ?? null) : null;
        // WordPress stores the original array key. For example, '010' and 10 can be distinct buckets.
        if (!($registry instanceof WP_Hook) || !isset($registry->callbacks[$priority])) {
            return;
        }
        $answer = strpos($hook, ABJ404_Solution_WordPressRequestHooks::ajaxHookName('', true)) === 0
            ? ABJ404_Solution_GuardedCallback::ANSWER_AJAX : ABJ404_Solution_GuardedCallback::ANSWER_FIRST_ARGUMENT;
        foreach ($registry->callbacks[$priority] as $id => $entry) {
            if ($entry['function'] === $callback) {
                $registry->callbacks[$priority][$id]['function'] = ABJ404_Solution_GuardedCallback::around($callback, $hook, $answer);
            }
        }
    }

    /** @param callable $callback A shortcode, block or meta box renderer.
     *  @return array{ABJ404_Solution_GuardedCallback, 'run'} */
    public static function renderer($callback, string $name): array {
        return ABJ404_Solution_GuardedCallback::around($callback, $name, ABJ404_Solution_GuardedCallback::ANSWER_EMPTY_TEXT);
    }
}

/** Return the hook's neutral answer for an interrupted update and propagate ordinary errors. */
// allow-no-test-found: driven end to end by tests/PluginUpdateStraddlingRequestTest.php.
final class ABJ404_Solution_GuardedCallback {
    const ANSWER_FIRST_ARGUMENT = 'first-argument';
    const ANSWER_AJAX = 'ajax';
    const ANSWER_WP_ERROR = 'wp-error';
    const ANSWER_EMPTY_TEXT = 'empty-text';
    private static bool $reported = false;
    /** @var callable The registered callable. No native type: checking it would load the class it names. */
    private $callback;
    private string $entryPoint;
    private string $answer;

    /** @param callable $callback */
    private function __construct($callback, string $entryPoint, string $answer) {
        $this->callback = $callback;
        $this->entryPoint = $entryPoint;
        $this->answer = $answer;
    }

    /** An ordinary array(object, method): plugins that walk $wp_filter read [0], which is fatal on an invokable object.
     *  @param callable $callback
     *  @return array{self, 'run'} */
    public static function around($callback, string $entryPoint, string $answer = self::ANSWER_FIRST_ARGUMENT): array {
        return array(new self($callback, $entryPoint, $answer), 'run');
    }

    /** @param mixed $callback
     *  @return ($callback is callable ? callable : mixed) */
    public static function unwrap($callback) {
        return is_array($callback) && ($callback[0] ?? null) instanceof self ? $callback[0]->callback : $callback;
    }

    /** @param mixed ...$arguments
     *  @return mixed The callback's result or the hook's neutral answer. */
    public function run(...$arguments) {
        try {
            return ($this->callback)(...$arguments);
        } catch (Throwable $error) {
            if (!ABJ404_Solution_ReleaseBoundary::explainsFailure()) {
                throw $error;
            }
            // Record that plugin work stopped. Never the message: it can carry record contents.
            if (!self::$reported && function_exists('abj404_logPhpFallback')) {
                self::$reported = true;
                abj404_logPhpFallback('fatal-handler-fallback', 'The plugin files changed or are incomplete while this '
                    . 'request was running, so "' . $this->entryPoint . '" stopped without finishing: ' . get_class($error)
                    . ' code ' . $error->getCode() . ' at ' . basename($error->getFile()) . ':' . $error->getLine()
                    . '. The next request runs normally; reinstall the plugin if this repeats.');
            }
        }
        if ($this->answer === self::ANSWER_EMPTY_TEXT) {
            return '';
        }
        if ($this->entryPoint === 'pre_update_option_cron') {
            // Keep the stored cron option so a later request can still find unbacked legacy reports.
            return $arguments[1] ?? null;
        }
        if ($this->answer === self::ANSWER_FIRST_ARGUMENT) {
            return $arguments[0] ?? null;
        }
        $message = __('404 Solution was updated while this request was running. Please reload the page and try again.',
            '404-solution');
        if ($this->answer === self::ANSWER_WP_ERROR) {
            return new WP_Error('abj404_updated_during_request', $message, array('status' => 503));
        }
        wp_send_json_error(array('message' => $message), 503);
    }
}

/** Keep a running request on its original release. See docs/adr/mixed-generation-update-boundary.md. */
final class ABJ404_Solution_ReleaseBoundary {
    private static ?string $bootStamp = null;
    private static bool $replaced = false;

    public static function captureAtBoot(): void {
        self::$bootStamp ??= self::currentStamp();
    }

    /** @phpstan-impure Another process replaces the files, so a later call can answer differently. */
    public static function replaced(): bool {
        self::captureAtBoot();
        return self::$replaced = self::$replaced || self::currentStamp() !== self::$bootStamp;
    }

    /** A disappearing bootstrap file must raise a warning without a fatal require_once error. */
    public static function requireOnce(string $file): void {
        if (!self::replaced()) {
            include_once $file;
        }
    }

    /** @phpstan-impure Reads the same files as replaced(). */
    public static function explainsFailure(): bool {
        return self::replaced() || !empty($GLOBALS['abj404_missing_files']);
    }

    private static function currentStamp(): string {
        $mainFile = dirname(__DIR__, 2) . '/404-solution.php';
        clearstatcache(true, $mainFile);
        // The file may vanish between calls. An absent file counts as a replacement.
        $stat = is_file($mainFile) ? @stat($mainFile) : false;
        return is_array($stat) ? $stat['mtime'] . ':' . $stat['size'] . ':' . $stat['ino'] : '';
    }
}

final class ABJ404_Solution_StoredSettingsRow {
    /** The settings form's on/off switches. Their canonical values are the strings '1' and '0'. */
    public const FLAG_SETTINGS = array(
        'debug_mode', 'suggest_cats', 'suggest_tags', 'auto_redirects', 'auto_slugs', 'auto_cats', 'auto_tags',
        'auto_trash_redirect', 'capture_404', 'send_error_logs', 'log_raw_ips', 'redirect_all_requests',
        'update_suggest_url', 'suggest_minscore_enabled', 'auto_trash_junk_urls',
    );

    /** @param array{status:string,value:string}|null $snapshot
     *  @return mixed The committed snapshot as stored, or the option with canonical switches. */
    public static function read(?array $snapshot = null) {
        if ($snapshot !== null) {
            return $snapshot['status'] === 'found'
                ? @unserialize($snapshot['value'], ['allowed_classes' => false]) : null;
        }
        $otherShape = self::cacheHoldsAnotherShape();
        $stored = $otherShape ? false : get_option('abj404_settings');
        // false and '' are answers: a second read could turn one failed read into a different one.
        if ($otherShape || (!is_array($stored) && $stored !== false && $stored !== '')) {
            ABJ404_Solution_ReleaseBoundary::requireOnce(dirname(__DIR__) . '/services/OptionShapeRead.php');
            if (class_exists('ABJ404_Solution_OptionShapeRead', false)) {
                $stored = ABJ404_Solution_OptionShapeRead::arrayValue('abj404_settings');
            }
        }
        return is_array($stored) ? self::canonicalFlags($stored) : $stored;
    }

    /** The object cache must hold the row serialized, as WordPress wrote it. A decoded one there is not the row. */
    private static function cacheHoldsAnotherShape(): bool {
        if (!function_exists('wp_cache_get')) {
            return false;
        }
        $all = wp_cache_get('alloptions', 'options');
        $raw = is_array($all) && array_key_exists('abj404_settings', $all)
            ? $all['abj404_settings'] : wp_cache_get('abj404_settings', 'options');
        return is_array($raw) || is_object($raw);
    }

    /** @param array<mixed, mixed> $settings
     *  @return array<mixed, mixed> With integer and boolean switches canonical. */
    public static function canonicalFlags(array $settings): array {
        foreach (self::FLAG_SETTINGS as $flag) {
            if (isset($settings[$flag]) && (is_int($settings[$flag]) || is_bool($settings[$flag]))) {
                $settings[$flag] = $settings[$flag] ? '1' : '0';
            }
        }
        return $settings;
    }
}

/**
 * Owns saved maintenance pass validation, public eligibility, and the persisted phase order.
 * @phpstan-type LogRetentionPlan array{cap_raw:mixed,bytes_per_row:float|int,target_keep:int,source_rows:int,source_bytes:int}
 * @phpstan-type NGramTermCursor array{type:'category'|'tag'|'complete',after_id:non-negative-int}
 * @phpstan-type MaintenancePass array{version:1,type:'maintenance',id:non-empty-string,
 * created_at:int,updated_at:int,deleted_at:int|null,deadline:int,runs:non-negative-int,
 * phase:string,removed:array<array-key,non-negative-int>,log_plan:LogRetentionPlan|null,manual:bool,
 * duplicate_scan?:array{after_id:non-negative-int,max_id:non-negative-int},last_completed_at?:int|null,
 * log_batch_size?:int<1,1000>,ngram_term_cursor?:NGramTermCursor,retry_after?:non-negative-int}
 */
final class ABJ404_Solution_MaintenanceCheckpoint {
    public const OPTION = 'abj404_maintenance_pass';
    public const PUBLIC_INTERVAL_SECONDS = 172800;
    public const PHASES = [
        'tables', 'schema_insurance', 'logs_age', 'logs_size', 'captured', 'automatic',
        'manual', 'orphaned', 'junk', 'duplicates', 'auto_expiration', 'files',
        'notifications', 'permalinks', 'updates', 'ngram_sync', 'ngram_orphans',
        'rate_limit_transients', 'admin_table_flights', 'abandoned_census_rows', 'canonical_redirects',
        'canonical_logs', 'denorm_backfill', 'destination_sort_keys',
        'url_sort_keys', 'nightly_reconcile', 'internal_links', 'legacy_pages', 'complete',
    ];

    /**
     * @param array<array-key,mixed> $pass
     * @param list<array-key> $phases The phases the caller runs.
     * @phpstan-assert-if-true =MaintenancePass $pass
     */
    public static function isValid(array $pass, array $phases = self::PHASES): bool {
        if (!self::validPassHeader($pass) || !in_array($pass['phase'] ?? null, $phases, true)
                || !is_array($pass['removed'] ?? null)) {
            return false;
        }
        foreach ($pass['removed'] as $count) {
            if (!self::wholeNumberAtLeast($count, 0)) { return false; }
        }
        return (!array_key_exists('duplicate_scan', $pass) || self::validDuplicateScan($pass['duplicate_scan']))
            && (!array_key_exists('ngram_term_cursor', $pass) || self::validNGramTermCursor($pass['ngram_term_cursor']))
            && (!array_key_exists('retry_after', $pass) || self::wholeNumberAtLeast($pass['retry_after'], 0))
            && (!array_key_exists('log_batch_size', $pass) || (self::wholeNumberAtLeast($pass['log_batch_size'], 1)
                && $pass['log_batch_size'] <= 1000))
            && (!isset($pass['last_completed_at']) || self::wholeNumberAtLeast($pass['last_completed_at'], 0))
            && self::storedSizePlanIsValid($pass['log_plan'])
            && (($pass['phase'] === 'complete') === ($pass['deleted_at'] !== null));
    }

    /** @param array<array-key,mixed> $pass */
    private static function validPassHeader(array $pass): bool {
        return ($pass['version'] ?? null) === 1 && ($pass['type'] ?? null) === 'maintenance'
            && is_string($pass['id'] ?? null) && $pass['id'] !== ''
            && isset($pass['created_at'], $pass['updated_at'], $pass['deadline']) && is_int($pass['created_at'])
            && is_int($pass['updated_at']) && is_int($pass['deadline']) && self::wholeNumberAtLeast($pass['runs'] ?? null, 0)
            && array_key_exists('deleted_at', $pass) && ($pass['deleted_at'] === null || is_int($pass['deleted_at']))
            && is_bool($pass['manual'] ?? null) && array_key_exists('log_plan', $pass);
    }

    /** @param array<array-key,mixed>|null $pass Start after 48 hours, or resume a pass after its cooldown. */
    public static function isPublicDue(?array $pass, ?int $now = null): bool {
        $now = $now ?? time(); // allow-direct-time: startup eligibility runs before the Clock service file loads
        if ($pass === null) { return true; }
        if (!self::isValid($pass) || ($pass['retry_after'] ?? 0) > $now) { return false; }
        $completed = $pass['last_completed_at'] ?? $pass['deleted_at'];
        return $pass['phase'] !== 'complete'
            || ($completed !== null && $completed <= $now - self::PUBLIC_INTERVAL_SECONDS);
    }

    /**
     * @param mixed $plan
     * @phpstan-assert-if-true =LogRetentionPlan|null $plan
     */
    public static function storedSizePlanIsValid($plan): bool {
        if ($plan === null) { return true; }
        if (!is_array($plan) || !array_key_exists('cap_raw', $plan)) { return false; }
        $bytesPerRow = $plan['bytes_per_row'] ?? null;
        if ((!is_int($bytesPerRow) && !is_float($bytesPerRow)) || !is_finite($bytesPerRow) || $bytesPerRow <= 0) {
            return false;
        }
        $cap = ABJ404_Solution_ExactInteger::read($plan['cap_raw'], 1);
        return $cap !== null && $cap <= intdiv(PHP_INT_MAX, 1024 * 1000)
            && self::wholeNumberAtLeast($plan['source_rows'] ?? null, 1)
            && self::wholeNumberAtLeast($plan['source_bytes'] ?? null, 1)
            && self::wholeNumberAtLeast($plan['target_keep'] ?? null, 1)
            && ceil($cap * 1024 * 1000 / $bytesPerRow) === (float)$plan['target_keep'];
    }

    /**
     * @param mixed $scan
     * @phpstan-assert-if-true array{after_id:non-negative-int,max_id:non-negative-int} $scan
     */
    public static function validDuplicateScan($scan): bool {
        return is_array($scan) && is_int($scan['after_id'] ?? null) && is_int($scan['max_id'] ?? null)
            && $scan['after_id'] >= 0 && $scan['max_id'] >= $scan['after_id'];
    }

    /**
     * @param mixed $cursor
     * @phpstan-assert-if-true NGramTermCursor $cursor
     */
    public static function validNGramTermCursor($cursor): bool {
        return is_array($cursor) && in_array($cursor['type'] ?? null, ['category', 'tag', 'complete'], true)
            && self::wholeNumberAtLeast($cursor['after_id'] ?? null, 0);
    }

    /** @param mixed $value
     *  @phpstan-assert-if-true int $value */
    private static function wholeNumberAtLeast($value, int $minimum): bool {
        return is_int($value) && $value >= $minimum;
    }
}

// 4.4.2 and 4.4.3 declare this class in includes/core/ExactInteger.php, so a request that booted on them may hold it.
if (!class_exists('ABJ404_Solution_ExactInteger', false)) {
/** Read the whole number the text spells, without truncating fractions or accepting padded values. */
final class ABJ404_Solution_ExactInteger {
    /** @param mixed $value */
    public static function read($value, int $minimum): ?int {
        $text = is_int($value) || is_string($value) || (is_float($value) && is_finite($value)) ? (string)$value : '';
        $number = is_numeric($text) && preg_match('/\A[+-]?[0-9]+\z/', $text) === 1 ? $text + 0 : null;
        // A decimal integer outside the platform's int range is converted to float.
        return is_int($number) && $number >= $minimum ? $number : null;
    }

    /** @param mixed $value */
    public static function readOr($value, int $minimum, int $whenUnreadable): int {
        return self::read($value, $minimum) ?? $whenUnreadable;
    }
}
}

final class ABJ404_Solution_DatabaseSchemaRevision {
    /** Revision 6 converts plugin tables from case-sensitive to case-insensitive collations (KD-492). */
    public const CURRENT = 6;
    /** @param array<mixed,mixed> $options */
    public static function isSettingsStampStale(array $options): bool {
        return !array_key_exists('DB_VERSION', $options) || $options['DB_VERSION'] != ABJ404_VERSION
            || ABJ404_Solution_ExactInteger::readOr($options['DB_SCHEMA_REVISION'] ?? null, 0, 0)
                < self::CURRENT;
    }
}

final class ABJ404_Solution_WordPressRequestHooks {
    public const REST_NAMESPACE = 'abj404/v1';
    public const SYSTEM_PAGE_META = '_abj404_system_page';
    public const QUEUED_REPORT_HOOK = 'abj404_send_queued_report';

    public const AJAX_ACTIONS = array(
        'abj404_update_pagination_links', 'abj404_refresh_stats_dashboard', 'abj404_refresh_health_bar',
        'abj404_refresh_admin_nonces', 'abj404_run_lazy_backfill', 'abj404_run_canary_step', 'abj404_view_logs_for',
        'abj404_trash_link', 'abj404_redirect_to_pages', 'abj404_update_options', 'abj404getTrendData',
        'abj404_crossPluginPreview', 'abj404_dismiss_setup_wizard',
        'abj404_load_gsc_section', 'abj404_gsc_oauth_callback', 'abj404_gsc_revoke',
        'abj404_poll_suggestions', 'abj404_public_maintenance', 'abj404_engine_profiles_list',
        'abj404_engine_profiles_save', 'abj404_engine_profiles_delete', 'abj404_toggle_settings_mode',
        'abj404_restore_defaults', 'abj404_privacy_export', 'abj404_privacy_delete', 'abj404_support_request',
        'abj404_support_request_preview', self::SURVEY_ACTION, self::SHARED_CRON_RECOVERY_ACTION,
    );
    public const AJAX_NOPRIV_ACTIONS = array('abj404_poll_suggestions', 'abj404_public_maintenance');
    public const SURVEY_ACTION = 'abj404_save_uninstall_prefs';
    public const SHARED_CRON_RECOVERY_ACTION = 'abj404_cron_recovery';

    /** @param mixed $event Native WordPress cron event. */
    public static function legacyQueuedReportId($event): ?string {
        $args = is_array($event) ? ($event['args'] ?? null) : null;
        $uuid = is_array($args) && count($args) === 1 ? ($args[0] ?? null) : null;
        return is_string($uuid) && self::isLegacyQueuedReportId($uuid) ? $uuid : null;
    }

    public static function isLegacyQueuedReportId(string $uuid): bool {
        return preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $uuid) === 1;
    }

    public static function ajaxHookName(string $action, bool $loggedIn): string {
        return ($loggedIn ? 'wp_ajax_' : 'wp_ajax_nopriv_') . $action;
    }

    /** Gutenberg uses this metadata on core REST routes as well as in the editor. */
    public static function registerExclusionMeta(): void {
        register_post_meta('', '_abj404_exclude', array(
            'show_in_rest' => true, 'single' => true,
            'type' => 'string', 'default' => '',
            'auth_callback' => static function (): bool { return current_user_can('edit_posts'); },
            'sanitize_callback' => array(self::class, 'sanitizeExclusion'),
        ));
    }

    /** @param mixed $value */
    public static function sanitizeExclusion($value): string {
        return $value === '1' ? '1' : '';
    }

    public static function systemPageId(): int {
        $pages = get_posts(array(
            'post_type' => 'page', 'post_status' => array('publish', 'draft', 'private'),
            'meta_key' => self::SYSTEM_PAGE_META, 'meta_value' => '1',
            'posts_per_page' => 1, 'fields' => 'ids',
            'no_found_rows' => true, 'cache_results' => false,
        ));
        return !empty($pages) && is_array($pages) ? (int) $pages[0] : 0;
    }
}
