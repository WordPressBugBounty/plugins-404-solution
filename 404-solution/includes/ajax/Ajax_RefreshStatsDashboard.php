<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin AJAX endpoint: ajaxRefreshStatsDashboard. Refreshes the stats
 * dashboard snapshot, compares its hash against the client's last-known
 * hash, and reports whether new content is available so the JS poller can
 * trigger a redraw only on change.
 */
class ABJ_404_Solution_Ajax_RefreshStatsDashboard {

    /** @return void */
    public function handle() {
        $statsRepository = ABJ_404_Solution_StatsRepositoryResolver::resolve(__CLASS__);
        $abj404logic = ABJ_404_Solution_ServiceLocator::get('plugin_logic');

        // Nothing in the request body is read until the nonce and capability pass.
        $isPluginAdmin = false;
        $context = ABJ_404_Solution_AjaxAdminEndpointSupport::preAuthContext('ajaxRefreshStatsDashboard', __CLASS__);
        $context = ABJ_404_Solution_AjaxAdminEndpointSupport::startAjaxDebugContext($context, 'Ajax_RefreshStatsDashboard::handle');

        try {
            $post = ABJ_404_Solution_AjaxAdminEndpointSupport::requireAdminWithNonceOrRespond(
                'abj404_refreshStatsDashboard',
                $context,
                'ajaxRefreshStatsDashboard'
            );
            if ($post === null) {
                return;
            }
            $isPluginAdmin = true;
            if (!ABJ_404_Solution_AjaxRequestContractValidator::requireValidCurrentRequest('ajax-refresh-stats-dashboard', $post)) {
                return;
            }

            $currentHash = ABJ_404_Solution_AjaxAdminEndpointSupport::field($post, 'currentHash');
            $context = ABJ_404_Solution_AjaxAdminEndpointSupport::extendContext($context, array(
                'page' => ABJ_404_Solution_AjaxAdminEndpointSupport::field($post, 'page'),
                'subpage' => ABJ_404_Solution_AjaxAdminEndpointSupport::field($post, 'subpage'),
            ));

            if (ABJ_404_Solution_Ajax_Php::consumeRateLimit('refresh_stats_dashboard', 30, 60)) {
                ABJ_404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure('AJAX rate limit in ajaxRefreshStatsDashboard.', $context);
                ABJ_404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
                $payload = ABJ_404_Solution_AjaxErrorEnvelope::build('Rate limit exceeded. Please try again later.', null, false);
                ABJ_404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
                ABJ_404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 429);
                return;
            }

            $snapshot = $statsRepository->refreshStatsDashboardSnapshot(false);
            $newHash = $snapshot['hash'];
            $state = $snapshot['state'] ?? 'ready';
            $pending = $state !== 'ready';
            $hasUpdate = (!$pending && $newHash !== '' && ($currentHash === '' || $newHash !== $currentHash));

            if ($state === 'pending') {
                ABJ_404_Solution_ServiceLocator::get('stats_rollup')->armAuthenticatedAjaxContinuation();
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
            ABJ_404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
            ABJ_404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
            ABJ_404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($response, 200);
            return;

        } catch (Throwable $e) {
            $isPluginAdmin = ABJ_404_Solution_AjaxAdminEndpointSupport::resolveIsPluginAdminFallback($isPluginAdmin);

            $details = array(
                'exception' => array(
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                ),
                'context' => $context,
            );
            ABJ_404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure('AJAX exception in ajaxRefreshStatsDashboard.', $details, $e);
            $capturedOutput = ABJ_404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
            if ($capturedOutput !== '') {
                $details['buffered_output'] = substr($capturedOutput, 0, 8000);
            }

            ABJ_404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
            $payload = ABJ_404_Solution_AjaxErrorEnvelope::build(
                'Server error while refreshing stats.',
                $details,
                $isPluginAdmin
            );
            ABJ_404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 500);
            return;
        }
    }
}
