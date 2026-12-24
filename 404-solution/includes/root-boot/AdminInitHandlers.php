<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * admin_init readiness handlers and the lazy textdomain loader.
 *
 * abj404_load_textdomain_if_needed() loads plugin translations once, lazily,
 * honoring the optional locale override. abj404_maybe_refresh_runtime_integrity_cache()
 * refreshes the missing-files cache at most once per TTL window.
 * abj404_loadSomethingWhenWordPressIsReady() is the admin_init callback that runs
 * after WordPress finishes enqueuing: it loads translations, enables localhost
 * debug output, refreshes the integrity cache, and handles the export action.
 *
 * The add_action('admin_init', ...) registration stays in 404-solution.php;
 * this file only defines the callbacks. The lazy Loader.php requires use
 * ABJ404_FILE so they resolve to the plugin root.
 */
// allow-no-test-found: global callbacks registered by 404-solution.php, so they have no same-named unit file; exercised by LoaderLazyLoadTest (the registered admin_init callback, the integrity-cache refresh and the export dispatch) and PluginLanguageOverrideTest (the lazy textdomain loader)

if (!function_exists('abj404_load_textdomain_if_needed')) {
	/**
	 * Load plugin translations once, lazily.
	 *
	 * @return void
	 */
	function abj404_load_textdomain_if_needed() {
		static $loaded = false;
		if ($loaded) {
			return;
		}

		$override_locale = '';
		if (isset($GLOBALS['abj404_plugin_language_override']) && is_scalar($GLOBALS['abj404_plugin_language_override'])
				&& (string)$GLOBALS['abj404_plugin_language_override'] !== '') {
			$override_locale = (string)$GLOBALS['abj404_plugin_language_override'];
		} else {
			$options = abj404_get_settings_options();
			if (isset($options['plugin_language_override']) && is_scalar($options['plugin_language_override'])) {
				$override_locale = (string)$options['plugin_language_override'];
			}
		}

		if ($override_locale !== '') {
			$mo_file = ABJ404_PATH . 'languages/404-solution-' . $override_locale . '.mo';
			if (file_exists($mo_file)) {
				load_textdomain('404-solution', $mo_file);
			}
		} else {
			$lang_dir = dirname(plugin_basename(ABJ404_FILE)) . '/languages';
			load_plugin_textdomain('404-solution', false, $lang_dir);
		}

		$loaded = true;
	}
}

if (!function_exists('abj404_maybe_refresh_runtime_integrity_cache')) {
	/**
	 * Refresh the admin-only runtime integrity cache at most once per TTL window.
	 *
	 * @param int $ttlSeconds
	 * @return void
	 */
	function abj404_maybe_refresh_runtime_integrity_cache($ttlSeconds = 43200) {
		if (!is_admin() || !abj404_current_user_is_plugin_admin()) {
			return;
		}

		$checkedRecently = get_transient('abj404_runtime_integrity_checked');
		if ($checkedRecently || ABJ404_Solution_ReleaseBoundary::replaced()) {
			return;
		}

		$missingRuntimeFiles = abj404_verify_runtime_integrity();
		if (count($missingRuntimeFiles) > 0) {
			set_transient('abj404_runtime_missing_files', $missingRuntimeFiles, $ttlSeconds);
		} else {
			delete_transient('abj404_runtime_missing_files');
		}

		set_transient('abj404_runtime_integrity_checked', 1, $ttlSeconds);
	}
}

/** This only runs after WordPress is done enqueuing scripts. */
if (!function_exists('abj404_loadSomethingWhenWordPressIsReady')) {
/** @return void */
function abj404_loadSomethingWhenWordPressIsReady() {
	// If boot failed (missing files), skip all init that depends on plugin classes.
	if (!$GLOBALS['abj404_boot_ok']) {
		return;
	}

	$ttl = defined('HOUR_IN_SECONDS') ? (12 * HOUR_IN_SECONDS) : 43200;
	// When shared runtime loading fails, keep the missing-files notice cache current.
	if (ABJ404_Solution_SharedRuntime::get() === null) {
		abj404_maybe_refresh_runtime_integrity_cache($ttl);
		return;
	}

	$isAdminRequest = is_admin();
	if ($isAdminRequest) {
		abj404_load_textdomain_if_needed();
	}

	// The action only selects which later step runs (the export step verifies its own nonce): the query string
	// wins, and a form post is read as an observation of the request.
	$query = RequestInput::query();
	$action = null;
	if ($isAdminRequest) {
		$action = $query->line('action');
		if ($action === null || $action === '') {
			$action = RequestInput::observe('action');
		}
		if ($action === '') {
			$action = null;
		}
	}
	if ($isAdminRequest && abj404_is_local_debug_host() && abj404_current_user_is_plugin_admin() && $query->has('abj404_set_sim_db_ms')) {
		$nonce = $query->line('_wpnonce') ?? '';
		$nonceOk = $nonce !== '' ? wp_verify_nonce($nonce, 'abj404_set_sim_db_ms') : false;
		if ($nonceOk) {
			$newMs = max(0, min(5000, $query->int('abj404_set_sim_db_ms') ?? 0));
			update_option('abj404_simulated_db_latency_ms', $newMs, false);
		}
	}

	// An admin-only link on the front-end suggestions page can ask to open a
	// field that only exists in Advanced Mode. Honour it before the page
	// renders, so the field is there when the browser jumps to the anchor.
	// The literal must stay in step with SettingsModeDeepLink::QUERY_ARG; it is
	// spelled out here so the guard costs nothing on requests that do not
	// carry it (the class is not loaded until it is).
	if ($isAdminRequest && $query->has('abj404_show_advanced')) {
		ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
		ABJ404_Solution_SettingsModeDeepLink::applyIfRequested();
	}

	abj404_maybe_refresh_runtime_integrity_cache($ttl);

	if ($isAdminRequest && $action === 'exportRedirects' && abj404_current_user_is_plugin_admin()) {
		ABJ404_Solution_ReleaseBoundary::requireOnce(plugin_dir_path(ABJ404_FILE) . 'includes/Loader.php');
		$abj404logic = ABJ404_Solution_PluginLogic::getInstance();
		$abj404logic->adminActions()->handleActionExport();
	}
}
}
