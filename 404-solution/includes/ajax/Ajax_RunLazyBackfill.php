<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Admin AJAX endpoint that advances lazy redirect-table backfills from a browser request.
 */
class ABJ404_Solution_Ajax_RunLazyBackfill {

    public const NONCE_ACTION = 'abj404_runLazyBackfill';

    /**
     * Log canonical work receives at most two seconds inside one shared
     * five-second work budget. The remaining time goes to the redirect pass,
     * which publishes canonical URLs with the other derived fields.
     * Short cooperative slices keep maintenance from monopolizing the shared
     * database while the user opens another admin page. Persisted cursors let
     * the next browser poll resume; a chunk already admitted may finish after
     * its deadline. Daily cron retains its normal per-component budgets.
     */
    private const BROWSER_PASS_BUDGET_SEC = 2.0;
    private const BROWSER_REQUEST_BUDGET_SEC = 5.0;

    /** @return void */
    public function handle(): void {
        // Nothing in the request body is read until the nonce and capability pass.
        $context = ABJ404_Solution_AjaxRequestFields::preAuthContext('abj404_run_lazy_backfill', __CLASS__);
        $context = ABJ404_Solution_AjaxAdminEndpointSupport::startAjaxDebugContext(
            $context,
            'Ajax_RunLazyBackfill::handle'
        );
        $isPluginAdmin = false;

        try {
            if (!empty($context['manage_output_buffer'])) {
                @ob_start();
            }
            $post = ABJ404_Solution_AjaxRequestFields::source(ABJ404_Solution_AjaxAdminEndpointSupport::requireAdminWithNonceOrRespond(
                self::NONCE_ACTION,
                $context,
                'abj404_run_lazy_backfill'
            ));
            if ($post === null) {
                return;
            }
            $isPluginAdmin = true;
            if (!ABJ404_Solution_AjaxRequestContractValidator::requireValidCurrentRequest('ajax-run-lazy-backfill', $post)) {
                return;
            }
            $context = ABJ404_Solution_AjaxRequestFields::extendContext($context, array(
                'subpage' => ABJ404_Solution_AjaxRequestFields::field($post, 'subpage'),
            ));

            if (ABJ404_Solution_Ajax_Php::consumeRateLimit('run_lazy_backfill', 120, 60)) {
                ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure(
                    'AJAX rate limit in abj404_run_lazy_backfill.',
                    $context
                );
                ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
                $payload = ABJ404_Solution_AjaxErrorEnvelope::build(
                    'Rate limit exceeded. Please try again later.',
                    null,
                    false
                );
                ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
                ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 429);
                return;
            }

            if (!$this->runBackfillPass($context)) {
                ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
                $payload = ABJ404_Solution_AjaxErrorEnvelope::build(
                    'Server error while running lazy backfill.',
                    array('context' => $context, 'reason' => 'database_upgrades service unavailable'),
                    $isPluginAdmin
                );
                ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
                ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 500);
                return;
            }

