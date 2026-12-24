<?php
// allow-no-test-found: covered through Ajax_GetPaginationLinks by tests/ClientTransportBeaconTest.php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The table endpoint's report-only branch: recognise a client telemetry
 * beacon, journal which attempt it names, and answer it without doing any
 * table work (Bruno timeout cause matrix, coverage req. 6).
 *
 * A beacon is fired by the browser after the last attempt of a failed table
 * request, so by definition it arrives on a site that is already struggling.
 * Running the real query path for it would make a diagnostic channel into a
 * load source, which is why this branch terminates the request itself.
 *
 * Lives beside the endpoint handlers rather than with
 * ABJ404_Solution_ClientTransportReport, which owns reading and journaling
 * the report itself. Emitting an HTTP response is presentation work: the
 * recorder that observes a failed request must not be reaching for the
 * response emitter, or a defect in the endpoint surface can take the evidence
 * channel down with it. The split is enforced by the Diagnostics layer in
 * deptrac.yaml, which is forbidden from depending on Presentation.
 */
final class ABJ404_Solution_AjaxClientReportBeaconResponder {

    /**
     * Journal the beacon and answer it. Returns true when this request was
     * report-only and a response has already been sent, so the caller must
     * stop.
     *
     * Called only after the same nonce and capability gate every other table
     * request passes, so this is not a new unauthenticated write surface.
     *
     * @param RequestSource|null $post The verified POST source the gate returned for this request. Null only from the 4.4.2
     *     table handler, which asks with the request id alone (see answerReleasedCaller()).
     */
    public static function respondIfReportOnly(string $requestId, ?RequestSource $post = null): bool {
        if ($post === null) {
            return self::answerReleasedCaller($requestId);
        }
        if (ABJ404_Solution_AjaxRequestFields::field($post, 'clientReportOnly', '0') !== '1') {
            return false;
        }
        self::markFrameReportOnly();
        // Which attempt this carrier exists to talk about. Recorded on the
        // branch record rather than merged into the report, because it is a
        // fact about the ENVELOPE: the report is the browser's own bounded,
        // trimmable payload, and this has to survive a payload that arrives
        // truncated or unreadable. A beacon fires only after the final attempt
        // of a request failed, so naming an attempt here is itself a verdict --
        // see ABJ404_Solution_DiagnosticClientVerdict::condemnedRequestId().
        $reportedAttemptId = self::reportedAttemptId($post);
        // A beacon fires only after the final attempt of a request failed, so
        // the attempt it names is condemned by the browser's own verdict.
        // Promote its timeline into the durable ledger while it is named.
        if ($reportedAttemptId !== '') {
            ABJ404_Solution_RequestTimelinePromoter::promoteNamed(array(
                'request_id' => $reportedAttemptId,
                'reason' => ABJ404_Solution_StrandedRequestLedger::REASON_CLIENT_REPORTED,
            ));
        }
        $rawThresholdMs = ABJ404_Solution_AjaxRequestFields::field($post, 'clientThresholdMs', '0');
        $thresholdMs = ABJ404_Solution_ExactInteger::readOr($rawThresholdMs, 0, 0);
        // A beacon reporting a parse failure is the one client verdict that
        // can arrive with debug_mode off (this branch always runs), so it is
        // the arming point for the bounded trace window: the NEXT requests of
        // that action get a durable stage trace even on a site that never
        // turned the debug setting on. Support report 521 needed exactly this
        // and had nothing.
        $parseFailureAction = ABJ404_Solution_ClientTransportReport::parseFailureActionInReport(
            ABJ404_Solution_AjaxRequestFields::field($post, 'clientReport'));
        $armedAction = $parseFailureAction !== ''
                && ABJ404_Solution_AjaxDiagnosticRequestPolicy::armTraceForClientParseFailure(
                    $parseFailureAction)
            ? $parseFailureAction : '';
        ABJ404_Solution_AjaxCheckpointLogger::record($requestId, 'client_report_only_branch', array(
            'reported_attempt_id' => $reportedAttemptId,
            'client_threshold_ms' => $thresholdMs === 20000 ? $thresholdMs : 0,
            'client_parse_failure_armed' => $armedAction,
        ));
        if ($thresholdMs === 20000) {
            self::recordThresholdCrossing($reportedAttemptId, $thresholdMs, $requestId);
        }
        ABJ404_Solution_AjaxStageDiagnostics::finishRequest('complete');
        ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
        ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
        ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit(
            array(
                'clientReportReceived' => true,
                'clientThresholdRecorded' => $thresholdMs === 20000,
                'requestId' => $requestId,
            ),
            200
        );
        return true;
    }

