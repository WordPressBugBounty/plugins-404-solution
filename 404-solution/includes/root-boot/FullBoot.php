<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The plugin's full boot: everything 404-solution.php used to do on every request, now done once, on demand.
 *
 * 404-solution.php and the lean boot registrar (includes/core/LeanBootRegistrar.php) are all that load before
 * WordPress says what the request is. This file is required only by the registrar when a request turns out to be
 * one of the plugin's own surfaces (a 404, the plugin's admin pages, its AJAX, REST and cron hooks, WP-CLI, a
 * content change, a stale version stamp), and abj404_full_boot() then registers the plugin's hooks and services.
 *
 * Because a late trigger (a 404 is only known at template_redirect) comes after hooks the plugin used to register
 * for, abj404_boot_when() runs such a callback immediately when its hook has already fired.
 *
 * The rule that keeps the lean boot lean: nothing here is required, and no function here is called, at the top level
 * of 404-solution.php or of the registrar. BootCostLintTest and the boot-cost rules page (docs/boot-cost-rules.md)
 * enforce it.
 */
// allow-no-test-found: boot sequence behind the lean registrar; covered end to end by BootCostRealWordPressTest and by the boot tests that call abj404_full_boot() (BootOrderProbe, BootResilienceTest).

if (!function_exists('abj404_boot_when')) {
	/**
	 * Run a boot-time hook callback now when its hook has already fired, otherwise register it.
	 *
	 * A full boot started by a late trigger registers callbacks for hooks that WordPress has finished firing; those
	 * callbacks still owe their work, so they run once, immediately.
	 *
	 * @param string $hook The action name.
	 * @param callable $callback The callback; it takes no arguments.
	 * @param int $priority The priority it is registered at when the hook has not fired.
	 * @return void
	 */
	function abj404_boot_when($hook, $callback, $priority = 10) {
		if (did_action($hook) > 0 && !doing_action($hook)) {
			call_user_func($callback);
			return;
		}
		ABJ404_Solution_GuardedHooks::addAction($hook, $callback, $priority, 0);
	}
}

