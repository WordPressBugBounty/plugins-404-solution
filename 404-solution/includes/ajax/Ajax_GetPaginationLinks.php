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
 * Admin AJAX endpoint: ajaxUpdatePaginationLinks. Serves the admin redirects,
 * captured, and logs tables: fetches the subpage-specific table HTML, status
 * tab counts, pagination links, and the current data signature for client
 * change detection. The single-table denorm read (denorm Step 3b) is always
 * serveable. Identical overlapping requests share a bounded response flight;
 * followers release their worker immediately. All exceptions route through
 * handlePaginationLinksException for a consistent diagnostics envelope.
 *
 * This class owns the request boundary only: reading and normalizing the input,
 * authorization, rate limiting, choosing between the background poll and the
 * foreground build, and emitting a response or an error envelope. Building the
 * response body belongs to ABJ404_Solution_AdminTableResponseParts.
 */
class ABJ404_Solution_Ajax_GetPaginationLinks {

    /** @return void */
    public function handle() {
        // Nothing in the request body is read until the nonce and capability pass, so the context that
        // logs a refused request carries only what the transport itself states.
        $context = ABJ404_Solution_AjaxRequestFields::preAuthContext(
            'ajaxUpdatePaginationLinks', __CLASS__);
        $checkpointRequestId = ABJ404_Solution_AjaxDiagnosticRequestPolicy::instrumentedRequestId($context);

        /** @var ABJ404_Solution_ViewReadServiceInterface $viewReadService */
        $viewReadService = ABJ404_Solution_AjaxCheckpointLogger::around(
            $checkpointRequestId,
            'service_resolve_view_read_service',
            static fn() => ABJ404_Solution_ServiceLocator::get('view_read_service')
        );
        $abj404logic = ABJ404_Solution_AjaxCheckpointLogger::around(
            $checkpointRequestId,
            'service_resolve_plugin_logic',
            static fn() => ABJ404_Solution_ServiceLocator::get('plugin_logic')
        );
        global $abj404view;

        $isPluginAdmin = false;
        $context = ABJ404_Solution_AjaxAdminEndpointSupport::startAjaxDebugContext($context, 'Ajax_GetPaginationLinks::handle');

        try {
            if (!empty($context['manage_output_buffer'])) {
                @ob_start();
            }
            // Entering the handler proper: authorization, queries and rendering.
            // A census row stranded here is a request that never finished its own
            // work, which is a different bug from one that finished in 1.3s and
            // then held its worker for three minutes (report 193's actual shape).
            ABJ404_Solution_SameSiteRequestCensus::markPhase(
                ABJ404_Solution_SameSiteRequestCensus::PHASE_HANDLER);

            $post = ABJ404_Solution_AjaxRequestFields::source(ABJ404_Solution_AjaxAdminEndpointSupport::requireAdminWithNonceOrRespond(
                'abj404_updatePaginationLink',
                $context,
                'ajaxUpdatePaginationLinks'
            ));
            if ($post === null) {
                return;
            }
            $isPluginAdmin = true;
            ABJ404_Solution_AjaxRequestContractValidator::enforceCurrentRequest('ajax-update-pagination', $post);

            $field = static fn(string $name, string $default = ''): string =>
                ABJ404_Solution_AjaxRequestFields::field($post, $name, $default);
            // Normalize the request ID as soon as the request is trusted, so every later checkpoint pair
            // (matrix coverage req. 2) correlates to this request.
            $requestId = ABJ404_Solution_AjaxRequestLedger::normalizeId(
                $field('requestId', ABJ404_Solution_AjaxRequestLedger::UNKNOWN_ID));
            $rowsPerPage = absint($field('rowsPerPage'));
            $subpage = $field('subpage');
            $page = $field('page');
            $filterText = $field('filterText');
            $filter = $field('filter');
            $orderby = $field('orderby');
            $detectOnly = $field('detectOnly', '0') === '1';
            $part = self::normalizePart($field('part', 'all'));
            $cacheMode = self::normalizeCacheMode($field('cacheMode', 'normal'));
            $currentSignature = self::normalizeCurrentSignature($field('currentSignature'));
            $retryCount = min(2, absint($field('retryCount', '0')));
            $detachAbPayloadKey = ABJ404_Solution_DetachAbExperiment::payloadKey(array(
                'subpage' => $subpage, 'page' => $page,
                'rows_per_page' => $rowsPerPage, 'filter_text' => $filterText,
                'filter' => $filter, 'orderby' => $orderby,
                'detect_only' => $detectOnly ? 1 : 0, 'cache_mode' => $cacheMode,
                'current_signature' => $currentSignature,
            ));
            // Ledger identity fields join this workload fingerprint to the browser session.
            $ledger = ABJ404_Solution_AjaxRequestLedger::readFields($post);
            $context = ABJ404_Solution_AjaxRequestFields::extendContext($context, array_merge(array(
                'page' => $page,
                'subpage' => $subpage,
                'rowsPerPage' => $rowsPerPage,
                'filterText_length' => strlen($filterText),
                'filter' => $filter,
                'orderby' => $orderby,
                'part' => $part,
                'detach_ab_payload_key' => $detachAbPayloadKey,
                'request_id' => $requestId,
                'retry_count' => $retryCount,
                'detectOnly' => $detectOnly ? 1 : 0,
                'cacheMode' => $cacheMode,
                'currentSignature_length' => strlen($currentSignature),
            ), $ledger));
            $checkpointRequestId = ABJ404_Solution_AjaxDiagnosticRequestPolicy::instrumentedRequestId($context);
            ABJ404_Solution_AjaxRequestLedger::recordHeaderMismatchIfAny(
                $checkpointRequestId, (string)$ledger['header_request_id']);
            ABJ404_Solution_RequestPhaseTimeline::stamp('auth');
            ABJ404_Solution_SameSiteRequestCensus::markAuthorized();

            // First-attempt diagnostics stay on the zero-write fast path. A browser
            // retry means the user already observed a transient failure, so
            // arm the durable flight recorder now that nonce and admin access
            // have been proved. Never trust raw retryCount before this point.
            if ($retryCount > 0) {
                $context = ABJ404_Solution_AjaxAdminEndpointSupport::
                    armAuthorizedRetryDiagnostics($context);
                $checkpointRequestId = ABJ404_Solution_AjaxDiagnosticRequestPolicy::
                    instrumentedRequestId($context);
                self::promoteNamedRetryParent($context);
            }

            // Rate limiting to prevent abuse. High ceilings: this endpoint is hit by first-paint
            // table loads, filter typing, pagination, and background detect-only checks.
            $maxRequestsPerMinute = $detectOnly ? 3000 : 1500;
            if (!self::checkRateLimitOrRespond($maxRequestsPerMinute, $context)) {
                return;
            }
            ABJ404_Solution_AjaxStageDiagnostics::beginRequest($context);
            ABJ404_Solution_AdminTableResponseParts::beginRead();
            if (ABJ404_Solution_AjaxClientReportBeaconResponder::respondIfReportOnly($requestId, $post)) {
                return;
            }

            // Update the perpage option (but only if provided). Some environments may omit
            // rowsPerPage on Enter key events; avoid unnecessary option writes. Wrapped as
            // its own checkpoint pair: the elapsed time includes any update_option hook
            // callbacks other plugins have registered (matrix coverage req. 2).
            if ($part === 'all' || $part === 'table') {
                ABJ404_Solution_AjaxCheckpointLogger::around(
                    $checkpointRequestId,
                    'update_per_page_option',
                    static function () use ($abj404logic, $rowsPerPage) {
                        self::updatePerPageOption($abj404logic, $rowsPerPage);
                    }
                );
            }

            /** @var ABJ404_Solution_View $view */
            $view = ABJ404_Solution_AjaxAdminEndpointSupport::resolveViewInstance($abj404view);

            $token = $field('flightToken');
            if ($token !== '' && preg_match('/^[0-9a-f]{64}$/D', $token) !== 1) {
                throw new ABJ404_Solution_ViewQueryFailureException('Invalid flightToken.', array(
                    'code' => 'TABLE_FLIGHT_TOKEN', 'hint' => 'Start a new table request.'));
            }
            // Resolve once, then pin the renderer to these same effective
            // options. Omitted sort/page inputs cannot collide with a different
            // saved preference, and another request cannot change this build.
            $tableOptions = $abj404logic->settingsUpdate()->getTableOptions((string)$subpage);
            $user = wp_get_current_user();
            $userFields = get_object_vars($user);
            $capabilities = is_array($userFields['allcaps'] ?? null) ? $userFields['allcaps'] : array();
            ksort($capabilities);
            $identity = array(
                'version' => 1, 'blog' => get_current_blog_id(), 'user' => $context['user_id'],
                'access' => $capabilities, 'session' => wp_get_session_token(), 'locale' => get_locale(),
                'page' => $page, 'subpage' => $subpage, 'part' => $part, 'options' => $tableOptions,
                'detectOnly' => $detectOnly, 'cacheMode' => $cacheMode, 'currentSignature' => $currentSignature,
            );
            $flight = new ABJ404_Solution_AdminTableFlight();
            $data = $flight->admitOrReplayResponse($identity, array('token' => $token,
                'started_at' => self::requestStartForFlight()),
                static function () use ($part, $subpage, $view, $viewReadService, $detectOnly,
                    $currentSignature, $tableOptions, &$context): array {
                    return ABJ404_Solution_AdminTableResponseParts::buildForMode(array(
                        'part' => $part, 'subpage' => $subpage, 'view' => $view,
                        'viewReadService' => $viewReadService, 'tableOptions' => $tableOptions,
                        'detectOnly' => $detectOnly, 'currentSignature' => $currentSignature,
                        'queryTimeoutSeconds' => ABJ404_Solution_AdminTableResponseParts::queryBudgetOptions($detectOnly)['_abj404_query_timeout'],
                    ), $context);
                });
            $data['requestId'] = $requestId;
            $data['retryCount'] = $retryCount;

            ABJ404_Solution_AjaxStageDiagnostics::finishRequest('complete');
            ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
            ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
            ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($data, 200);
            return;

        } catch (ABJ404_Solution_AjaxContractViolationException $e) {
            // A request the public contract rejects was never a handler run: the caller gets the
            // violation as before the gate moved ahead of validation, not a handler-failure report.
            throw $e;
        } catch (Throwable $e) {
            ABJ404_Solution_AjaxStageDiagnostics::finishRequest('error');
            self::handlePaginationLinksException(
                $e, $isPluginAdmin, $context
            );
            return;
        } finally {
            // A handler that answers exits; this closes the buffer when it returns or throws instead.
            if (!empty($context['manage_output_buffer']) && ob_get_level() > $context['ob_level_before']) {
                ob_end_flush();
            }
        }
    }

