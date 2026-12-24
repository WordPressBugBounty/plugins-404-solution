<?php


if (!defined('ABSPATH')) {
    exit;
}

/*
	Plugin Name: 404 Solution
	Plugin URI:  https://www.ajexperience.com/404-solution/
	Description: The smartest 404 plugin - uses intelligent matching and spell-checking to find what visitors were actually looking for, not just redirect to homepage
	Author:      Aaron J
	Author URI:  https://www.ajexperience.com/404-solution/

	Version: 4.4.4
	Requires at least: 5.0
	Requires PHP: 7.4

	License: GPL-3.0-or-later
	License URI: https://www.gnu.org/licenses/gpl-3.0.html
	Domain Path: /languages
	Text Domain: 404-solution

	This program is free software; you can redistribute it and/or modify
	it under the terms of the GNU General Public License as published by
	the Free Software Foundation; either version 2 of the License, or
	(at your option) any later version.

	This program is distributed in the hope that it will be useful,
	but WITHOUT ANY WARRANTY; without even the implied warranty of
	MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
	GNU General Public License for more details.

	You should have received a copy of the GNU General Public License
	along with this program; if not, write to the Free Software
	Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA  02110-1301  USA
*/

// Guard constant definitions so unit tests (and unusual loaders) can define them first.
if (!defined('ABJ404_PP')) {
	define('ABJ404_PP', 'abj404_solution');
}
if (!defined('ABJ404_FILE')) {
	define('ABJ404_FILE', __FILE__);
}
if (!defined('ABJ404_PATH')) {
	define('ABJ404_PATH', plugin_dir_path(ABJ404_FILE));
}
if (!defined('ABJ404_URL')) { define('ABJ404_URL', plugin_dir_url(ABJ404_FILE)); }
if (!defined('ABJ404_NAME')) { define('ABJ404_NAME', plugin_basename(ABJ404_FILE)); }
if (!defined('ABJ404_PLUGIN_NAME')) { define('ABJ404_PLUGIN_NAME', '404 Solution'); }
if (!defined('ABJ404_SHORTCODE_NAME')) { define('ABJ404_SHORTCODE_NAME', 'abj404_solution_page_suggestions'); }

// Keep the identifiers available to scripts using wp eval and to the lean
// Plugins screen. Loader.php still defines them for standalone callers. The
// values are written in both files because a third, shared file would be one
// more include on every public request. ConstantsDefinitionTest fails when the
// two copies differ (these and the URL and name constants above).
if (!defined('ABJ404_TRASH_FILTER')) { define('ABJ404_TRASH_FILTER', -1); }
if (!defined('ABJ404_HANDLED_FILTER')) { define('ABJ404_HANDLED_FILTER', -2); }
if (!defined('ABJ404_STATUS_MANUAL')) { define('ABJ404_STATUS_MANUAL', 1); }
if (!defined('ABJ404_STATUS_AUTO')) { define('ABJ404_STATUS_AUTO', 2); }
if (!defined('ABJ404_STATUS_CAPTURED')) { define('ABJ404_STATUS_CAPTURED', 3); }
if (!defined('ABJ404_STATUS_IGNORED')) { define('ABJ404_STATUS_IGNORED', 4); }
if (!defined('ABJ404_STATUS_LATER')) { define('ABJ404_STATUS_LATER', 5); }
if (!defined('ABJ404_STATUS_REGEX')) { define('ABJ404_STATUS_REGEX', 6); }
if (!defined('ABJ404_STATUS_TRASH')) { define('ABJ404_STATUS_TRASH', 0); }
if (!defined('ABJ404_TYPE_404_DISPLAYED')) { define('ABJ404_TYPE_404_DISPLAYED', 0); }
if (!defined('ABJ404_TYPE_POST')) { define('ABJ404_TYPE_POST', 1); }
if (!defined('ABJ404_TYPE_CAT')) { define('ABJ404_TYPE_CAT', 2); }
if (!defined('ABJ404_TYPE_TAG')) { define('ABJ404_TYPE_TAG', 3); }
if (!defined('ABJ404_TYPE_EXTERNAL')) { define('ABJ404_TYPE_EXTERNAL', 4); }
if (!defined('ABJ404_TYPE_HOME')) { define('ABJ404_TYPE_HOME', 5); }

// Content-addressed release marker compiled into the earliest boot file.
// DiagnosticModuleManifestTest recomputes it from every covered PHP module.
if (!defined('ABJ404_DIAGNOSTIC_BUILD_ID')) {
 define('ABJ404_DIAGNOSTIC_BUILD_ID', '43faadb69891ec95bcd6a2fdc8d25eb06ae2f8ff');
}

// The plugin version is read from this file's own header (single source of
// truth) and is defined HERE rather than in Loader.php because the
// post-upgrade opcache guard below needs it before any other plugin file
// loads. Loader.php keeps its own guarded define for loaders that reach it
// without going through this entry point; it becomes a no-op in normal boots.
// get_file_data() reads from disk, so the version is correct even when this
// entry point is itself being served from stale bytecode.
if (!defined('ABJ404_VERSION') && function_exists('get_file_data')) {
	$abj404_header = get_file_data(ABJ404_FILE, array('Version' => 'Version'));
	define('ABJ404_VERSION', isset($abj404_header['Version']) ? $abj404_header['Version'] : '');
	// The release number compiled into this bytecode. A PHP opcode cache that kept an older copy of this file reads a
	// different number from the header on disk. lint-boot-cost.php keeps the literal equal to the header above.
	$abj404_entry_is_stale = !empty($abj404_header['Version']) && $abj404_header['Version'] !== '4.4.4';
	// No release number to read: the file on disk is cut short, so no other plugin file can be trusted either.
	$abj404_entry_is_cut_short = empty($abj404_header['Version']);
	unset($abj404_header);
}

