<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\HostPathRedactor;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\Redactor;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\RequestCredentialRedactor;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The browser's half of the request ledger (Bruno timeout cause matrix,
 * coverage req. 6).
 *
 * The server flight recorder can prove what PHP did with a request. It cannot
 * prove that the request ever left the browser, how long it sat in the browser
 * connection queue, whether response headers arrived and the body then stalled,
 * or whether the completion callback lost a race to jQuery's timeout timer.
 * Only the browser can answer those, and only if what it observed gets back
 * here. This class is where it lands.
 *
 * Two arrival routes, both authenticated exactly like a normal table request:
 *
 *   1. Riding the next table request's params (the primary route: the client
 *      attaches its previous attempt's record to the following request, so the
 *      evidence arrives even if the admin never sends a support request).
 *   2. A clientReportOnly beacon fired after the last attempt of a failed
 *      request, which does no table work and returns immediately.
 *
 * Reports are journaled through ABJ404_Solution_AjaxCheckpointLogger rather
 * than the trace class, for the same reason the server checkpoints are: a
 * defect in the component under investigation must not be able to erase the
 * evidence about it. The payload is treated as untrusted text throughout: it
 * is length-bounded, parsed defensively, and never echoed back to any client.
 *
 * The browser's DRAINED attempt buffer (what a support request POSTs whole)
 * is not a request parameter and has its own rules; that half lives in
 * ABJ404_Solution_DrainedTelemetryBuffer.
 */
final class ABJ404_Solution_ClientTransportReport {

    /**
     * Hard bound on a single client report. The client trims its own record to
     * 4000 characters before sending; this is the server refusing to journal
     * more than that regardless of what actually arrives.
     */
    const MAX_REPORT_BYTES = 4096;

    /** Browser transport measurements and the existing concurrent-control receipt. */
    const REPORT_FIELDS = array(
        'v', 'id', 'rid', 'sid', 'parent', 'part', 'subpage', 'attempt', 'build', 'buildModules',
        'assets', 'timeoutMs', 'sentAt', 't0', 'inflightAtSend', 'inflightIdsAtSend',
        'tabsAtSend', 'foreignInflightAtSend', 'storage_health', 'transports', 'events',
        'eventsDropped', 'rs', 'status', 'bytes', 'firstHeadersMs', 'headers', 'outcome', 'jq',
        'durationMs', 'rt', 'rtState', 'transport', 'env', 'bodyShape', 'bodyExcerpt',
        'bodyExcerptStatus', 'headersStatus', 'fieldsDropped', 'kind', 'controlForRequestId', 'controlRequestId',
        'tableStartedAt', 'tableEndedAt', 'controlStartedAt', 'controlEndedAt', 'tableOutcome',
        'deliverable', 'deliveryRevision',
        'receipt', 'overlap', 'decoded', 'truncated_on_arrival', 'json_error', 'raw_length',
        'raw_head_status',
    );

    /** Same response-header allowlist as the browser transport recorder. */
    const RESPONSE_HEADERS = array('cf-ray', 'x-abj404-request-id', 'content-encoding',
        'content-length', 'x-litespeed-cache', 'x-turbo-charged-by', 'server');

    /**
     * The endpoint a response part belongs to, for the one question that has
     * to be answered from the part alone: a report-only beacon always travels
     * on the table action, so when a health bar attempt fails to parse, the
     * part is the only field naming the endpoint whose body was not JSON.
     * Unmapped parts (table, counts, pagination, absent, unrecognized) are
     * the table endpoint, the action the beacon itself arrives on.
     */
    const PARSE_FAILURE_ACTION_BY_PART = array(
        'health' => 'ajaxRefreshHealthBar',
    );

    const PARSE_FAILURE_DEFAULT_ACTION = 'ajaxUpdatePaginationLinks';

