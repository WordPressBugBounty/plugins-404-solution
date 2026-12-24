<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Loads the service container (Loader.php) and wires the plugin services to WordPress: the connector, the admin AJAX
 * endpoints and the REST routes, or the degraded admin page when any of that fails.
 *
 * Split out of abj404_full_boot() (FullBoot.php), which stays the sequence of what the full boot registers. Nothing here
 * is required, and nothing here is called, until abj404_full_boot() runs (BootCostLintTest).
 */
// allow-no-test-found: service wiring behind the full boot; covered by BootResilienceTest, BootOrderProbe and BootCostRealWordPressTest.

if (!function_exists('abj404_boot_plugin_services')) {
	/**
	 * Load Loader.php and register the services, or the degraded admin hooks when that fails. Sets abj404_boot_ok.
	 * Needs abj404_boot_when() (FullBoot.php) and the degraded-page callbacks (DegradedSupportRequest.php).
	 *
	 * @return void
	 */
	function abj404_boot_plugin_services() {
		// Loader.php defines the plugin constants (ABJ404_TYPE_404_DISPLAYED, ABJ404_STATUS_MANUAL, ...) and
		// builds the service container. The entry file already supplies the identifiers used by lightweight
		// integrations and CLI scripts.
		$loaderPath = dirname(__DIR__) . '/Loader.php';
		if (file_exists($loaderPath)) {
			try {
				require_once($loaderPath);
				$GLOBALS['abj404_boot_ok'] = true;
			} catch (\Throwable $e) {
				$GLOBALS['abj404_boot_ok'] = false;
				$GLOBALS['abj404_boot_error'] = $e->getMessage();
				abj404_logRuntimeWarning('Boot failed while loading Loader.php', $e);
			}
		} else {
			$GLOBALS['abj404_boot_ok'] = false;
			abj404_record_missing_file($loaderPath);
			$GLOBALS['abj404_boot_error'] = 'Loader.php is missing.';
		}

		if ($GLOBALS['abj404_boot_ok']) {
			// Lifecycle hooks must be registered in every load context. WP-CLI loads
			// the plugin outside wp-admin before `wp plugin activate`, then fires the
			// callback registered during that load. Admin-only hooks remain guarded
			// inside WordPressHookRegistrar::registerAdminHooks().
			try {
				ABJ404_Solution_WordPress_Connector::init();
				if (is_admin()) {
					ABJ404_Solution_AjaxAdminEndpointRegistrar::register();
				}
			} catch (\Throwable $e) {
				// init() failed. On admin requests, register the degraded page so the
				// user still gets the original error detail instead of a missing menu.
				$GLOBALS['abj404_boot_ok'] = false;
				$GLOBALS['abj404_boot_error'] = 'Plugin initialization failed: ' . $e->getMessage();
				abj404_logRuntimeWarning('Plugin initialization failed', $e);
				if (is_admin()) {
					ABJ404_Solution_GuardedHooks::addAction('admin_menu', 'abj404_degraded_admin_menu');
					ABJ404_Solution_GuardedHooks::addAction('admin_notices', 'abj404_degraded_admin_notice');
				}
			}

			if ($GLOBALS['abj404_boot_ok']) {
				// Late boot calls this immediately. Both jobs need the initialized container.
				abj404_boot_when('plugins_loaded', static function (): void {
					if (class_exists('ABJ404_Solution_SameSiteRequestCensus')) {
						ABJ404_Solution_SameSiteRequestCensus::join();
					}
					if (class_exists('ABJ404_Solution_LegacyEnvelopeAdoption')) {
						ABJ404_Solution_LegacyEnvelopeAdoption::resume();
					}
				}, PHP_INT_MIN);
			}

			// REST API: deferred to rest_api_init so DataAccess/PluginLogic are only loaded on actual REST requests.
			ABJ404_Solution_GuardedHooks::addAction('rest_api_init', function() {
				try {
					$dao   = ABJ404_Solution_DataAccess::getInstance();
					$logic = ABJ404_Solution_PluginLogic::getInstance();
					$restController = new ABJ404_Solution_RestApiController($dao, $logic);
					$restController->registerRoutes();
				} catch (\Throwable $e) {
					// rest_api_init is a shared WordPress hook every plugin's REST
					// routes register on; an uncaught error here aborts the whole
					// request and would also block other plugins' route
					// registration, not just ours. A transient failure resolving
					// this plugin's services (the VRMU incident: a class
					// momentarily missing during a plugin self-update racing a
					// live request) must degrade to "skip registering our routes
					// this request" instead.
					abj404_logRuntimeWarning('rest_api_init: route registration failed', $e);
				}
			});

		} elseif (function_exists('is_admin') && is_admin()) {
			// Boot failed. Register degraded admin page so the admin sees instructions
			// instead of a white screen or missing menu item.
			ABJ404_Solution_GuardedHooks::addAction('admin_menu', 'abj404_degraded_admin_menu');
			ABJ404_Solution_GuardedHooks::addAction('admin_notices', 'abj404_degraded_admin_notice');
			// Best-effort: wire the support-request flow even on the degraded
			// boot path so an admin who lands here can still send a debug report.
			// This is the most valuable placement for the button, because the user
			// often cannot reach the normal plugin UI from this screen.
			if (function_exists('add_action')) {
				abj404_boot_when('plugins_loaded', 'abj404_degraded_register_support_request');
			}
		}
	}
}
