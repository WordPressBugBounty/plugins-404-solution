<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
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
class ABJ404_Solution_Ajax_RefreshHealthBar {

    /** @return void */
    public function handle() {
        /** @var ABJ404_Solution_ViewReadServiceInterface $viewReadService */
        $viewReadService = ABJ404_Solution_ServiceLocator::get('view_read_service');
        /** @var ABJ404_Solution_LogsRepositoryInterface $logsRepository */
        $logsRepository = ABJ404_Solution_ServiceLocator::get('logs_repository');
        $abj404logic = ABJ404_Solution_ServiceLocator::get('plugin_logic');

        // Nothing in the request body is read until the nonce and capability pass.
        $isPluginAdmin = false;
        $context = ABJ404_Solution_AjaxRequestFields::preAuthContext('ajaxRefreshHealthBar', __CLASS__);
        $context = ABJ404_Solution_AjaxAdminEndpointSupport::startAjaxDebugContext($context, 'Ajax_RefreshHealthBar::handle');

        try {
            if (!empty($context['manage_output_buffer'])) {
                @ob_start();
            }
            $post = ABJ404_Solution_AjaxRequestFields::source(ABJ404_Solution_AjaxAdminEndpointSupport::requireAdminWithNonceOrRespond(
                'abj404_refreshHealthBar',
                $context,
                'ajaxRefreshHealthBar'
            ));
            if ($post === null) {
                return;
            }
            $isPluginAdmin = true;
            if (!ABJ404_Solution_AjaxRequestContractValidator::requireValidCurrentRequest('ajax-refresh-health-bar', $post)) {
                return;
            }

            $requestId = ABJ404_Solution_AjaxRequestLedger::normalizeId(
                ABJ404_Solution_AjaxRequestFields::field(
                    $post,
                    'requestId',
                    ABJ404_Solution_AjaxRequestLedger::UNKNOWN_ID
                )
            );
            $context = ABJ404_Solution_AjaxRequestFields::extendContext($context, array(
                'request_id' => $requestId,
                'page' => ABJ404_Solution_AjaxRequestFields::field($post, 'page'),
                'subpage' => ABJ404_Solution_AjaxRequestFields::field($post, 'subpage'),
            ));

            // Match the pagination AJAX rate limit ceiling. Admin workflows can
            // re-trigger this on filter typing and tab switches.
            if (ABJ404_Solution_Ajax_Php::consumeRateLimit('refresh_health_bar', 1500, 60)) {
                ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure('AJAX rate limit in ajaxRefreshHealthBar.', $context);
                ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
                $payload = ABJ404_Solution_AjaxErrorEnvelope::build('Rate limit exceeded. Please try again later.', null, false);
                ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
                ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 429);
                return;
            }

            ABJ404_Solution_AjaxStageDiagnostics::setStage($context, 'redirect_status_counts');
            $statusCounts = $viewReadService->getRedirectStatusCounts();
            // Provide the captured filter constant so JS can build the "View" link.
            $statusCounts['_capturedFilter'] = ABJ404_STATUS_CAPTURED;

            ABJ404_Solution_AjaxStageDiagnostics::setStage($context, 'high_impact_count');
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
            ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure('AJAX exception in ajaxRefreshHealthBar.', $details, $e);
            $capturedOutput = ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
            if ($capturedOutput !== '') {
                $details['buffered_output'] = substr($capturedOutput, 0, 8000);
            }

            ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
            $payload = ABJ404_Solution_AjaxErrorEnvelope::build(
                'Server error while refreshing health bar.',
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
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_RefreshHealthBar::class);
}
