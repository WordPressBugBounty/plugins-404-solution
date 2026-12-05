<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin AJAX endpoint: ajaxRefreshHealthBar. Returns data needed to render
 * the redirects-page health bar: high-impact captured-URL count plus
 * redirect status counts (so the JS can compute "active = all - trash" and
 * build the View link).
 *
 * Decoupled from ajaxUpdatePaginationLinks because getHighImpactCapturedCount()
 * can run for tens of seconds on a cold cache against multi-million-row logs;
 * letting it block the table response leaves the page stuck on "Loading".
 */
class ABJ_404_Solution_Ajax_RefreshHealthBar {

    /** @return void */
    public function handle() {
        /** @var ABJ_404_Solution_ViewReadServiceInterface $viewReadService */
        $viewReadService = ABJ_404_Solution_ServiceLocator::get('view_read_service');
        /** @var ABJ_404_Solution_LogsRepositoryInterface $logsRepository */
        $logsRepository = ABJ_404_Solution_ServiceLocator::get('logs_repository');
        $abj404logic = ABJ_404_Solution_ServiceLocator::get('plugin_logic');

        // Nothing in the request body is read until the nonce and capability pass.
        $isPluginAdmin = false;
        $context = ABJ_404_Solution_AjaxAdminEndpointSupport::preAuthContext('ajaxRefreshHealthBar', __CLASS__);
        $context = ABJ_404_Solution_AjaxAdminEndpointSupport::startAjaxDebugContext($context, 'Ajax_RefreshHealthBar::handle');

        try {
            $post = ABJ_404_Solution_AjaxAdminEndpointSupport::requireAdminWithNonceOrRespond(
                'abj404_refreshHealthBar',
                $context,
                'ajaxRefreshHealthBar'
            );
            if ($post === null) {
                return;
            }
            $isPluginAdmin = true;
            if (!ABJ_404_Solution_AjaxRequestContractValidator::requireValidCurrentRequest('ajax-refresh-health-bar', $post)) {
                return;
            }

            $requestId = ABJ_404_Solution_AjaxRequestLedger::normalizeId(
                ABJ_404_Solution_AjaxAdminEndpointSupport::field(
                    $post,
                    'requestId',
                    ABJ_404_Solution_AjaxRequestLedger::UNKNOWN_ID
                )
            );
            $context = ABJ_404_Solution_AjaxAdminEndpointSupport::extendContext($context, array(
                'request_id' => $requestId,
                'page' => ABJ_404_Solution_AjaxAdminEndpointSupport::field($post, 'page'),
                'subpage' => ABJ_404_Solution_AjaxAdminEndpointSupport::field($post, 'subpage'),
            ));

            // Match the pagination AJAX rate limit ceiling. Admin workflows can
            // re-trigger this on filter typing and tab switches.
            if (ABJ_404_Solution_Ajax_Php::consumeRateLimit('refresh_health_bar', 1500, 60)) {
                ABJ_404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure('AJAX rate limit in ajaxRefreshHealthBar.', $context);
                ABJ_404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
                $payload = ABJ_404_Solution_AjaxErrorEnvelope::build('Rate limit exceeded. Please try again later.', null, false);
                ABJ_404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
                ABJ_404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 429);
                return;
            }

            ABJ_404_Solution_AjaxStageDiagnostics::setStage($context, 'redirect_status_counts');
            $statusCounts = $viewReadService->getRedirectStatusCounts();
            // Provide the captured filter constant so JS can build the "View" link.
            $statusCounts['_capturedFilter'] = ABJ404_STATUS_CAPTURED;

            ABJ_404_Solution_AjaxStageDiagnostics::setStage($context, 'high_impact_count');
            $rollupAvailable = $logsRepository->logsHitsTableExists();
            if ($rollupAvailable) {
                $highImpactCapturedCount = $viewReadService->getHighImpactCapturedCount();
            } else {
                $logsRepository->scheduleHitsTableRebuild();
                $highImpactCapturedCount = null;
            }

            $response = array(
                'requestId' => $requestId,
                'highImpactCapturedCount' => $highImpactCapturedCount,
                'rollupAvailable' => $rollupAvailable,
                'statusCounts' => $statusCounts,
            );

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
            ABJ_404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure('AJAX exception in ajaxRefreshHealthBar.', $details, $e);
            $capturedOutput = ABJ_404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
            if ($capturedOutput !== '') {
                $details['buffered_output'] = substr($capturedOutput, 0, 8000);
            }

            ABJ_404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
            $payload = ABJ_404_Solution_AjaxErrorEnvelope::build(
                'Server error while refreshing health bar.',
                $details,
                $isPluginAdmin
            );
            ABJ_404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 500);
            return;
        }
    }
}
