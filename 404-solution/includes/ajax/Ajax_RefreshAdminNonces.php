<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Admin AJAX endpoint: ajaxRefreshAdminNonces.
 *
 * B20: mint fresh admin AJAX nonces for the page so the JS retry helper
 * recovers transparently from a 12-24h-idle expired nonce. No nonce on the
 * request itself (the caller's nonce expired by definition); the
 * userIsPluginAdmin() capability gate is the only authorisation, which
 * also handles the genuinely-logged-out case (full page refresh needed).
 */
class ABJ404_Solution_Ajax_RefreshAdminNonces {

    /** @return void */
    public function handle() {
        $ctx = ABJ404_Solution_AjaxAdminEndpointSupport::startAjaxDebugContext(array(
            'action' => 'ajaxRefreshAdminNonces',
            'request_uri' => RequestInput::server()->text('REQUEST_URI') ?? '',
            'user_id' => function_exists('get_current_user_id') ? get_current_user_id() : 0,
        ), 'Ajax_RefreshAdminNonces::handle');
        try {
            if (!empty($ctx['manage_output_buffer'])) {
                @ob_start();
            }
            $userIsPluginAdmin = (bool)ABJ404_Solution_ServiceLocator::get('admin_access_policy')->isPluginAdmin();
            if (!$userIsPluginAdmin) {
                ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure('AJAX unauthorized in ajaxRefreshAdminNonces.', $ctx);
                ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
                ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit(ABJ404_Solution_AjaxErrorEnvelope::build('Unauthorized', null, false), 403);
                return;
            }
            if (ABJ404_Solution_Ajax_Php::consumeRateLimit('refresh_admin_nonces', 60, 60)) {
                ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure('AJAX rate limit in ajaxRefreshAdminNonces.', $ctx);
                ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
                ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit(ABJ404_Solution_AjaxErrorEnvelope::build(
                    'Rate limit exceeded. Please try again later.', null, false), 429);
                return;
            }
            $nonces = array();
            foreach (ABJ404_Solution_AjaxAdminEndpointSupport::adminNonceActions() as $action) {
                $nonces[$action] = wp_create_nonce($action);
            }
            ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
            ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit(array('success' => true,
                'data' => array('nonces' => $nonces)), 200);
        } catch (Throwable $e) {
            ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure('AJAX exception in ajaxRefreshAdminNonces.', $ctx, $e);
            ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
            ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit(ABJ404_Solution_AjaxErrorEnvelope::build(
                'Server error while refreshing nonces.', null, false), 500);
        } finally {
            // A handler that answers exits; this closes the buffer when it returns or throws instead.
            if (!empty($ctx['manage_output_buffer']) && ob_get_level() > $ctx['ob_level_before']) {
                ob_end_flush();
            }
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_RefreshAdminNonces::class);
}