    /** @return float A valid request-start anchor for the table flight. */
    private static function requestStartForFlight(): float {
        $requestStart = RequestInput::server()->float('REQUEST_TIME_FLOAT');
        if ($requestStart === null || $requestStart <= 0) {
            return ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        }
        return $requestStart;
    }

    private static function normalizeCacheMode(string $cacheModeRaw): string {
        return in_array($cacheModeRaw, array('normal', 'cache_or_pending', 'refresh_cache'), true)
            ? $cacheModeRaw : 'normal';
    }

    private static function normalizePart(string $partRaw): string {
        return in_array($partRaw, array('all', 'table', 'counts', 'pagination'), true)
            ? $partRaw : 'all';
    }

    private static function normalizeCurrentSignature(string $currentSignature): string {
        $currentSignature = strtolower(trim($currentSignature));
        if (strlen($currentSignature) > 128) {
            return substr($currentSignature, 0, 128);
        }
        return $currentSignature;
    }

    /**
     * Promote the named parent attempt's timeline into the durable ledger.
     * The retry names the attempt it follows up on; the parent finished (or
     * vanished) before this request started, and its own record is the only
     * account of what the browser observed. A retry that names no parent
     * promotes nothing.
     *
     * @param array<string, mixed> $context
     * @return void
     */
    private static function promoteNamedRetryParent(array $context): void {
        $parentId = $context['retry_parent_id'] ?? '';
        if (!is_scalar($parentId) || (string)$parentId === '') {
            return;
        }
        ABJ404_Solution_RequestTimelinePromoter::promoteNamed(array(
            'request_id' => (string)$parentId,
            'reason' => ABJ404_Solution_StrandedRequestLedger::REASON_RETRY_PARENT,
        ));
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function checkRateLimitOrRespond(int $maxRequestsPerMinute, array $context): bool {
        $checkpointRequestId = ABJ404_Solution_AjaxDiagnosticRequestPolicy::instrumentedRequestId($context);
        $rateLimited = ABJ404_Solution_AjaxCheckpointLogger::around(
            $checkpointRequestId,
            'rate_limit_check',
            static fn() => ABJ404_Solution_Ajax_Php::consumeRateLimit('update_pagination', $maxRequestsPerMinute, 60)
        );
        if (!$rateLimited) {
            return true;
        }

        ABJ404_Solution_AjaxCheckpointLogger::record($checkpointRequestId, 'rate_limit_branch', array(
            'max_requests_per_minute' => $maxRequestsPerMinute,
        ));
        ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailureBranch(
            'rate_limit',
            'AJAX rate limit in ajaxUpdatePaginationLinks.',
            static fn() => $context
        );
        ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
        $payload = ABJ404_Solution_AjaxErrorEnvelope::build('Rate limit exceeded. Please try again later.', null, false);
        ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
        ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 429);
        return false;
    }

