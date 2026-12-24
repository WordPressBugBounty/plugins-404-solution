<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Decides which request timelines are worth keeping and promotes them into
 * the durable ledger (ABJ404_Solution_StrandedRequestLedger).
 *
 * A healthy request leaves nothing behind, so promotion is the whole reason a
 * later report can show what an ordinary-looking request did: a finished
 * request is promoted when it was slow, started late against its client's send
 * time, was a retry, or observed a server/storage failure. A request named by
 * a retry or a client beacon is promoted with the reason it was named.
 *
 * Callers own the authorization question. Every field a timeline is keyed on
 * (request id, retry count, client send time) is request-supplied, so this
 * class must only ever be handed a request that already proved nonce and admin
 * access; the census enforces that before it calls in
 * (ABJ404_Solution_SameSiteRequestCensus::markAuthorized()).
 *
 * Never throws: promotion is evidence gathering and must not affect a request.
 */
final class ABJ404_Solution_RequestTimelinePromoter {

    /**
     * Request start to shutdown at or past this, and the finished request's
     * timeline is promoted into the durable ledger: slowness is the finding,
     * even when the request completed.
     */
    const SLOW_REQUEST_MS = 5000;

    /**
     * Request start minus client send time at or past this, and the timeline
     * is promoted: the gap is queueing or delivery before PHP, not work PHP
     * did.
     */
    const LATE_START_MS = 5000;

    /**
     * Promote one named request's timeline: a retry names its parent, a client
     * beacon names the attempt it reports on. The named row may be retired,
     * still in flight, or never seen; all three are recorded, because a
     * missing parent is itself a finding about where the attempt went.
     *
     * Keyed, not positional: both values are strings, and a swap would record
     * the reason as the request id.
     *
     * @param array{request_id: string, reason: string} $named `request_id` is the
     *   named request's ledger id; `reason` is one of the ledger's REASON_*
     *   constants.
     * @return void
     */
    public static function promoteNamed(array $named): void {
        try {
            $requestId = $named['request_id'];
            $reason = $named['reason'];
            if ($requestId === '' || $reason === '') {
                return;
            }
            $found = ABJ404_Solution_SameSiteRequestRegistry::findTimeline($requestId);
            $timeline = ABJ404_Solution_RequestPhaseTimeline::decode(
                ABJ404_Solution_SameSiteRequestRowCodec::timelineOfValue($found['value']));
            ABJ404_Solution_StrandedRequestLedger::recordTimeline(
                $timeline === null ? array('v' => 1, 'rid' => $requestId) : $timeline,
                array('reason' => $reason, 'state' => $found['state'])
            );
        } catch (Throwable $e) {
            self::reportFailure('request timeline promote named failed: ' . $e->getMessage());
        }
    }

    /**
     * Promote this request's own finished timeline when it is noteworthy: slow
     * start to shutdown, late start, retry, or an observed server/storage failure.
     *
     * @param int|null $elapsedMs request start to now, or null when the clock
     *   was unavailable (slowness cannot then be judged).
     * @return void
     */
    public static function promoteOwnIfNoteworthy(?int $elapsedMs): void {
        try {
            $timeline = ABJ404_Solution_RequestPhaseTimeline::toArray();
            $rid = isset($timeline['rid']) && is_string($timeline['rid']) ? $timeline['rid'] : '';
            if ($rid === '') {
                return;
            }
            if (self::hasRecordedFailure($timeline)) {
                // The reason wire value also works with a ledger loaded before this update.
                self::record($timeline, 'failure');
            }
            if ($elapsedMs !== null && $elapsedMs >= self::SLOW_REQUEST_MS) {
                self::record($timeline, ABJ404_Solution_StrandedRequestLedger::REASON_SLOW);
            }
            $requestStart = $timeline['rt'] ?? null;
            $clientSent = $timeline['cs'] ?? null;
            if (is_int($requestStart) && is_int($clientSent)
                    && ($requestStart - $clientSent) >= self::LATE_START_MS) {
                self::record($timeline, ABJ404_Solution_StrandedRequestLedger::REASON_LATE_START);
            }
            if (($timeline['rc'] ?? 0) > 0) {
                self::record($timeline, ABJ404_Solution_StrandedRequestLedger::REASON_RETRY);
            }
        } catch (Throwable $e) {
            self::reportFailure('request timeline promote own failed: ' . $e->getMessage());
        }
    }

    /**
     * Keep an authorized table request that shutdown reached before a response.
     * LSAPI aborts can run PHP cleanup; retirement must not erase their account.
     *
     * @param array{started_at_ms: int, channel: string, action: string, pid: int|null} $identity
     * @param array<string, mixed> $timeline
     * @param callable(): (int|null) $clock Census wall clock, read only when saving an interrupted request.
     */
    public static function preserveInterruptedAccount(array $identity, string $phase, array $timeline, callable $clock): void {
        $stamps = isset($timeline['t']) && is_array($timeline['t']) ? $timeline['t'] : array();
        if (!isset($stamps['shutdown']) || isset($stamps['echoed'])) {
            return;
        }
        $now = $clock();
        ABJ404_Solution_StrandedRequestLedger::record(array(array(
            'started_at_ms' => $identity['started_at_ms'],
            'channel' => $identity['channel'], 'action' => $identity['action'],
            'pid' => $identity['pid'], 'phase' => $phase,
            'age_ms' => $now === null ? 0 : max(0, $now - $identity['started_at_ms']),
            'timeline' => ABJ404_Solution_RequestPhaseTimeline::encode(),
        )));
    }

    /**
     * A successful HTTP response can still carry a failed query or diagnostic write.
     *
     * @param array<string, mixed> $timeline
     */
    private static function hasRecordedFailure(array $timeline): bool {
        $frame = is_array($timeline['failure_frame'] ?? null) ? $timeline['failure_frame'] : array();
        $query = is_array($frame['query'] ?? null) ? $frame['query'] : array();
        return ($frame['storage_status'] ?? '') === 'write_failed'
            || in_array($frame['terminal_state'] ?? '', array('error', 'sql_failure', 'sql_timeout'), true)
            || in_array($query['state'] ?? '', array('sql_failure', 'sql_timeout'), true);
    }

    /**
     * @param array<string, mixed> $timeline
     * @param string $reason one of the ledger's REASON_* constants.
     * @return void
     */
    private static function record(array $timeline, string $reason): void {
        ABJ404_Solution_StrandedRequestLedger::recordTimeline($timeline, array('reason' => $reason));
    }

    /**
     * @param string $message
     * @return void
     */
    private static function reportFailure(string $message): void {
        if (function_exists('abj404_logPhpFallback')) {
            abj404_logPhpFallback('request-timeline-promoter', $message);
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RequestTimelinePromoter::class);
}