    /**
     * Read, bound, and journal whatever the browser said about a previous
     * attempt, plus the build identity of the JavaScript that said it. Never
     * throws: a malformed or absent report must not affect the request that
     * carried it.
     */
    public static function journal(string $requestId): void {
        try {
            $build = self::field('clientBuild');
            $buildModules = self::field('clientBuildModules');
            $inflight = self::field('clientInflight');
            $tabs = self::field('clientTabs');
            $foreignInflight = self::field('clientForeignInflight');
            $storageHealth = self::field('clientStorageHealth');
            if ($build !== '' || $inflight !== '' || $tabs !== '' || $foreignInflight !== '' ||
                    $storageHealth !== '') {
                // What the client said about ITSELF at send time: which
                // JavaScript is executing, how many other plugin requests that
                // tab already had open, how many admin tabs of the page are
                // open at all, and how much non-plugin AJAX the tab had
                // outstanding. The last two are the browser's half of the
                // same-site contention the server counts in
                // ABJ404_Solution_SameSiteRequestCensus; neither used to be
                // recorded anywhere, so a cross-tab cause could not even be
                // suspected from the evidence that survived. The previous
                // attempt's story is a separate record below.
                ABJ404_Solution_AjaxCheckpointLogger::record(
                    $requestId,
                    'client_send_state',
                    array_merge(
                        ABJ404_Solution_ClientBuildFingerprint::compare($build, $buildModules),
                        array(
                            'inflight' => ctype_digit($inflight) ? (int)$inflight : null,
                            'inflight_ids' => substr(
                                self::field('clientInflightIds'), 0, 256),
                            // -1 is the client's own "could not observe this",
                            // and it is preserved rather than folded into null:
                            // an unobservable channel and an absent parameter
                            // are different findings about the client.
                            'open_tabs' => self::signedCountOrNull($tabs),
                            'foreign_inflight' => self::signedCountOrNull($foreignInflight),
                            'storage_health' => self::parseStorageHealth($storageHealth),
                        )
                    )
                );
            }
            $report = self::readReport();
            if ($report === null) {
                return;
            }
            // Nested under one key, never spread across the record: the
            // envelope's own fields (request_id, event, ts, pid) are the join
            // keys the whole journal is read by, and a client that sent a
            // field with one of those names would otherwise overwrite them and
            // forge the identity of its own evidence.
            if (ABJ404_Solution_ConcurrentControlReceipt::isBrowserReceipt($report)) {
                ABJ404_Solution_ConcurrentControlReceipt::journal(array(
                    'carrierRequestId' => $requestId,
                    'sessionId' => ABJ404_Solution_Utf8SafeRecord::clip(self::field('sessionId'), 64),
                    'report' => $report,
                ));
                return;
            }
            ABJ404_Solution_AjaxCheckpointLogger::record(
                $requestId, 'client_prior_attempt',
                array('report' => $report));
        } catch (Throwable $e) {
            ABJ404_Solution_AjaxCheckpointLogger::record($requestId, 'client_report_error', array(
                'message' => substr($e->getMessage(), 0, 200),
            ));
        }
    }

    /**
     * Retain only a safe failure receipt after authorization, even with full
     * tracing unarmed. Healthy requests write nothing through this path.
     * @param array<string, mixed> $context
     */
    public static function retainFailure(array $context): void {
        try {
            $raw = self::field('clientReport');
            if ($raw === '' || strlen($raw) > self::MAX_REPORT_BYTES) { return; }
            $report = json_decode($raw, true, 12);
            if (!is_array($report)) { return; }
            ABJ404_Solution_AjaxFailureReporter::recordClientFailure(array(
                'report' => self::normalizeRecord($report),
                'reported_attempt_id' => self::field('reportedAttemptId'),
                'subpage' => $context['subpage'] ?? '', 'retry_count' => $context['retry_count'] ?? 0,
            ));
        } catch (Throwable $e) {
            abj404_logPhpFallback('client-failure-receipt', 'retention failed (code '
                . $e->getCode() . '): ' . $e->getMessage());
        }
    }

    /**
     * The action whose body a client report says failed to parse, or '' when
     * it describes no parse failure. The verdict is jQuery's own word
     * ('parsererror' as jq or outcome); a timeout says nothing about JSON
     * delivery and must not arm anything. The part names the endpoint, see
     * PARSE_FAILURE_ACTION_BY_PART. Bounded like readReport(): untrusted text.
     */
    public static function parseFailureActionInReport(string $raw): string {
        $decoded = json_decode(substr($raw, 0, self::MAX_REPORT_BYTES), true);
        if (!is_array($decoded)) {
            return '';
        }
        $jq = isset($decoded['jq']) && is_scalar($decoded['jq']) ? (string)$decoded['jq'] : '';
        $outcome = isset($decoded['outcome']) && is_scalar($decoded['outcome'])
            ? (string)$decoded['outcome'] : '';
        if ($jq !== 'parsererror' && $outcome !== 'parsererror') {
            return '';
        }
        $part = isset($decoded['part']) && is_scalar($decoded['part']) ? (string)$decoded['part'] : '';
        return self::PARSE_FAILURE_ACTION_BY_PART[$part] ?? self::PARSE_FAILURE_DEFAULT_ACTION;
    }