/** Check the stamp before linking any plugin classes; only a new version can need an invalidation. */
if (!function_exists('abj404_check_opcache_at_boot')) {
    function abj404_check_opcache_at_boot(bool $entryIsStale = false): void {
        if ($entryIsStale) {
            require_once __DIR__ . '/includes/root-boot/OpcacheUpgradeGuard.php';
            // A cached copy of that file from an older release has no such function.
            if (function_exists('abj404_opcache_flush_stale_entry')) {
                abj404_opcache_flush_stale_entry();
            }
            return;
        }

        // A WordPress install replaces the plugin folder, and a PHP that did not run it can keep serving its old copy
        // of any file for revalidate_freq seconds. Until that has passed, this request re-checks every file it
        // includes. $timestart is core's own request clock, set before any plugin loads.
        $freq = (int) ini_get('opcache.revalidate_freq');
        if ($freq > 0 && is_float($GLOBALS['timestart'] ?? null)
            && (int) $GLOBALS['timestart'] <= (int) filemtime(dirname(__DIR__)) + $freq
            && is_file(__DIR__ . '/includes/vendor-prefixed/forethought/wp-plugin-shared/lib/Capability/PhpRuntime.php')) {
            require_once __DIR__ . '/includes/vendor-prefixed/forethought/wp-plugin-shared/lib/Capability/PhpRuntime.php';
            \ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime::setIni(
                array('directive' => 'opcache.revalidate_freq', 'value' => '0'));
        }

        $option = defined('ABJ404_OPCACHE_VERSION_OPTION') ? ABJ404_OPCACHE_VERSION_OPTION : 'abj404_opcache_version';
        $stamp = function_exists('get_site_option') ? get_site_option($option, '') : null;
        if ($stamp !== null && defined('ABJ404_VERSION') && $stamp === ABJ404_VERSION) {
            $GLOBALS['abj404_opcache_boot_stamp'] = $stamp;
            return;
        }

        require_once __DIR__ . '/includes/root-boot/OpcacheUpgradeGuard.php';
        $result = abj404_opcache_refresh_after_upgrade(is_string($stamp) ? $stamp : null);
        // A cached copy of that file from 4.3.6 can refresh but has no result handler.
        if (function_exists('abj404_opcache_guard_result')) {
            abj404_opcache_guard_result($result);
        }
    }
}

if (!empty($abj404_entry_is_stale) || !empty($abj404_entry_is_cut_short)) {
    // Files of two releases must never be linked into one request: drop this cache's copies, then let this request
    // finish without the plugin. The shortcode stays registered so a page never shows its raw tag. A cut-short file
    // is mid-write, so nothing is loaded to flush it.
    if (!empty($abj404_entry_is_stale)) {
        abj404_check_opcache_at_boot(true);
    }
    add_shortcode(ABJ404_SHORTCODE_NAME, '__return_empty_string');
    return;
}
abj404_check_opcache_at_boot();
require_once __DIR__ . '/includes/core/LeanBootRegistrar.php';

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

/** Read the committed maintenance checkpoint before the full database services load. */
// Conditional so PHP does not hoist it: no plugin class may exist before the opcache guard above has run.
if (!class_exists('ABJ404_Solution_CommittedMaintenanceCheckpoint', false)) {
final class ABJ404_Solution_CommittedMaintenanceCheckpoint {
    /**
     * Bypass the option cache: a worker can exit after the SQL write but before invalidating an older completion.
     * @return array<array-key,mixed>|null Null only when the committed row is absent.
     */
    public static function read(): ?array {
        global $wpdb;
        $table = $wpdb->options ?? '';
        if (!is_string($table) || $table === '') { $table = ABJ404_Solution_OptionsTableLocator::currentSiteTable($wpdb); }
        if (preg_match('/\A[A-Za-z0-9_]+\z/', $table) !== 1) {
            throw new UnexpectedValueException('The current site options table is unavailable for maintenance admission.');
        }
        $previous = is_object($wpdb) && method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : null;
        try {
            // WordPress 5.0 leaves numbered string placeholders unquoted, so keep backticks around the validated identifier.
            // DAO-bypass-approved: read the committed pass and own the error report, even when error_log is disabled.
            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT option_value FROM `%2$s` WHERE option_name = %s LIMIT 1',
                ABJ404_Solution_MaintenanceCheckpoint::OPTION, $table
            ), ARRAY_A);
            if (!empty($wpdb->last_error)) {
                throw new UnexpectedValueException('Maintenance pass query failed: ' . esc_html($wpdb->last_error));
            }
        } finally {
            if ($previous !== null) { $wpdb->suppress_errors($previous); }
        }
        if ($row === null) { return null; }
        $stored = is_array($row) ? (array_change_key_case($row, CASE_LOWER)['option_value'] ?? null) : null;
        if (!is_string($stored)) { throw new UnexpectedValueException('Maintenance pass query returned no string option value.'); }
        $pass = json_decode($stored, true);
        if (!is_array($pass)) {
            throw new UnexpectedValueException('Maintenance pass JSON is unreadable: ' . esc_html(json_last_error_msg()));
        }
        return $pass;
    }
}
}

/**
 * Decides when a WordPress hook needs the plugin.
 *
 * The application waits behind abj404_full_boot() (includes/root-boot/FullBoot.php) until an owned page,
 * route, action, command or lifecycle event needs it. WordPress menu and editor integrations register
 * independently, and an unrelated core screen or REST request never needs the application to render.
 *
 * The rules that keep this file lean are the boot-cost rules (docs/boot-cost-rules.md), checked at commit by
 * BootCostLintTest: no top-level require of anything but the lean files, no construction of a plugin class here, and
 * every callback below loads code only inside its own body, after its gate.
 */