    /**
     * Answer a table request that the 4.4.2 table handler already in memory passed on with the request id alone.
     *
     * A request that booted on 4.4.2 while the plugin was being updated runs that release's handler, and this responder is
     * loaded when the handler reaches it, after the files were swapped. Whenever that happens the released contract validator
     * and the released endpoint support are in memory too (a current validator would have refused the request at the handler's
     * first line, and a current support's request reader refuses a released caller), so there is no verified source to take,
     * no current support to read a field through and no validator that can refuse. The handler has passed the nonce and
     * capability gate that guards the current call, so this path verifies the same nonce again before it reads anything (the
     * same check the gate makes, for the same action) and writes nothing: it reads the one report-only flag the way the released
     * handler reads every field (POST first, then the query string) and, for a beacon, stops the request with an acknowledgement
     * that says nothing was recorded. The report the beacon carries was journaled by the stage diagnostics the handler began just
     * before this call; only the attempt promotion, threshold crossing and trace arming are skipped, and the next beacon records
     * them. A request that is not a beacon, or whose nonce does not verify again, returns false and the released handler goes on.
     *
     * Delete with 4.4.2 update support: make $post required and delete this method.
     */
    private static function answerReleasedCaller(string $requestId): bool {
        $post = RequestInput::post();
        $nonce = $post->line('nonce') ?? RequestInput::query()->line('nonce') ?? '';
        if (!wp_verify_nonce($nonce, 'abj404_updatePaginationLink')) {
            return false;
        }
        $flag = $post->line('clientReportOnly') ?? RequestInput::query()->line('clientReportOnly') ?? '0';
        if ($flag !== '1') {
            return false;
        }
        self::markFrameReportOnly();
        ABJ404_Solution_AjaxStageDiagnostics::finishRequest('complete');
        ABJ404_Solution_AjaxAdminEndpointSupport::markAjaxResponseSent();
        ABJ404_Solution_AjaxAdminEndpointSupport::getAndClearAjaxBufferedOutput();
        ABJ404_Solution_AjaxResponseEmitter::sendJsonResponseAndExit(
            array(
                'clientReportReceived' => false,
                'clientThresholdRecorded' => false,
                'requestId' => $requestId,
            ),
            200
        );
        return true;
    }

    /**
     * Tag the request's failure frame as report-only, when the frame in memory can carry the tag.
     *
     * A request that booted on 4.4.2 while the plugin was being updated holds that release's frame, which has no report-only
     * flag, and this responder is loaded after the files were swapped: the tag is diagnostic only, so a released frame is left
     * untagged and the beacon is still answered. The check asks the class in memory rather than trapping the missing method.
     *
     * Delete with 4.4.2 update support: call ABJ404_Solution_RequestFailureFrame::markReportOnly() directly.
     */
    private static function markFrameReportOnly(): void {
        if (method_exists(ABJ404_Solution_RequestFailureFrame::class, 'markReportOnly')) { // @phpstan-ignore function.alreadyNarrowedType (the released class can be in memory)
            ABJ404_Solution_RequestFailureFrame::markReportOnly();
        }
    }

    private static function recordThresholdCrossing(string $reportedAttemptId, int $thresholdMs, string $recordedByRequestId): void {
        if ($reportedAttemptId === '') {
            return;
        }
        $active = ABJ404_Solution_ActiveOperationBreadcrumbs::activeForRequest(
            ABJ404_Solution_AjaxCheckpointLogger::resolveDirectoryPath(),
            $reportedAttemptId
        );
        $operation = $active === array() ? array() : $active[count($active) - 1];
        $fields = array(
            'threshold_ms' => $thresholdMs,
            // The record lands under the reported attempt's id but is written by this report request, so its rusage and pid describe the report request.
            'recorded_by_request_id' => $recordedByRequestId,
            'active_operation_status' => $operation === array() ? 'unavailable' : 'available',
        );
        foreach (array(
            'boundary' => 'active_boundary',
            'operation_id' => 'active_operation_id',
            'operation' => 'active_operation',
            'phase' => 'active_phase',
            'hook' => 'active_hook',
            'callback' => 'active_callback',
            'source' => 'active_source',
            'priority' => 'active_priority',
            'callback_ordinal' => 'active_callback_ordinal',
        ) as $source => $destination) {
            if (array_key_exists($source, $operation)) {
                $fields[$destination] = $operation[$source];
            }
        }
        ABJ404_Solution_AjaxCheckpointLogger::record(
            $reportedAttemptId,
            'client_budget_threshold_crossed',
            $fields
        );
    }

    /**
     * The attempt a beacon is reporting on, or '' when it named none.
     *
     * Normalized through the ledger for the same reason every other id is: an
     * attempt whose own id the ledger refuses was journaled under the ledger's
     * unknown-id sentinel, so that sentinel IS the group the beacon points at,
     * and a raw value compared against an already-normalized journal key could
     * only ever miss. An absent parameter stays '' rather than becoming the
     * sentinel -- "this client named no attempt" (an older client, still
     * riding the attempt's own id) and "this client named one we cannot use"
     * are different findings about the client.
     *
     * @param RequestSource $post The verified POST source of this request.
     */
    private static function reportedAttemptId(RequestSource $post): string {
        $raw = ABJ404_Solution_AjaxRequestFields::field($post, 'reportedAttemptId');
        if ($raw === '') {
            return '';
        }
        return ABJ404_Solution_AjaxRequestLedger::normalizeId($raw);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AjaxClientReportBeaconResponder::class);
}
