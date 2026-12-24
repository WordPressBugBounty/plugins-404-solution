<?php
/** Replay the WordPress-encoded wire payload from a stored report. */

declare(strict_types=1);

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending\JsonBodyProjectorInterface;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

final class ABJ404_Solution_FeedbackPayloadProjector implements JsonBodyProjectorInterface {

    /** Map outbox kinds to the existing wire types. */
    public const WIRE_TYPES = [
        Report::KIND_ERROR => 'error',
        Report::KIND_USAGE => 'heartbeat',
        Report::KIND_SURVEY => 'uninstall',
        Report::KIND_SUPPORT => 'support_request',
    ];

    /** Return the same pre-gzip bytes for every admitted attempt. */
    public function projectJson(Report $report): string {
        $json = $report->context['payload_json'] ?? null;
        if (!is_string($json) || $json === '') {
            throw new PackageError(
                'report_payload_missing', 'sending.payload_json',
                'The stored report has no frozen payload.', 'Check the outbox record and its producer.'
            );
        }
        if (strpos($json, 'GSC API ') !== false && self::containsHistoricalGscWarning($json)) {
            throw new PackageError(
                'report_payload_gsc_warning', 'sending.payload_json',
                'The stored report contains an old Search Console warning with private details.',
                'Generate a fresh report with the current plugin.'
            );
        }
        return $json;
    }

    /** Inspect diagnostics only. A replay cannot rewrite its signed, idempotent body. */
    private static function containsHistoricalGscWarning(string $json): bool {
        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return false;
        }
        $evidence = $payload['debug_log_evidence'] ?? null;
        $extras = $payload['environment_extras'] ?? null;
        $texts = [
            $payload['debug_log'] ?? null,
            is_array($evidence) ? ($evidence['error_excerpt'] ?? null) : null,
            $payload['debug_log_excerpt'] ?? null,
            $payload['error_signature'] ?? null,
        ];
        $signatures = is_array($extras) ? ($extras['recent_error_signatures'] ?? null) : null;
        if (is_array($signatures)) {
            foreach ($signatures as $row) {
                $signature = is_array($row) ? ($row['signature'] ?? null) : null;
                if (is_string($signature) && strpos($signature, 'WARN:') === 0) {
                    $texts[] = substr($signature, strlen('WARN:'));
                }
            }
        }
        foreach (array_filter($texts, 'is_string') as $text) {
            foreach (explode("\n", $text) as $line) {
                if (ABJ404_Solution_LegacyLogProjection::boundedGscWarning($line) !== null) {
                    return true;
                }
            }
        }
        return false;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FeedbackPayloadProjector::class);
}