    /**
     * Normalize untrusted browser records before storage or support delivery.
     * Rich timing/control measurements survive; request material cannot become
     * a new diagnostic field merely because a client supplied its name.
     * @param array<array-key, mixed> $record
     * @return array<string, mixed>
     */
    public static function normalizeRecord(array $record): array {
        $allowed = array();
        foreach (self::withoutCredentials($record) as $field => $value) {
            if (is_string($field) && in_array($field, self::REPORT_FIELDS, true)) {
                $allowed[$field] = $value;
            }
        }
        if (array_key_exists('raw_head', $record)) {
            $allowed['raw_head_status'] = 'omitted_unparseable';
        }
        return self::redactReportBodyExcerpt($allowed);
    }

    /**
     * Sanitize historical JSONL too: automatic evidence can predate the writer.
     * Unrelated records and section text retain their exact bytes.
     */
    public static function sanitizeJournalExcerpt(string $excerpt): string {
        return implode("\n", array_map(array(self::class, 'sanitizeJournalLine'), explode("\n", $excerpt)));
    }

    /**
     * The event identifies historical client data even when its JSON is damaged.
     * Unreadable client data becomes an unavailable finding, never raw text.
     */
    public static function sanitizeJournalLine(string $line): string {
        if (strpos($line, 'client_prior_attempt') === false
                && strpos($line, 'concurrent_control_client_receipt') === false) { return $line; }
        $record = json_decode($line, true);
        if (!is_array($record)) {
            if (preg_match('/"event"\s*:\s*"(client_prior_attempt|concurrent_control_client_receipt)"/',
                    $line, $matches) !== 1) { return $line; }
            $record = array('event' => $matches[1]);
        }
        if (!in_array($record['event'] ?? '',
                array('client_prior_attempt', 'concurrent_control_client_receipt'), true)) { return $line; }
        if (is_array($record['report'] ?? null)) {
            $normalized = self::normalizeRecord($record['report']);
            if ($normalized === $record['report']) { return $line; }
            $record['report'] = $normalized;
        } else {
            $record['client_evidence_status'] = 'unavailable';
            $record['report'] = array('decoded' => false, 'json_error' => 'client record unavailable');
        }
        return ABJ404_Solution_Utf8SafeRecord::encode($record,
            'sanitized historical client receipt', JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<array-key, mixed> $record
     * @return array<array-key, mixed>
     */
    private static function withoutCredentials(array $record, int $depth = 0): array {
        if ($depth >= 12) { return array('status' => 'truncated'); }
        $safe = array();
        $privateFields = '/^(?:' . RequestCredentialRedactor::SENSITIVE_FIELD_NAMES
            . '|.*(?:cookie|token|nonce|password|secret)|authorization|raw_?sql|sql|failure_frame|frame)$/i';
        foreach ($record as $key => $value) {
            // A name the filter cannot judge (false) is dropped, like a private one.
            if (preg_match($privateFields, (string)$key) !== 0) { continue; }
            if (strtolower((string)$key) === 'headers' && !is_array($value)) {
                $safe[$key] = array();
                $safe['headersStatus'] = 'omitted_invalid_shape';
                continue;
            }
            if (is_array($value)) {
                $value = self::withoutCredentials($value, $depth + 1);
                if (strtolower((string)$key) === 'headers') {
                    $value = array_intersect_key($value, array_fill_keys(self::RESPONSE_HEADERS, true));
                }
            }
            $safe[$key] = $value;
        }
        return $safe;
    }

    /**
     * Retain text only for the existing non-JSON parsererror feature (report521).
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function redactReportBodyExcerpt(array $record): array {
        if (!isset($record['bodyExcerpt'])) {
            return $record;
        }
        $excerpt = $record['bodyExcerpt'];
        unset($record['bodyExcerpt']);
        if (!is_array($excerpt) || !is_string($excerpt['head'] ?? null)
                || !is_string($excerpt['tail'] ?? null)) {
            $record['bodyExcerptStatus'] = 'omitted_invalid_shape';
            return $record;
        }
        $shape = is_array($record['bodyShape'] ?? null) ? $record['bodyShape'] : array();
        if ((($record['jq'] ?? '') !== 'parsererror' && ($record['outcome'] ?? '') !== 'parsererror')
                || ($shape['classification'] ?? '') !== 'invalid-json') {
            $record['bodyExcerptStatus'] = 'omitted_not_parser_failure';
            return $record;
        }
        try {
            $record['bodyExcerpt'] = self::redactedExcerpt($excerpt);
        } catch (Throwable $cause) {
            // The status travels with the record, so the reason reaches the journal and support.
            $record['bodyExcerptStatus'] = 'omitted_redaction_failed:'
                . ($cause instanceof PackageError ? $cause->getCode() : get_class($cause));
        }
        return $record;
    }

    /**
     * Both ends of the excerpt, masked and then clipped. All or nothing: a redaction that cannot finish throws.
     *
     * @param array{head: string, tail: string, truncated?: mixed} $excerpt
     * @return array<string, bool|string>
     */
    private static function redactedExcerpt(array $excerpt): array {
        $bounded = array('truncated' => ($excerpt['truncated'] ?? false) === true);
        foreach (array('head' => 200, 'tail' => 80) as $side => $limit) {
            $redacted = (new Redactor())->redact(
                HostPathRedactor::redact($excerpt[$side]) ?? '[Path redaction failed]');
            $bounded[$side] = ABJ404_Solution_Utf8SafeRecord::clip($redacted, $limit);
            $bounded['truncated'] = $bounded['truncated'] || $bounded[$side] !== $redacted;
        }
        return $bounded;
    }


    /**
     * A client-sent count that is allowed to be -1 ("this browser could not
     * observe it"), or null when the parameter was absent or not a count at
     * all. Kept separate from ctype_digit() because -1 is a real reading here
     * and silently discarding it would turn a declared blind spot into a
     * missing field.
     */
    private static function signedCountOrNull(string $raw): ?int {
        return preg_match('/^-?\d{1,9}$/', $raw) === 1 ? (int)$raw : null;
    }

    /**
     * The browser storage adapter's bounded health result. Rebuild the shape
     * field by field because this is untrusted request data; malformed input
     * remains a positive "unparseable" finding rather than blocking the table.
     *
     * @return array<string, mixed>
     */
    private static function parseStorageHealth(string $raw): array {
        if ($raw === '') {
            return array('status' => 'absent', 'raw_length' => 0);
        }
        $decoded = json_decode(substr($raw, 0, 512), true);
        if (!is_array($decoded)) {
            return array('status' => 'unparseable', 'raw_length' => strlen($raw));
        }
        $status = isset($decoded['status']) && is_scalar($decoded['status'])
            ? (string)$decoded['status'] : 'unknown';
        $quota = isset($decoded['quota']) && is_scalar($decoded['quota'])
            ? (string)$decoded['quota'] : 'unknown';
        $fallback = isset($decoded['fallback']) && is_scalar($decoded['fallback'])
            ? (string)$decoded['fallback'] : 'memory';
        return array(
            'status' => in_array($status, array('available', 'unavailable'), true) ? $status : 'unknown',
            'accessible' => is_bool($decoded['accessible'] ?? null) ? $decoded['accessible'] : null,
            'writable' => is_bool($decoded['writable'] ?? null) ? $decoded['writable'] : null,
            'quota' => in_array($quota, array('ok', 'exceeded', 'unknown'), true) ? $quota : 'unknown',
            'last_write_ok' => is_bool($decoded['last_write_ok'] ?? null)
                ? $decoded['last_write_ok'] : null,
            'fallback' => in_array($fallback, array('none', 'memory'), true) ? $fallback : 'memory',
        );
    }

    /**
     * One client-report field of the request: the query string first, then the same field of a form post, as one
     * unslashed, sanitized single-line string; '' when the request has none.
     *
     * @param string $name The request parameter name.
     * @return string
     */
    private static function field(string $name): string {
        return RequestInput::query()->line($name) ?? RequestInput::observe($name) ?? '';
    }

    /**
     * The decoded client report, or null when none was sent. Returns a
     * diagnostic stand-in (never null) when a report was sent but could not be
     * decoded: "the client sent something unparseable" is itself a finding
     * about the transport and must not be silently dropped.
     *
     * @return array<string, mixed>|null
     */
    private static function readReport(): ?array {
        $raw = self::field('clientReport');
        if ($raw === '') {
            return null;
        }
        $truncated = strlen($raw) > self::MAX_REPORT_BYTES;
        $decoded = json_decode(substr($raw, 0, self::MAX_REPORT_BYTES), true);
        if (!is_array($decoded)) {
            return array(
                'decoded' => false,
                'json_error' => json_last_error_msg(),
                'raw_length' => strlen($raw),
                'raw_head_status' => 'omitted_unparseable',
            );
        }
        // Rebuilt key by key rather than passed through: the decoded value is
        // whatever the browser sent, so its keys are only assumed to be
        // strings until they are made so here.
        $report = array();
        foreach ($decoded as $key => $value) {
            $report[(string)$key] = $value;
        }
        $report['decoded'] = true;
        $report['truncated_on_arrival'] = $truncated;
        return self::normalizeRecord($report);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ClientTransportReport::class);
}