            $response = array(
                'sorts' => array(
                    'url' => $this->sortStatus('url'),
                    'dest' => $this->sortStatus('dest'),
                ),
            );
            // Sort controls can become usable before the larger log backlog
            // finishes. Keep those states separate so the browser continues
            // maintenance without keeping an already-ready sort unavailable.
            $response['maintenance'] = array('complete' => $this->maintenanceComplete($response['sorts']));

            ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
            ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
            ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit(
                array('success' => true, 'data' => $response),
                200
            );
        } catch (\Throwable $e) {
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
            ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure(
                'AJAX exception in abj404_run_lazy_backfill.',
                $details,
                $e
            );
            $capturedOutput = ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
            if ($capturedOutput !== '') {
                $details['buffered_output'] = substr($capturedOutput, 0, 8000);
            }

            ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
            $payload = ABJ404_Solution_AjaxErrorEnvelope::build(
                'Server error while running lazy backfill.',
                $details,
                $isPluginAdmin
            );
            ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 500);
        } finally {
            // A handler that answers exits; this closes the buffer when it returns or throws instead.
            if (!empty($context['manage_output_buffer']) && ob_get_level() > $context['ob_level_before']) {
                ob_end_flush();
            }
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function runBackfillPass(array $context): bool {
        $upgrades = class_exists('ABJ404_Solution_ServiceLocator') ? ABJ404_Solution_ServiceLocator::optional('database_upgrades') : null;
        if (!is_object($upgrades) || !method_exists($upgrades, 'components')) {
            ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailure(
                'Lazy backfill skipped because database_upgrades service is unavailable.',
                $context
            );
            return false;
        }

        $components = $upgrades->components();
        $deadline = ABJ404_Solution_ServiceLocator::clock()->nowFloat() + self::BROWSER_REQUEST_BUDGET_SEC;
        if (is_object($components) && method_exists($components, 'canonicalUrlBackfillUpgrade')) {
            $canonical = $components->canonicalUrlBackfillUpgrade();
            if (is_object($canonical) && method_exists($canonical, 'backfillLogsv2CanonicalUrl')) {
                $canonicalBudget = min(self::BROWSER_PASS_BUDGET_SEC, max(0.0, $deadline - ABJ404_Solution_ServiceLocator::clock()->nowFloat()));
                $canonical->backfillLogsv2CanonicalUrl($canonicalBudget);
            }
        }
        if (is_object($components) && method_exists($components, 'redirectsDenormBackfillUpgrade')) {
            $denorm = $components->redirectsDenormBackfillUpgrade();
            if (is_object($denorm) && method_exists($denorm, 'runDeferredDenormBackfillPass')) {
                $remainingBudget = max(0.0, $deadline - ABJ404_Solution_ServiceLocator::clock()->nowFloat());
                $denorm->runDeferredDenormBackfillPass($remainingBudget);
            }
        }

        return true;
    }

    /** @param array<string, array{ready:bool,percent:int,status:string,message:string}> $sorts */
    private function maintenanceComplete(array $sorts): bool {
        if (!$sorts['url']['ready'] || !$sorts['dest']['ready']) {
            return false;
        }
        $dbCore = class_exists('ABJ404_Solution_ServiceLocator') ? ABJ404_Solution_ServiceLocator::optional('db_core') : null;
        if (!$dbCore instanceof ABJ404_Solution_DatabaseCore) {
            return false;
        }
        // A fresh reader avoids reusing a pre-drain request cache. Its shared
        // completion contract checks both the latch and actual NULL rows.
        $canonical = new ABJ404_Solution_LogsHitsCanonicalUrlJoinHelper($dbCore);
        return $canonical->isRedirectsCanonicalUrlBackfillComplete()
            && $canonical->isLogsv2CanonicalUrlBackfillComplete();
    }

    /**
     * @return array{ready: bool, percent: int, status: string, message: string}
     */
    private function sortStatus(string $orderby): array {
        $viewRead = class_exists('ABJ404_Solution_ServiceLocator') ? ABJ404_Solution_ServiceLocator::optional('view_read_service') : null;
        if (!is_object($viewRead)
            || !method_exists($viewRead, 'sortReadinessStatusForOrderby')
            || !method_exists($viewRead, 'sortBackfillPercentForOrderby')) {
            return array(
                'ready' => false,
                'percent' => 0,
                'status' => 'unavailable',
                'message' => '',
            );
        }

        $status = (string)$viewRead->sortReadinessStatusForOrderby($orderby);
        $ready = $status === ABJ404_Solution_ViewReadServiceInterface::SORT_READINESS_READY;
        $percent = $ready ? 100 : max(0, min(99, (int)$viewRead->sortBackfillPercentForOrderby($orderby)));
        $message = $ready ? '' : sprintf(
            /* translators: %d: percent of the sort preparation that is complete */
            __('Sorting by this column is being prepared for your number of URLs (%d%% complete). The list shows newest first until it is ready.', '404-solution'),
            $percent
        );

        return array(
            'ready' => $ready,
            'percent' => $percent,
            'status' => $status,
            'message' => $message,
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_RunLazyBackfill::class);
}
