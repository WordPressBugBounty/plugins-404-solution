<?php
/** Replay the WordPress-encoded wire payload from a stored report. */

declare(strict_types=1);

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending\JsonBodyProjectorInterface;

if (!defined('ABSPATH')) {
    exit;
}

final class ABJ_404_Solution_FeedbackPayloadProjector implements JsonBodyProjectorInterface {

    /** Map outbox kinds to the existing wire types. */
    public const WIRE_TYPES = [
        Report::KIND_ERROR => 'error',
        Report::KIND_USAGE => 'heartbeat',
        Report::KIND_SURVEY => 'uninstall',
        Report::KIND_SUPPORT => 'support_request',
    ];

    /** Return the same pre-gzip bytes for every attempt. */
    public function projectJson(Report $report): string {
        $json = $report->context['payload_json'] ?? null;
        if (!is_string($json) || $json === '') {
            throw new PackageError(
                'report_payload_missing', 'sending.payload_json',
                'The stored report has no frozen payload.', 'Check the outbox record and its producer.'
            );
        }
        return $json;
    }
}
