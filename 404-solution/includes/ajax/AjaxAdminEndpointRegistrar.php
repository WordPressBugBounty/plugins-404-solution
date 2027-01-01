<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Registers the admin-table AJAX endpoints with WordPress.
 *
 * Each `wp_ajax_*` action name maps to a dedicated handler class
 * (Ajax_GetPaginationLinks, Ajax_RefreshStatsDashboard, Ajax_RefreshHealthBar,
 * Ajax_RefreshAdminNonces). Each handler owns the logic for its own endpoint.
 *
 * Registration uses a per-hook closure so the handler is constructed lazily,
 * only when its action actually fires, rather than building all handler
 * objects on every admin page load.
 *
 * Single-responsibility class: it exists only to wire admin-table AJAX
 * actions to their handler classes and implements no endpoint logic itself.
 * Named without the `Ajax_` endpoint prefix (it is infrastructure, not a
 * request handler) so it stays out of the per-endpoint contract / auth /
 * adversarial structural test globs.
 */
class ABJ404_Solution_AjaxAdminEndpointRegistrar {

    /** Compiled marker for mixed-generation comparison at AJAX dispatch. */
    const DIAGNOSTIC_BUILD_ID = 'b08a6297a98d8fc0e5635fe4877462b3d9c3b888';

    /**
     * Wire each admin-table AJAX action to its handler. Safe to call once
     * per request from the plugin bootstrap (admin context only).
     *
     * @return void
     */
    public static function register() {
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_update_pagination_links'),
                function() {
                    // Boot lifecycle waypoint (Bruno timeout cause matrix, gap
                    // G3): the moment WordPress dispatches to our own handler,
                    // before auth or the rate limiter run. First statement in
                    // this closure rather than a second add_action() on the
                    // same tag, since ABJ404_Solution_WPUtils::safeAddAction()
                    // throws if the same tag is registered twice with
                    // different callbacks.
                    ABJ404_Solution_BootWaypointRecorder::record('ajax_dispatch', array(
                        'module' => 'AjaxAdminEndpointRegistrar',
                        'path' => __FILE__,
                        'build_id' => self::DIAGNOSTIC_BUILD_ID,
                    ));
                    (new ABJ404_Solution_Ajax_GetPaginationLinks())->handle();
                });
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_refresh_stats_dashboard'),
                function() { (new ABJ404_Solution_Ajax_RefreshStatsDashboard())->handle(); });
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_refresh_health_bar'),
                function() { (new ABJ404_Solution_Ajax_RefreshHealthBar())->handle(); });
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_refresh_admin_nonces'),
                function() { (new ABJ404_Solution_Ajax_RefreshAdminNonces())->handle(); });
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_run_lazy_backfill'),
                function() { (new ABJ404_Solution_Ajax_RunLazyBackfill())->handle(); });
        ABJ404_Solution_WPUtils::safeAddAction(ABJ404_Solution_PluginAjaxActions::hook('abj404_run_canary_step'),
                function() {
                    // See the ajaxUpdatePaginationLinks closure above.
                    ABJ404_Solution_BootWaypointRecorder::record('ajax_dispatch', array(
                        'module' => 'AjaxAdminEndpointRegistrar',
                        'path' => __FILE__,
                        'build_id' => self::DIAGNOSTIC_BUILD_ID,
                    ));
                    (new ABJ404_Solution_Ajax_CanaryLadder())->handle();
                });
        // wp_ajax_nopriv_ is for normal users; these endpoints are admin-only.
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AjaxAdminEndpointRegistrar::class);
}