    /**
     * @param mixed $abj404logic
     */
    private static function updatePerPageOption($abj404logic, int $rowsPerPage): void {
        if ($rowsPerPage <= 0 || !is_object($abj404logic)) {
            return;
        }
        if (method_exists($abj404logic, 'adminActions')) {
            $abj404logic->adminActions()->updatePerPageOption($rowsPerPage);
            return;
        }
        if (method_exists($abj404logic, 'updatePerPageOption')) {
            $abj404logic->updatePerPageOption($rowsPerPage);
        }
    }

    /**
     * Handle endpoint exceptions with the standard admin diagnostics envelope.
     * @param Throwable $e
     * @param bool $isPluginAdmin
     * @param array<string, mixed> $context
     * @return void
     */
    private static function handlePaginationLinksException(
        Throwable $e, bool $isPluginAdmin, array $context
    ): void {
        $failure = ABJ404_Solution_AjaxAdminEndpointSupport::safeLogAjaxFailureBranch(
            'exception_caught',
            'AJAX exception in ajaxUpdatePaginationLinks.',
            static function () use ($e, $isPluginAdmin, $context): array {
                $resolvedIsPluginAdmin = ABJ404_Solution_AjaxAdminEndpointSupport::
                    resolveIsPluginAdminFallback($isPluginAdmin, true);
                if (isset($GLOBALS['abj404_ajax_context'])
                        && is_array($GLOBALS['abj404_ajax_context'])) {
                    $GLOBALS['abj404_ajax_context']['is_plugin_admin'] = $resolvedIsPluginAdmin;
                }
                $details = ABJ404_Solution_AjaxFailureDetailsBuilder::pagination($e, $context);
                return array(
                    'is_plugin_admin' => $resolvedIsPluginAdmin,
                    'details' => $details,
                );
            },
            $e
        );
        if (!is_array($failure)) {
            $failure = array();
        }
        $isPluginAdmin = (bool)($failure['is_plugin_admin'] ?? $isPluginAdmin);
        $details = isset($failure['details']) && is_array($failure['details'])
            ? $failure['details']
            : array();
        $capturedOutput = ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
        if ($capturedOutput !== '') {
            $details['buffered_output'] = substr($capturedOutput, 0, 8000);
        }

        ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
        $payload = ABJ404_Solution_AjaxErrorEnvelope::build(
            'Server error while updating the table.',
            $details,
            $isPluginAdmin
        );
        $responseRequestId = $context['request_id'] ?? null;
        $responseRetryCount = $context['retry_count'] ?? null;
        $payload['requestId'] = is_string($responseRequestId) ? $responseRequestId : 'unknown00';
        $payload['retryCount'] = min(
            2,
            ABJ404_Solution_ExactInteger::readOr($responseRetryCount, 0, 0)
        );
        ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit($payload, 500);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_GetPaginationLinks::class);
}
