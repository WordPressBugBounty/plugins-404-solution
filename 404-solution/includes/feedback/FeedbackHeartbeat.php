<?php
/** Keep the 404 weekly heartbeat associated with its exact outbox receipt. */

declare(strict_types=1);

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;

if (!defined('ABSPATH')) {
    exit;
}

final class ABJ_404_Solution_FeedbackHeartbeat {

    /**
     * Reconcile a delivery or admit one due snapshot. The expensive log read
     * runs only when a new snapshot needs to be built.
     *
     * @param (callable(): int)|null $errorCount Supply only when a new heartbeat is due.
     */
    public static function advance(ABJ_404_Solution_LoggingStateStore $state, ?callable $errorCount = null): bool {
        $aggregate = ABJ_404_Solution_HeartbeatWindowAggregate::class;
        $pending = $aggregate::pendingReport();
        if ($pending === null && $errorCount === null) {
            return false;
        }
        $outbox = ABJ_404_Solution_FeedbackSubmitter::outbox();
        $replaceToken = null;
        if ($pending !== null) {
            $report = Report::create($pending['report']);
            $status = $outbox->status(Report::KIND_USAGE, $report->id);
            if ($status !== null && $status->status === 'sent') {
                return self::complete($state, $pending['token']);
            }
            if ($errorCount === null || ($status !== null && $status->status === 'queued')) {
                return false;
            }
            if ($status === null) {
                $outbox->enqueue($report);
                if ($outbox->status(Report::KIND_USAGE, $report->id) !== null) {
                    return false;
                }
                // A removed row can still occupy its UTC-day admission slot.
            }
            $replaceToken = $pending['token'];
        }

        $report = $errorCount === null ? null : self::prepareSnapshot($errorCount, $replaceToken);
        if ($report !== null) {
            $outbox->enqueue($report);
        }
        return false;
    }

    /** Persist the weekly timestamp before clearing the matching snapshot. */
    private static function complete(ABJ_404_Solution_LoggingStateStore $state, int $token): bool {
        $sentAt = ABJ_404_Solution_ServiceLocator::clock()->now();
        $state->setLastHeartbeatSentAt($sentAt);
        if ($state->getLastHeartbeatSentAt() < $sentAt) {
            ABJ_404_Solution_FeedbackTransportLog::log('warn',
                'abj404_transport: heartbeat timestamp write was not confirmed (heartbeat_timestamp_unconfirmed)');
            return false;
        }
        ABJ_404_Solution_HeartbeatWindowAggregate::completeHeartbeat($token);
        return true;
    }

    /** @param callable(): int $errorCount */
    private static function prepareSnapshot(callable $errorCount, ?int $replaceToken): ?Report {
        $aggregate = ABJ_404_Solution_HeartbeatWindowAggregate::class;
        $window = $aggregate::beginHeartbeat($replaceToken);
        if ($window['token'] === 0) {
            return null;
        }
        $payload = ABJ_404_Solution_FeedbackPayloadBuilder::build('heartbeat', [
            'error_signature' => 'Heartbeat: no errors to report.',
            'previously_sent_line' => 0,
            'error_count_in_log' => $errorCount(),
            'ajax_failure_counts' => $window['payload']['ajax_failure_counts'],
        ]);
        $report = ABJ_404_Solution_FeedbackSubmitter::prepare(
            'heartbeat', $payload, null, ['heartbeat_token' => $window['token']]
        );
        $stored = $aggregate::rememberReport($window['token'], $report->toArray());
        return $stored === null ? null : Report::create($stored);
    }
}