if (!function_exists('abj404_full_boot')) {
	/**
	 * Boot the whole plugin. Idempotent: the second call does nothing.
	 *
	 * @return void
	 */
	function abj404_full_boot() {
		static $started = false;
		if ($started) {
			return;
		}
		$started = true;
		$GLOBALS['abj404_full_boot_started'] = true;

		// Early settings and path helpers (abj404_getUploadsDir, abj404_get_settings_options).
		// Required before Loader.php because boot-time paths call them before the service
		// container is available. Defined in includes/root-boot/EarlySettingsAccess.php.
		require_once __DIR__ . '/EarlySettingsAccess.php';

		// Debug whitelist - only includes localhost/development environments by default
		// WARNING: Only add trusted domains to this list. External domains could be a security risk.
		// This list is used to enable detailed error logging for debugging purposes.
		$GLOBALS['abj404_whitelist'] = array('127.0.0.1', '::1', 'localhost');

		// Allow filtering the whitelist for advanced users who need to add custom domains
		// Usage: add_filter('abj404_debug_whitelist', function($whitelist) { $whitelist[] = 'yourdomain.com'; return $whitelist; });
		if (has_filter('abj404_debug_whitelist')) {
			$GLOBALS['abj404_whitelist'] = apply_filters('abj404_debug_whitelist', $GLOBALS['abj404_whitelist']);
			if (ABJ404_Solution_ReleaseBoundary::replaced()) {
				return;
			}
		}

		ABJ404_Solution_BootCapture::complete(ABJ404_Solution_SharedRuntime::get());
		if (ABJ404_Solution_ReleaseBoundary::replaced()) {
			return;
		}
		// Without the shared bundle, every class built on it (request input, the phase
		// timeline, capture) is unresolvable, so the plugin stays out of the request
		// instead of fataling the site on the first of them. SharedRuntime::get() has
		// already logged the coded diagnostic; admins get the degraded page.
		if (!ABJ404_Solution_SharedRuntime::bundleLoaded()) {
			$bundleAutoload = dirname(__DIR__) . '/vendor-prefixed/autoload.php';
			if (!is_file($bundleAutoload)) {
				abj404_record_missing_file($bundleAutoload);
			}
			$GLOBALS['abj404_boot_error'] = 'The shared runtime in includes/vendor-prefixed could not be loaded.';
			if (function_exists('is_admin') && is_admin()) {
				require_once __DIR__ . '/DegradedSupportRequest.php';
				ABJ404_Solution_GuardedHooks::addAction('admin_menu', 'abj404_degraded_admin_menu');
				ABJ404_Solution_GuardedHooks::addAction('admin_notices', 'abj404_degraded_admin_notice');
			}
			return;
		}
		ABJ404_Solution_GuardedHooks::addAction('rest_api_init', array('ABJ404_Solution_SharedCapture', 'refreshBeaconContext'), PHP_INT_MIN, 0);

		require_once __DIR__ . '/BootDiagnostics.php';
		abj404_register_boot_diagnostics();
		if (ABJ404_Solution_ReleaseBoundary::replaced()) {
			return;
		}

		// Root-boot procedural functions. Each file only DEFINES functions (the
		// add_action/add_filter/add_shortcode registrations stay in this file).
		// Requiring them here guarantees every function is defined before any
		// executable statement that references it runs.
		require_once __DIR__ . '/RuntimeHelpers.php';
		require_once __DIR__ . '/RequestBenchmark.php';
		require_once __DIR__ . '/ShortcodeAndIntegrity.php';
		require_once __DIR__ . '/DegradedSupportRequest.php';
		require_once __DIR__ . '/CronListeners.php';
		require_once __DIR__ . '/LocaleAndFrontendOptions.php';
		require_once __DIR__ . '/AdminNotices.php';
		require_once __DIR__ . '/LocalDebugDiagnostics.php';
		require_once __DIR__ . '/AdminInitHandlers.php';
		require_once __DIR__ . '/AdminPageCallback.php';
		require_once __DIR__ . '/Frontend404Listener.php';

		ABJ404_Solution_GuardedHooks::addAction('doing_it_wrong_run', function($function_name, $message, $version) {
			if (strpos($message, '404-solution') !== false &&
				$function_name == '_load_textdomain_just_in_time') {

				try {
					$backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);

					// Prepare the plugin path from ABJ404_FILE
					$pluginPath = trailingslashit(plugin_dir_path(ABJ404_FILE)); // e.g., /var/www/html/wp-content/plugins/404-solution/

					$logMessage = '';
					$isOurPlugin = false;

					foreach ($backtrace as $index => $frame) {
						$file = isset($frame['file']) && is_string($frame['file']) ? $frame['file'] : '[internal function]';
						$line = isset($frame['line']) && is_scalar($frame['line']) ? (string)$frame['line'] : '';
						$func = $frame['function'];

						if (!$isOurPlugin && $file !== '[internal function]' && strpos($file, $pluginPath) !== false) {
							$isOurPlugin = true;
						}

						$logMessage .= "#$index $func at [$file:$line]\n";
					}

					if ($isOurPlugin) {
						$header = "=== Detected Early Translation ===\n" .
							"Function: $function_name\n" .
							"Message: $message\n" .
							"Version: $version\n";

						if (!isset($GLOBALS['abj404_pending_errors']) || !is_array($GLOBALS['abj404_pending_errors'])) {
							$GLOBALS['abj404_pending_errors'] = [];
						}
						$GLOBALS['abj404_pending_errors'][] = $header . $logMessage;
					}

				} catch (Throwable $e) {
					abj404_logRuntimeWarning('Failed to capture early translation stack trace', $e);
				}
			}
		}, 10, 3);

		// Benchmark instrumentation functions are defined in
		// includes/root-boot/RequestBenchmark.php. Start the per-request timer now and,
		// when benchmarking is active, register the response-header emitter. These
		// executable statements must run unconditionally (they previously sat inside the
		// shortcode-listener function_exists guard).
		abj404_benchmark_bootstrap_start();
		if (abj404_is_benchmark_request()) {
			ABJ404_Solution_GuardedHooks::addAction('send_headers', 'abj404_benchmark_emit_headers', PHP_INT_MAX);
		}

		// A compile/parse fatal in a plugin file is captured by the shared runtime's
		// capture job (and, before it exists, by the boot guard armed in 404-solution.php). Both write
		// the crash beacon the degraded admin page reads on the next request.

		if (ABJ404_Solution_ReleaseBoundary::replaced()) {
			return;
		}
		require_once __DIR__ . '/PluginServicesBoot.php';
		abj404_boot_plugin_services();

		// --- Degraded-mode and admin-page callbacks ---
		// abj404_degraded_register_support_request, abj404_degraded_admin_menu,
		// abj404_degraded_admin_notice, and abj404_degraded_admin_page are defined in
		// includes/root-boot/DegradedSupportRequest.php. abj404_admin_page_callback and
		// abj404_render_last_admin_fatal_notice are defined in
		// includes/root-boot/AdminPageCallback.php.

		// ----
		// get the plugin priority to use before adding the template_redirect action.
		$options = abj404_get_settings_options();
		$abj404_redirect_priority_raw = isset($options['template_redirect_priority']) && is_scalar($options['template_redirect_priority']) ? $options['template_redirect_priority'] : 9;
		$abj404_template_redirect_priority = absint($abj404_redirect_priority_raw);
		$redirectAll = isset($options['redirect_all_requests']) && is_scalar($options['redirect_all_requests']) ? (string)$options['redirect_all_requests'] : '';
		$updateSuggest = isset($options['update_suggest_url']) && is_scalar($options['update_suggest_url']) ? (string)$options['update_suggest_url'] : '';
		$GLOBALS['abj404_frontend_runtime_flags'] = array(
			'redirect_all_requests' => ($redirectAll === '1'),
			'update_suggest_url' => ($updateSuggest === '1'),
		);
		$languageOverride = isset($options['plugin_language_override']) && is_string($options['plugin_language_override']) ? $options['plugin_language_override'] : '';
		$GLOBALS['abj404_plugin_language_override'] = $languageOverride;

		// Arm before the configurable redirect listener, including when its priority is zero.
		ABJ404_Solution_GuardedHooks::addAction('template_redirect', array('ABJ404_Solution_WordPressHookRegistrar', 'armPublicMaintenanceFallback'), -1, 0);

		// abj404_404listener is defined in includes/root-boot/Frontend404Listener.php.
		ABJ404_Solution_GuardedHooks::addAction('template_redirect', 'abj404_404listener', $abj404_template_redirect_priority);

		abj404_benchmark_mark_bootstrap_done();
		// ---

		// Cron action registrations. The listener functions are defined in
		// includes/root-boot/CronListeners.php. Both boot paths use the same hook list.
		$cronHooks = ABJ404_Solution_LeanBootRegistrar::cronHooks();
		foreach ($cronHooks['listeners'] as $hook => $listener) {
			if (!is_callable($listener[0])) {
				abj404_logRuntimeWarning('Cron listener ' . $listener[0] . ' for ' . $hook . ' is not defined; the hook is not attached');
				continue;
			}
			ABJ404_Solution_GuardedHooks::addAction($hook, $listener[0], 10, $listener[1]);
		}

		// abj404_show_runtime_integrity_notice and abj404_show_plugin_db_notice are
		// defined in includes/root-boot/AdminNotices.php.
		ABJ404_Solution_GuardedHooks::addAction('admin_notices', 'abj404_show_runtime_integrity_notice');
		ABJ404_Solution_GuardedHooks::addAction('admin_notices', 'abj404_show_plugin_db_notice');

		// abj404_is_local_debug_host, abj404_get_simulated_db_latency_ms, and
		// abj404_show_diagnostic_latency_notice are defined in
		// includes/root-boot/LocalDebugDiagnostics.php.

		// abj404_load_textdomain_if_needed, abj404_maybe_refresh_runtime_integrity_cache,
		// and abj404_loadSomethingWhenWordPressIsReady are defined in
		// includes/root-boot/AdminInitHandlers.php.
		abj404_boot_when('admin_init', 'abj404_loadSomethingWhenWordPressIsReady');
	}
}