if (!class_exists('ABJ404_Solution_LeanBootRegistrar', false)) {
final class ABJ404_Solution_LeanBootRegistrar {

    /** @var array<string, float> AJAX times sampled before authenticated dispatch. */
    private static array $ajaxBootTimes = array();

    /** Actions that a content or permalink change fires; each one starts the full boot (it registers the real handlers). */
    public const CONTENT_ACTIONS = array(
        'pre_post_update', 'before_delete_post', 'wp_trash_post', 'delete_post', 'deleted_post',
        'edited_term', 'edit_terms', 'delete_term',
        'update_option_permalink_structure',
    );

    /** Unrelated PHP class lookups never reach our classmap or the boot capture guard. */
    public static function autoload(string $class): void {
        if (strncasecmp($class, 'ABJ404_Solution', strlen('ABJ404_Solution')) !== 0
                && strncasecmp($class, 'ABJ_404_Solution', strlen('ABJ_404_Solution')) !== 0) {
            return;
        }
        if (!function_exists('abj404_autoloader') && !ABJ404_Solution_ReleaseBoundary::replaced()) {
            self::prepareBootstrap();
        }
        if (function_exists('abj404_autoloader')) {
            abj404_autoloader($class);
        }
    }

    /** Arm capture before opening the first application file. */
    private static function prepareBootstrap(): void {
        static $preparing = false;
        if ($preparing || function_exists('abj404_autoloader')) {
            return;
        }
        $preparing = true;
        ABJ404_Solution_ReleaseBoundary::requireOnce(__DIR__ . '/includes/core/PhpErrorLogFallback.php');
        ABJ404_Solution_ReleaseBoundary::requireOnce(__DIR__ . '/includes/core/BootCapture.php');
        if (class_exists('ABJ404_Solution_BootCapture', false)) {
            ABJ404_Solution_BootCapture::arm();
        }
        ABJ404_Solution_ReleaseBoundary::requireOnce(__DIR__ . '/includes/root-boot/Autoloader.php');
    }

    /**
     * Register the lean hooks, and start the full boot now when the request is already known to be ours.
     *
     * @return void
     */
    public static function register(): void {
        $doingAjax = function_exists('wp_doing_ajax') && wp_doing_ajax();
        if ($doingAjax) {
            self::$ajaxBootTimes['boot_plugin_entry'] = microtime(true);
            $sampleBootTime = static function (): void {
                self::$ajaxBootTimes[(string)current_action()] = microtime(true);
            };
            ABJ404_Solution_LeanHookRegistration::registerHook('plugins_loaded', $sampleBootTime, PHP_INT_MIN, 0);
            ABJ404_Solution_LeanHookRegistration::registerHook('init', $sampleBootTime, PHP_INT_MIN, 0);
            ABJ404_Solution_LeanHookRegistration::registerHook('admin_init', $sampleBootTime, PHP_INT_MIN, 0);
        }
        ABJ404_Solution_LeanHookRegistration::registerHook('pre_update_option_cron',
            array(self::class, 'preserveRemovedReportEvents'), 10, 2);
        ABJ404_Solution_LeanHookRegistration::registerHook('init', array(self::class, 'registerSuggestionsBlock'), 5, 0);
        ABJ404_Solution_LeanHookRegistration::registerHook('plugin_locale', array(self::class, 'overridePluginLocale'), 999, 2);
        ABJ404_Solution_LeanHookRegistration::registerHook('pre_option_admin_notification_last_sent',
            array(self::class, 'onLegacyDigestOption'), 10, 1);
        ABJ404_Solution_LeanHookRegistration::addPageSuggestionsShortcode(array(self::class, 'renderShortcode'));
        // Every gate that boots the plugin needs the bundled library. A damaged install without it can serve none of
        // them, so the full boot decides now and shows the degraded admin page naming what to restore. The shortcode is
        // registered first so that visitors then see nothing instead of its tag. A file stat, so nothing is loaded.
        if (!is_file(__DIR__ . '/includes/vendor-prefixed/forethought/wp-plugin-shared/lib/Input/RequestInput.php')) {
            self::bootFully();
            return;
        }
        ABJ404_Solution_LeanHookRegistration::registerHook('rest_api_init',
            array('ABJ404_Solution_WordPressRequestHooks', 'registerExclusionMeta'), 10, 0);
        ABJ404_Solution_LeanHookRegistration::registerHook('wp_privacy_personal_data_exporters',
            array('ABJ404_Solution_Privacy', 'registerExporter'));
        ABJ404_Solution_LeanHookRegistration::registerHook('wp_privacy_personal_data_erasers',
            array('ABJ404_Solution_Privacy', 'registerEraser'));
        if (defined('WP_CLI') && WP_CLI) {
            ABJ404_Solution_LeanHookRegistration::registerHook('init', array(self::class, 'registerCliCommand'), 1, 0);
        }
        if (function_exists('is_admin') && is_admin()) {
            ABJ404_Solution_LeanHookRegistration::registerHook('init', array(self::class, 'registerAdminEditor'), 0, 0);
        }

        if ($doingAjax) {
            ABJ404_Solution_LeanHookRegistration::registerHook('admin_init', array(self::class, 'registerAjaxBoot'), PHP_INT_MAX, 0);
        } elseif (self::versionStampLags()) {
            self::bootFully();
            return;
        }

        self::registerLifecycleBoot();
        if (function_exists('is_admin') && is_admin() && !$doingAjax) {
            ABJ404_Solution_LeanHookRegistration::registerHook('admin_menu', array(self::class, 'onAdminMenu'), PHP_INT_MIN, 0);
            ABJ404_Solution_LeanHookRegistration::registerHook('load-plugins.php',
                array('ABJ404_Solution_WordPress_Connector', 'registerPluginsScreen'), 10, 0);
            ABJ404_Solution_LeanHookRegistration::registerHook('admin_init', array(self::class, 'onPrivacyAdminInit'), 10, 0);
        }
        ABJ404_Solution_LeanHookRegistration::registerHook('parse_request', array(self::class, 'onBenchmarkRequest'), PHP_INT_MIN, 0);
        ABJ404_Solution_LeanHookRegistration::registerHook('template_redirect', array(self::class, 'onTemplateRedirect'), PHP_INT_MIN, 0);
        ABJ404_Solution_LeanHookRegistration::registerHook('rest_api_init', array(self::class, 'onRestApiInit'), PHP_INT_MIN, 0);
        ABJ404_Solution_LeanHookRegistration::registerHook('wp_robots', array(self::class, 'onRobots'), PHP_INT_MIN, 1);
        self::registerContentBoot();
        ABJ404_Solution_LeanHookRegistration::registerHook('wp_page_menu_args', array(self::class, 'onPageMenuArgs'));
        self::registerCronBoot();
    }

    /** Content changes boot the plugin so its caches and automatic redirects follow them. */
    private static function registerContentBoot(): void {
        foreach (self::CONTENT_ACTIONS as $hook) {
            ABJ404_Solution_LeanHookRegistration::registerHook($hook, array(self::class, 'bootOnAction'), PHP_INT_MIN, 0);
        }
        ABJ404_Solution_LeanHookRegistration::registerHook('transition_post_status',
            array(self::class, 'bootOnPostTransition'), PHP_INT_MIN, 3);
        ABJ404_Solution_LeanHookRegistration::registerHook('save_post', array(self::class, 'bootOnPostSave'), PHP_INT_MIN, 3);
        ABJ404_Solution_LeanHookRegistration::registerHook('created_term', array(self::class, 'bootOnTermCreate'), PHP_INT_MIN, 3);
    }

    /** Listen for the plugin's cron events only where this request can run one. */
    private static function registerCronBoot(): void {
        $doingCron = function_exists('wp_doing_cron') && wp_doing_cron();
        if ($doingCron) {
            ABJ404_Solution_LeanHookRegistration::registerHook('init', array(self::class, 'retireCronStall'), 0, 0);
        }
        // ALTERNATE_WP_CRON (wp-cron.php inside a visit) and wp cron event run define DOING_CRON after plugins load.
        if ($doingCron || (defined('WP_CLI') && WP_CLI) || (defined('ALTERNATE_WP_CRON') && ALTERNATE_WP_CRON)) {
            foreach (self::cronHookNames() as $hook) {
                ABJ404_Solution_LeanHookRegistration::registerHook($hook, array(self::class, 'bootOnAction'), PHP_INT_MIN, 0);
                // Retires a recorded stall when DOING_CRON arrived too late for the init observer above.
                ABJ404_Solution_LeanHookRegistration::registerHook($hook,
                    array('ABJ404_Solution_CronDispatchStallEvidence', 'observeRequest'), PHP_INT_MIN, 0);
            }
        }
    }

    /**
     * A cron request proves WP-Cron dispatch works, so a recorded stall is retired. One option read first, so an
     * ordinary cron run loads no further plugin file. The name is a literal because reading the owning class's
     * constant would load it; CronDispatchStallEvidenceTest records a stall under that constant.
     */
    public static function retireCronStall(): void {
        if (get_option('abj404_cron_dispatch_stall_observed', false) !== false) {
            ABJ404_Solution_CronDispatchStallEvidence::observeRequest();
        }
    }

    /**
     * Preserve pending reports when WordPress removes their dispatch events.
     * @param mixed $next
     * @param mixed $previous
     * @return mixed
     */
    public static function preserveRemovedReportEvents($next, $previous) {
        if (!is_array($next) || !is_array($previous)) {
            return $next;
        }
        $hook = ABJ404_Solution_WordPressRequestHooks::QUEUED_REPORT_HOOK;
        foreach ($previous as $when => $hooks) {
            $events = is_array($hooks) ? ($hooks[$hook] ?? null) : null;
            if (!is_array($events)) {
                continue;
            }
            $nextHooks = $next[$when] ?? null;
            $remaining = is_array($nextHooks) ? ($nextHooks[$hook] ?? null) : null;
            foreach (array_diff_key($events, is_array($remaining) ? $remaining : []) as $event) {
                if (ABJ404_Solution_WordPressRequestHooks::legacyQueuedReportId($event) !== null) {
                    return ABJ404_Solution_DatabaseUpgradeLegacyReports::preserveRemovedEvents($next, $previous);
                }
            }
        }
        return $next;
    }

    /**
     * The plugin's cron hooks as data (includes/data/cron-listeners.php), read the same way by the full boot.
     *
     * @return array{listeners: array<string, array{0: string, 1: int}>, runtimeHooks: array<int, string>}
     */
    public static function cronHooks(): array {
        if (ABJ404_Solution_ReleaseBoundary::replaced()) {
            return array('listeners' => array(), 'runtimeHooks' => array());
        }
        $data = require __DIR__ . '/includes/data/cron-listeners.php';
        $rows = is_array($data) && is_array($data['listeners'] ?? null) ? $data['listeners'] : array();
        $names = is_array($data) && is_array($data['runtimeHooks'] ?? null) ? $data['runtimeHooks'] : array();
        $listeners = array();
        foreach ($rows as $hook => $row) {
            if (is_string($hook) && is_array($row) && is_string($row[0] ?? null) && is_int($row[1] ?? null)) {
                $listeners[$hook] = array($row[0], $row[1]);
            }
        }
        return array(
            'listeners' => $listeners,
            'runtimeHooks' => array_values(array_filter($names, 'is_string')),
        );
    }

    /** @return array<int, string> Every cron hook of ours, listener rows and runtime hooks. */
    private static function cronHookNames(): array {
        $hooks = self::cronHooks();
        return array_merge(array_keys($hooks['listeners']), $hooks['runtimeHooks']);
    }

    /** A site or plugin lifecycle event starts the app before the actual handler's priority. */
    private static function registerLifecycleBoot(): void {
        ABJ404_Solution_LeanHookRegistration::registerHook('activate_plugin', array(self::class, 'bootOnPluginLifecycle'), PHP_INT_MIN, 1);
        ABJ404_Solution_LeanHookRegistration::registerHook('deactivate_plugin', array(self::class, 'bootOnPluginLifecycle'), PHP_INT_MIN, 1);
        if (is_multisite()) {
            $modern = function_exists('wp_initialize_site');
            $boot = array(self::class, 'bootOnAction');
            if ($modern) {
                ABJ404_Solution_LeanHookRegistration::registerHook('wp_initialize_site', $boot, PHP_INT_MIN, 0);
                // Start the shared job before core collects the tables it will remove.
                ABJ404_Solution_LeanHookRegistration::registerHook('wp_validate_site_deletion', $boot, PHP_INT_MIN, 0);
            } else {
                ABJ404_Solution_LeanHookRegistration::registerHook('wpmu_new_blog', $boot, PHP_INT_MIN, 0);
                ABJ404_Solution_LeanHookRegistration::registerHook('make_delete_blog', $boot, PHP_INT_MIN, 0);
            }
        }
    }

    public static function bootOnPluginLifecycle(string $plugin): void {
        if ($plugin === ABJ404_NAME) {
            self::bootFully();
        }
    }

    /** WP-CLI reflects the command class for discovery and starts the app when it invokes a subcommand. */
    public static function registerCliCommand(): void {
        \WP_CLI::add_command('abj404', 'ABJ404_Solution_WPCLICommands', array(
            'before_invoke' => array(self::class, 'bootFully'),
        ));
    }

    /** Only the editors use the exclusion controls and their admin form handlers. */
    public static function registerAdminEditor(): void {
        if (in_array($GLOBALS['pagenow'] ?? '', array('post.php', 'post-new.php', 'term.php', 'edit-tags.php'), true)) {
            ABJ404_Solution_PostEditorIntegration::init();
        }
        $postId = ($GLOBALS['pagenow'] ?? '') === 'post.php' ? RequestInput::query()->int('post') : null;
        if ($postId !== null && $postId > 0
                && get_post_meta($postId, ABJ404_Solution_WordPressRequestHooks::SYSTEM_PAGE_META, true) === '1') {
            ABJ404_Solution_LeanHookRegistration::registerHook('edit_form_after_title',
                array('ABJ404_Solution_SystemPageNotices', 'showEditorNotice'));
            ABJ404_Solution_LeanHookRegistration::registerHook('enqueue_block_editor_assets',
                array('ABJ404_Solution_SystemPageNotices', 'enqueueBlockEditorNotice'));
        }
    }

    /**
     * WordPress has set its plugin page slug and is about to register menu capabilities.
     * The app must be ready for the plugin page before core checks access or fires admin_init.
     */
    public static function onAdminMenu(): void {
        if (!empty($GLOBALS['abj404_full_boot_started'])) {
            return;
        }
        if (($GLOBALS['plugin_page'] ?? null) === ABJ404_PP
                && in_array($GLOBALS['pagenow'] ?? '', array('admin.php', 'options-general.php'), true)) {
            self::bootFully();
            return;
        }

        if (!self::showsSettingsLink()) {
            return;
        }
        $settings = ABJ404_Solution_StoredSettingsRow::read();
        $options = is_array($settings) ? $settings : array();
        $threshold = $options['admin_notification'] ?? 0;
        // The optional count badge is the plugin's own work. Core list screens already skip this count.
        if (is_numeric($threshold) && $threshold > 0 && !self::isCoreAdminList()) {
            self::bootFully();
            return;
        }

        // A direct link keeps WordPress navigation available without the destination's page callback.
        if (($options['menuLocation'] ?? '') === 'settingsLevel') {
            $GLOBALS['abj404_settingsPageName'] = add_menu_page(ABJ404_PLUGIN_NAME, ABJ404_PLUGIN_NAME, 'manage_options',
                'admin.php?page=' . ABJ404_PP);
        } else {
            $GLOBALS['abj404_settingsPageName'] = add_submenu_page('options-general.php', ABJ404_PLUGIN_NAME, ABJ404_PLUGIN_NAME,
                'manage_options', 'options-general.php?page=' . ABJ404_PP);
        }
    }

    /** Core list screens do not need a captured-404 menu count. */
    private static function isCoreAdminList(): bool {
        return is_admin() && in_array($GLOBALS['pagenow'] ?? '', array(
            'edit.php', 'upload.php', 'users.php', 'edit-comments.php', 'edit-tags.php',
            'link-manager.php', 'plugins.php', 'plugin-install.php', 'themes.php', 'theme-install.php',
            'sites.php', 'site-users.php', 'site-themes.php', 'export-personal-data.php', 'erase-personal-data.php',
        ), true);
    }

    /**
     * The access policy's answer for a settings link, for requests that must not load the policy. Core shows the
     * link to manage_options users only (delegates get it on the plugin's own screens), and for such a user
     * PluginAdminAccessPolicy::isPluginAdmin() is the filtered true (PluginLogicCapabilityFilterTest compares them).
     */
    public static function showsSettingsLink(): bool {
        return current_user_can('manage_options') && (bool) apply_filters('abj404_userIsPluginAdmin', true);
    }

    /** Only the privacy policy screens display these suggested paragraphs. */
    public static function onPrivacyAdminInit(): void {
        if (empty($GLOBALS['abj404_full_boot_started'])
                && in_array($GLOBALS['pagenow'] ?? '', array('options-privacy.php', 'privacy-policy-guide.php'), true)) {
            ABJ404_Solution_Privacy::addPrivacyPolicyContent();
        }
    }

    /**
     * Keep get_option() readers of the released standalone timestamp on the latest accepted email.
     * @param mixed $value A preceding filter's answer, or false to let WordPress read the old row.
     * @return mixed
     */
    public static function onLegacyDigestOption($value) {
        return $value === false ? ABJ404_Solution_OptionShapeRead::scalar('abj404_admin_notification_last_sent') : $value;
    }

    /** Let WordPress dispatch its exact AJAX action and the existing handler verify permission and nonce. */
    public static function registerAjaxBoot(): void {
        // Register only the active namespace. A signed-in action named nopriv_... can otherwise match a public hook.
        $loggedIn = is_user_logged_in();
        // A WordPress update replaces this plugin's directory. Keep the previous admin tab working for one day.
        if ($loggedIn && is_float($GLOBALS['timestart'] ?? null)
            && (int) $GLOBALS['timestart'] <= (int) filemtime(__DIR__) + DAY_IN_SECONDS) {
            ABJ404_Solution_ReleaseBoundary::requireOnce(
                __DIR__ . '/includes/vendor-prefixed/forethought/wp-plugin-shared/lib/Input/RequestInput.php');
            if (class_exists(\ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput::class, false)) {
                // Another plugin can own a released name. Leave its existing WordPress hook in control.
                $renamed = array_filter(ABJ404_Solution_LeanHookRegistration::RELEASED_AJAX_ACTIONS,
                    static fn(string $released): bool => !has_action(ABJ404_Solution_WordPressRequestHooks::ajaxHookName($released, true)),
                    ARRAY_FILTER_USE_KEY);
                \ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput::renameAjaxAction($renamed);
            }
        }
        $actions = $loggedIn ? ABJ404_Solution_WordPressRequestHooks::AJAX_ACTIONS
            : array_merge(ABJ404_Solution_WordPressRequestHooks::AJAX_NOPRIV_ACTIONS,
                array(ABJ404_Solution_WordPressRequestHooks::SHARED_CRON_RECOVERY_ACTION));
        foreach ($actions as $action) {
            $hook = ABJ404_Solution_WordPressRequestHooks::ajaxHookName($action, $loggedIn);
            ABJ404_Solution_LeanHookRegistration::registerHook($hook, array(self::class, 'bootOnAjaxAction'), PHP_INT_MIN, 0);
        }
    }

    /** Let dispatch continue to the real handler, including when it belongs to another plugin. */
    public static function bootOnAjaxAction(): void {
        $hook = (string)current_action();
        self::bootFully();
        // Remove the bootstrap after the handlers are attached to the running WP_Hook.
        remove_action($hook, array(self::class, 'bootOnAjaxAction'), PHP_INT_MIN);
        if (!has_action($hook)) {
            if (ABJ404_Solution_ReleaseBoundary::replaced()) {
                // The guard wrapped around this callback turns this into the AJAX reload guidance.
                throw new RuntimeException('The release was replaced before the AJAX handler could load.');
            }
            // WordPress answers 400 when the action has no handler.
            wp_die('0', 400);
        }
        if (!empty($GLOBALS['abj404_boot_ok']) && class_exists('ABJ404_Solution_BootWaypointRecorder')) {
            // Write the original sample times through the endpoint and consent policy after WordPress dispatches.
            $samples = self::$ajaxBootTimes;
            self::$ajaxBootTimes = array();
            $boundary = array('module' => '404-solution', 'path' => ABJ404_FILE,
                'build_id' => ABJ404_DIAGNOSTIC_BUILD_ID);
            foreach ($samples as $phase => $sampledAt) {
                ABJ404_Solution_BootWaypointRecorder::record($phase, $boundary, $sampledAt);
            }
        }
    }

    /**
     * Whether the settings row's version stamp lags the running code, so the upgrade must run on this request.
     * The stamp's own question (SettingsVersionStamp::isStale) against the autoloaded settings row: the upgrade
     * service graph does not load to learn that nothing is due.
     *
     * @return bool
     */
    private static function versionStampLags(): bool {
        $stored = ABJ404_Solution_StoredSettingsRow::read();
        if (!is_array($stored)) {
            return true;
        }
        return ABJ404_Solution_DatabaseSchemaRevision::isSettingsStampStale($stored);
    }

    /**
     * Start the full boot (the plugin's whole request setup). Safe to call more than once.
     *
     * @return void
     */
    public static function bootFully(): void {
        if (!empty($GLOBALS['abj404_full_boot_started']) || ABJ404_Solution_ReleaseBoundary::replaced()) {
            return;
        }
        if (!function_exists('abj404_full_boot')) {
            self::prepareBootstrap();
            ABJ404_Solution_ReleaseBoundary::requireOnce(__DIR__ . '/includes/root-boot/FullBoot.php');
        }
        if (function_exists('abj404_full_boot')) {
            abj404_full_boot();
        }
    }

    /**
     * An action whose firing means the plugin has work: start the full boot, whose real handlers register after this one.
     *
     * @return void
     */
    public static function bootOnAction(): void {
        self::bootFully();
    }

    /**
     * An initial insert for WordPress's editor has no prior URL. A later update
     * can affect a live redirect and continues through the content listeners.
     *
     * @param string $newStatus
     * @param string $oldStatus
     * @param mixed $post
     */
    public static function bootOnPostTransition($newStatus, $oldStatus, $post): void {
        if ($oldStatus === 'new' && self::isEditorInsert($post)) {
            return;
        }
        self::bootFully();
    }

    /**
     * WordPress fires save_post on the same initial insert as transition_post_status.
     *
     * @param int $postId
     * @param mixed $post
     * @param bool $updated
     */
    public static function bootOnPostSave($postId, $post, $updated): void {
        if ($updated === false && self::isEditorInsert($post)) {
            return;
        }
        self::bootFully();
    }

    /** @param mixed $post */
    private static function isEditorInsert($post): bool {
        // Core creates these records just by opening the Dashboard or block editor.
        return $post instanceof \WP_Post && ($post->post_status === 'auto-draft' || $post->post_type === 'wp_global_styles');
    }

    /**
     * The block editor also creates an internal theme term for its global styles record.
     *
     * @param int $termId
     * @param int $termTaxonomyId
     * @param string $taxonomy
     */
    public static function bootOnTermCreate($termId, $termTaxonomyId, $taxonomy): void {
        if ($taxonomy !== 'wp_theme') {
            self::bootFully();
        }
    }

    /**
     * template_redirect: WordPress has decided what this request is. A 404, custom landing, or due work starts the app.
     *
     * @return void
     */
    public static function onTemplateRedirect(): void {
        if (is_404() || self::frontEndNeedsPlugin()) {
            self::bootFully();
        }
    }

    /** Admit the opted-in benchmark in time for the full boot to register its response header. */
    public static function onBenchmarkRequest(): void {
        $route = self::currentRoute();
        if (($route['query']['abj404_bench'] ?? null) === '1') {
            self::bootFully();
        }
    }

    /**
     * WordPress supplies the current route, including the query for plain permalinks.
     * @return array{path: string, query: array<mixed>}|null
     */
    private static function currentRoute(): ?array {
        $route = wp_parse_url(add_query_arg(array()));
        if (!is_array($route)) {
            return null;
        }
        wp_parse_str($route['query'] ?? '', $query);
        return array('path' => $route['path'] ?? '/', 'query' => $query);
    }

    /**
     * Check the saved redirect setting and maintenance due time before looking for a custom landing.
     *
     * @return bool
     */
    private static function frontEndNeedsPlugin(): bool {
        $stored = ABJ404_Solution_StoredSettingsRow::read();
        $settings = is_array($stored) ? $stored : array();
        $redirectAll = $settings['redirect_all_requests'] ?? null;
        if (is_scalar($redirectAll) && (string)$redirectAll === '1') {
            return true;
        }
        return self::maintenanceDue() || self::isCustom404Landing($settings);
    }

    /**
     * The listener reads the redirect cookies on pages the plugin can use as a custom 404 response.
     * @param array<string, mixed> $settings
     */
    private static function isCustom404Landing(array $settings): bool {
        $stored = $settings['dest404page'] ?? '';
        $parts = is_string($stored) ? explode('|', $stored) : array();
        $type = ABJ404_Solution_ExactInteger::readOr($parts[1] ?? null, 0, ABJ404_TYPE_404_DISPLAYED);
        if (self::queriedObjectIsLanding($type, (int)($parts[0] ?? 0))) {
            return true;
        }
        $route = self::currentRoute();
        if ($route === null) {
            return false;
        }
        // A manual redirect's existing reference also identifies a landing whose URL was translated or filtered.
        $reference = $route['query'][ABJ404_PP . '_ref'] ?? null;
        if (is_string($reference) && $reference !== '') {
            return true;
        }
        if ($type !== ABJ404_TYPE_EXTERNAL) {
            return false;
        }
        $url = $parts[0] ?? '';
        if ($url === (string)ABJ404_TYPE_EXTERNAL) {
            $url = is_string($settings['dest404pageURL'] ?? null) ? $settings['dest404pageURL'] : '';
        }
        return self::routeIsAt($route, $url);
    }

    /** Whether the page WordPress resolved is the configured landing, or one that shows our suggestions. */
    private static function queriedObjectIsLanding(int $type, int $id): bool {
        $queried = get_queried_object();
        // A stored redirect can mark the configured post or any post with our suggestions shortcode.
        if ($queried instanceof WP_Post && (($id > 0 && (int)$queried->ID === $id)
                || has_shortcode($queried->post_content, ABJ404_SHORTCODE_NAME))) {
            return true;
        }
        if ($type === ABJ404_TYPE_HOME && is_front_page()) {
            return true;
        }
        return ($type === ABJ404_TYPE_CAT || $type === ABJ404_TYPE_TAG)
            && $queried instanceof WP_Term && (int)$queried->term_id === $id;
    }

    /**
     * Whether the requested path and query are those of a landing URL on this site.
     * @param array{path: string, query: array<mixed>} $route
     */
    private static function routeIsAt(array $route, string $url): bool {
        $target = wp_parse_url($url);
        if (!is_array($target) || (isset($target['host'])
                && strcasecmp($target['host'], (string)wp_parse_url(home_url('/'), PHP_URL_HOST)) !== 0)
                || untrailingslashit(rawurldecode($target['path'] ?? '/')) !== untrailingslashit(rawurldecode($route['path']))) {
            return false;
        }
        wp_parse_str($target['query'] ?? '', $targetQuery);
        return array_intersect_key($route['query'], $targetQuery) == $targetQuery;
    }

    /**
     * The committed maintenance pass decides whether an ordinary public visit needs the maintenance services.
     * Full boot rechecks the same eligibility rule under the maintenance lease.
     *
     * @return bool
     */
    private static function maintenanceDue(): bool {
        try {
            return ABJ404_Solution_MaintenanceCheckpoint::isPublicDue(
                ABJ404_Solution_CommittedMaintenanceCheckpoint::read()
            );
        } catch (Throwable $error) {
            ABJ404_Solution_ReleaseBoundary::requireOnce(__DIR__ . '/includes/core/PhpErrorLogFallback.php');
            if (function_exists('abj404_logPhpFallback')) {
                abj404_logPhpFallback('early-boot', 'Maintenance admission failed (' . get_class($error) . ' code '
                    . $error->getCode() . '): ' . $error->getMessage());
            }
            return false;
        }
    }

    /**
     * rest_api_init: our namespace needs the application. Core requests receive the separate editor metadata schema.
     *
     * @return void
     */
    public static function onRestApiInit(): void {
        $wp = isset($GLOBALS['wp']) && is_object($GLOBALS['wp']) ? $GLOBALS['wp'] : null;
        $route = $wp !== null && isset($wp->query_vars['rest_route']) && is_string($wp->query_vars['rest_route'])
            ? $wp->query_vars['rest_route'] : '';
        $namespace = '/' . ABJ404_Solution_WordPressRequestHooks::REST_NAMESPACE;
        if ($route === $namespace || strpos($route, $namespace . '/') === 0) {
            self::bootFully();
        }
    }

    /**
     * wp_robots: only the page the plugin shows suggestions on needs the plugin (it marks that page noindex).
     *
     * @param mixed $robots The robots directives.
     * @return mixed
     */
    public static function onRobots($robots) {
        if (is_page() && get_post_meta((int)get_queried_object_id(),
                ABJ404_Solution_WordPressRequestHooks::SYSTEM_PAGE_META, true) === '1') {
            self::bootFully();
        }
        return $robots;
    }

    /**
     * Hide the system page when a classic theme builds navigation from published pages.
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public static function onPageMenuArgs(array $args): array {
        if (!empty($GLOBALS['abj404_full_boot_started'])) {
            return $args;
        }
        $pageId = ABJ404_Solution_WordPressRequestHooks::systemPageId();
        $existing = $args['exclude'] ?? '';
        if ($pageId > 0 && is_scalar($existing)) {
            $args['exclude'] = (string)$existing !== '' ? $existing . ',' . $pageId : (string)$pageId;
        }
        return $args;
    }

    /**
     * The shortcode that lists suggestions: the plugin loads when a page actually shows it.
     *
     * @param mixed ...$arguments The shortcode's attributes, content and tag.
     * @return string
     */
    public static function renderShortcode(...$arguments): string {
        self::bootFully();
        if (!function_exists('abj404_shortCodeListener')) {
            return '';
        }
        $given = $arguments[0] ?? array();
        $atts = array();
        if (is_string($given)) {
            $atts = $given;
        } elseif (is_array($given)) {
            foreach ($given as $key => $value) {
                if (is_string($key)) {
                    $atts[$key] = $value;
                }
            }
        }
        $rendered = abj404_shortCodeListener($atts);
        return is_string($rendered) ? $rendered : '';
    }

    /**
     * init: register the "404 Suggestions" block on the WordPress 5.0 floor (block.json needs 5.5). Registering it
     * costs no plugin class: the renderer starts the full boot when a page shows the block, and the editor's script
     * translations register when an editor loads. Its title and description are translated only where a block
     * inserter can show them (wp-admin and REST), so a public page never loads the plugin's translation catalog for it.
     *
     * @return void
     */
    public static function registerSuggestionsBlock(): void {
        if (!function_exists('register_block_type') || !function_exists('wp_register_script')) {
            return;
        }
        wp_register_script(
            'abj404-page-suggestions-block',
            plugin_dir_url(ABJ404_FILE) . 'includes/js/pageSuggestionsBlock.js',
            array('wp-blocks', 'wp-element', 'wp-components', 'wp-i18n'),
            ABJ404_VERSION,
            true
        );
        ABJ404_Solution_LeanHookRegistration::registerHook('enqueue_block_editor_assets', array(self::class, 'registerEditorScriptTranslations'), 5, 0);
        $arguments = array(
            'category' => 'widgets',
            'editor_script' => 'abj404-page-suggestions-block',
            'render_callback' => ABJ404_Solution_LeanHookRegistration::renderer(array(self::class, 'renderShortcode'), 'page suggestions block'),
        );
        if (is_admin()) {
            $arguments += self::suggestionsBlockText();
        } else {
            // REST_REQUEST is not set yet at init, so a REST block list gets its text at rest_api_init.
            ABJ404_Solution_LeanHookRegistration::registerHook('rest_api_init', array(self::class, 'labelSuggestionsBlockForRest'), 10, 0);
        }
        register_block_type('abj404/page-suggestions', $arguments);
    }

    /**
     * rest_api_init: the block's inserter text, for a real REST request only. A public page that merely starts the REST
     * server keeps the translation catalog unloaded. Another plugin's REST request runs this too, so it loads no file.
     *
     * @return void
     */
    public static function labelSuggestionsBlockForRest(): void {
        if (!defined('REST_REQUEST') || !REST_REQUEST || !class_exists('WP_Block_Type_Registry')) {
            return;
        }
        $block = WP_Block_Type_Registry::get_instance()->get_registered('abj404/page-suggestions');
        if ($block === null) {
            return;
        }
        $text = self::suggestionsBlockText();
        $block->title = $text['title'];
        $block->description = $text['description'];
    }

    /** @return array{title: string, description: string} What a block inserter shows for the suggestions block. */
    public static function suggestionsBlockText(): array {
        return array(
            'title' => __('404 Suggestions', '404-solution'),
            'description' => __('Shows visitors a list of pages matching the URL they were looking for', '404-solution'),
        );
    }

    /**
     * enqueue_block_editor_assets: the block editor is about to print the block's script, so its translations register.
     *
     * @return void
     */
    public static function registerEditorScriptTranslations(): void {
        ABJ404_Solution_WPUtils::registerScriptTranslations();
    }

    /**
     * plugin_locale: run the plugin in the language its settings ask for, when they ask for one.
     * The filter runs for every plugin's text domain, so the settings row is read only for ours.
     *
     * @param mixed $locale The locale WordPress picked.
     * @param mixed $domain The text domain being loaded.
     * @return mixed
     */
    public static function overridePluginLocale($locale, $domain) {
        if ($domain !== '404-solution') {
            return $locale;
        }
        $settings = ABJ404_Solution_StoredSettingsRow::read();
        $override = is_array($settings) && isset($settings['plugin_language_override']) && is_string($settings['plugin_language_override'])
            ? $settings['plugin_language_override'] : '';
        return $override !== '' ? $override : $locale;
    }
}
}

ABJ404_Solution_ReleaseBoundary::captureAtBoot();
spl_autoload_register(array(ABJ404_Solution_LeanBootRegistrar::class, 'autoload'));

$GLOBALS['abj404_boot_ok'] = false;
$GLOBALS['abj404_missing_files'] = array();
$GLOBALS['abj404_boot_error'] = '';

ABJ404_Solution_LeanBootRegistrar::register();
