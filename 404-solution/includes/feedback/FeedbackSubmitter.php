<?php
/** Prepare 404 report intake and hand it to the shared outbox. */

declare(strict_types=1);

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Outbox;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

final class ABJ404_Solution_FeedbackSubmitter {

    /**
     * Build and enqueue the new error from the debug-log cursor.
     * @param array<string, mixed> $extra
     */
    public static function reportError(array $extra): bool {
        return self::enqueueError(ABJ404_Solution_FeedbackPayloadBuilder::build('error', $extra));
    }

    /**
     * Enqueue an already-built error, including a crash beacon report.
     * @param array<string, mixed> $payload
     */
    public static function enqueueError(array $payload): bool {
        $outbox = self::outbox();
        $outbox->enqueue(self::prepare('error', $payload));
        return true;
    }

    /**
     * Prepare the exact support report before the handler begins dispatch.
     * @param array<string, mixed> $extra
     */
    public static function submitSupport(array $extra): Report {
        return self::prepare('support_request', ABJ404_Solution_FeedbackPayloadBuilder::build('support_request', $extra));
    }

    /**
     * Freeze the validated, redacted WordPress JSON for the outbox and mail.
     *
     * @param array<string, mixed> $payload The wire-type-specific payload.
     * @param array{legacy_import?: bool, heartbeat_token?: int} $context Local delivery metadata.
     * @throws ABJ404_Solution_FeedbackReportError If preparation fails.
     */
    public static function prepare(string $type, array $payload, ?string $id = null, array $context = []): Report {
        // Support can prepare before dispatch, including during a mixed-generation request.
        self::outbox();
        $kind = array_search($type, ABJ404_Solution_FeedbackPayloadProjector::WIRE_TYPES, true);
        if (!is_string($kind) || ($payload['report_type'] ?? null) !== $type) {
            throw new ABJ404_Solution_FeedbackReportError(
                'report_type_mismatch', 'The payload report_type does not match its delivery kind.',
                'Check the report producer and stored envelope type.'
            );
        }
        $guard = ABJ404_Solution_FeedbackPayloadSchemaGuard::class;
        $payload = $guard::normalize($payload);
        $guard::assert($payload, $type, 'prepare');
        $guard::logContractWarnings($payload, $type);
        $payload = $guard::redact($payload);

        $json = wp_json_encode(ABJ404_Solution_ReportPayloadJsonSchemaValidator::toWirePayload($payload));
        if (!is_string($json) || $json === '') {
            throw new ABJ404_Solution_FeedbackReportError(
                'json_encode_failed', 'WordPress could not encode the report payload.',
                'Check the report producer and payload schema.'
            );
        }
        $context['payload_json'] = $json;
        $fields = [
            'kind' => $kind, 'fingerprint' => self::fingerprint($kind, $payload, $context),
            'occurredAt' => ABJ404_Solution_ServiceLocator::clock()->now(), 'count' => 1, 'code' => 'abj404_' . $type, 'message' => $type,
            'file' => null, 'line' => null, 'frames' => [], 'level' => $kind === Report::KIND_ERROR ? 'error' : 'info',
            'context' => $context, 'logExcerpt' => [],
        ];
        if ($id !== null) {
            $fields['id'] = $id;
        }
        return Report::create($fields);
    }

    /** Expose the package boundary and report a missing bundle with a stable code. */
    public static function outbox(): Outbox {
        $runtime = ABJ404_Solution_SharedRuntime::get();
        if ($runtime === null) {
            throw new ABJ404_Solution_FeedbackReportError(
                'sending_unavailable', 'The bundled report outbox is unavailable.',
                'Reinstall 404 Solution to restore the bundled runtime.'
            );
        }
        return $runtime->outbox();
    }

    /**
     * @param array<string, mixed> $payload
     * @param array{legacy_import?: bool, heartbeat_token?: int, payload_json: string} $context
     */
    private static function fingerprint(string $kind, array $payload, array $context): string {
        if ($kind === Report::KIND_ERROR) {
            $signature = $payload['error_signature'] ?? '';
            $signature = is_string($signature) ? $signature : '';
            $normalized = (new ABJ404_Solution_FeedbackEnvironmentExtras_DebugLogSignatures())->normalizeErrorSignature($signature);
            return hash('sha256', $normalized);
        }
        // Only error fingerprints repeat. A new heartbeat snapshot remains
        // admissible even after a permanent failure earlier on the same day.
        return $kind . ':' . (string)($context['heartbeat_token'] ?? 0);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FeedbackSubmitter::class);
}
