<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Admin AJAX endpoint: ajaxRefreshStatsDashboard. Refreshes the stats
 * dashboard snapshot, compares its hash against the client's last-known
 * hash, and reports whether new content is available so the JS poller can
 * trigger a redraw only on change.
 */
class ABJ404_Solution_Ajax_RefreshStatsDashboard {

    /** @return void */
    public function handle() {
        $statsRepository = ABJ404_Solution_StatsRepositoryResolver::resolve(__CLASS__);
        $abj404logic = ABJ404_Solution_ServiceLocator::get('plugin_logic');

        // Nothing in the request body is read until the nonce and capability pass.
        $isPluginAdmin = false;
        $context = ABJ404_Solution_AjaxRequestFields::preAuthContext('ajaxRefreshStatsDashboard', __CLASS__);
        $context = ABJ404_Solution_AjaxAdminEndpointSupport::startAjaxDebugContext($context, 'Ajax_RefreshStatsDashboard::handle');

        try {
            if (!empty($context['manage_output_buffer'])) {
                @ob_start();
            }
            $post = ABJ404_Solution_AjaxRequestFields::source(ABJ404_Solution_AjaxAdminEndpointSupport::requireAdminWithNonceOrRespond(
                'abj404_refreshStatsDashboard',
                $context,
                'ajaxRefreshStatsDashboard'
            ));
            if ($post === null) {
                return;
            }
            $isPluginAdmin = true;
            if (!ABJ404_Solution_AjaxRequestContractValidator::requireValidCurrentRequest('ajax-refresh-stats-dashboard', $post)) {
                return;
            }

            $currentHash = ABJ404_Solution_AjaxRequestFields::field($post, 'currentHash');
            $context = ABJ404_Solution_AjaxRequestFields::extendContext($context, array(
                'page' => ABJ404_Solution_AjaxRequestFields::field($post, 'page'),
                'subpage' => ABJ404_Solution_AjaxRequestFields::field($post, 'subpage'),
            ));

            if (ABJ404_Solution_Ajax_Php::consumeRateLimit('refresh_stats_dashboard', 30, 60)) {
                ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure('AJAX rate limit in ajaxRefreshStatsDashboard.', $context);
                ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
                $payload = ABJ404_Solution_AjaxErrorEnvelope::build('Rate limit exceeded. Please try again later.', null, false);
                ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
                ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 429);
                return;
            }

            $snapshot = $statsRepository->refreshStatsDashboardSnapshot(false);
            $newHash = $snapshot['hash'];
            $state = $snapshot['state'] ?? 'ready';
            $pending = $state !== 'ready';
            $hasUpdate = (!$pending && $newHash !== '' && ($currentHash === '' || $newHash !== $currentHash));

            if ($state === 'pending') {
                ABJ404_Solution_ServiceLocator::get('stats_rollup')->armAuthenticatedAjaxContinuation();
            }

            $response = array(
                'hasUpdate' => $hasUpdate,
                'hash' => $newHash,
                'refreshedAt' => intval($snapshot['refreshed_at']),
                'state' => $state,
                'generation' => $snapshot['generation'] ?? '',
                'publishedGeneration' => $snapshot['published_generation'] ?? '',
            );

            if ($state === 'unavailable' && isset($snapshot['error'])) { $response['error'] = $snapshot['error']; }
            ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
            ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
            ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($response, 200);
            return;

        } catch (Throwable $e) {
            $isPluginAdmin = ABJ404_Solution_AjaxAdminEndpointSupport::resolveIsPluginAdminFallback($isPluginAdmin);

            $details = array(
                'exception' => array(
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                ),
                'context' => $context,
            );
            ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure('AJAX exception in ajaxRefreshStatsDashboard.', $details, $e);
            $capturedOutput = ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
            if ($capturedOutput !== '') {
                $details['buffered_output'] = substr($capturedOutput, 0, 8000);
            }

            ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
            $payload = ABJ404_Solution_AjaxErrorEnvelope::build(
                'Server error while refreshing stats.',
                $details,
                $isPluginAdmin
            );
            ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 500);
            return;
        } finally {
            // A handler that answers exits; this closes the buffer when it returns or throws instead.
            if (!empty($context['manage_output_buffer']) && ob_get_level() > $context['ob_level_before']) {
                ob_end_flush();
            }
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_RefreshStatsDashboard::class);
}
