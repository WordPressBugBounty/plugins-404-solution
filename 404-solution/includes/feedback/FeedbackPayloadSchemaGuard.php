<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\HostPathRedactor;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\Redactor;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/PayloadSchema.php';
require_once __DIR__ . '/ReportPayloadJsonSchemaValidator.php';
require_once __DIR__ . '/FeedbackTransportLog.php';
require_once __DIR__ . '/FeedbackReportError.php';
require_once dirname(__DIR__) . '/core/FileSystemService.php';
require_once dirname(__DIR__) . '/core/HostFilesystemCall.php';

/**
 * Schema gate for feedback report payloads. Owns every check that gives
 * the delivery layer confidence the payload will not be rejected at the
 * developer endpoint, plus the PII redaction sweep that runs immediately
 * before any network/email send.
 *
 *   normalize()           - coerce schema-edge values (empty contact_email -> null)
 *   validate()            - shared report.schema.json check (logs on failure)
 *   assert()              - throws when buildPayload() output would 400 the server
 *   redact()              - run PII redaction over string payload values
 *   logContractWarnings() - log per-type contract warnings from the local schema
 */
class ABJ404_Solution_FeedbackPayloadSchemaGuard {

    /**
     * Coerce edge cases that the report schema rejects but callers commonly
     * supply (e.g. empty-string contact_email vs null).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function normalize(array $payload): array {
        if (array_key_exists('contact_email', $payload) && is_string($payload['contact_email']) &&
            trim($payload['contact_email']) === '') {
            $payload['contact_email'] = null;
        }
        return $payload;
    }

    /**
     * Validate a payload against the shared report.schema.json. Logs a warn
     * on failure with the detail string so admins can correlate logs.
     *
     * @param array<string, mixed> $payload
     * @param string $type One of: error, heartbeat, uninstall, support_request
     * @return array{valid: bool, reason: string, detail: string}
     */
    public static function validate(array $payload, string $type): array {
        $validation = ABJ404_Solution_ReportPayloadJsonSchemaValidator::validate($payload);
        if (!empty($validation['valid'])) {
            return $validation;
        }

        $detail = isset($validation['detail']) && is_scalar($validation['detail'])
            ? (string)$validation['detail']
            : '';
        ABJ404_Solution_FeedbackTransportLog::log('warn', sprintf(
            'abj404_transport: type=%s contract_validation_failed detail=%s',
            $type,
            $detail
        ));
        return $validation;
    }

    /**
     * Throw if the payload violates the shared schema. Used by the builder
     * to fail-fast on producer drift before a malformed payload reaches
     * the transport layer.
     *
     * @param array<string, mixed> $payload
     * @param string $type One of: error, heartbeat, uninstall, support_request
     * @param string $context Caller name (e.g. 'buildPayload') for the
     *                        exception message.
     * @return void
     */
    public static function assert(array $payload, string $type, string $context): void {
        $validation = self::validate($payload, $type);
        if (!empty($validation['valid'])) {
            return;
        }

        $detail = isset($validation['detail']) && is_scalar($validation['detail'])
            ? (string)$validation['detail']
            : 'unknown validation failure';
        $failure = new ABJ404_Solution_FeedbackReportError(
            ABJ404_Solution_ReportPayloadJsonSchemaValidator::REASON_VALIDATION_FAILED,
            sprintf('%s produced payload that violates %s for type=%s: %s', $context,
                ABJ404_Solution_ReportPayloadJsonSchemaValidator::SCHEMA_RELATIVE_PATH, $type, $detail),
            'Check the report producer against the report schema.'
        );
        throw $failure;
    }

    /**
     * Redact diagnostic text before freezing the payload for HTTP or email.
     * Local logs keep root-relative request routes for 404 diagnosis.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function redact(array $payload): array {
        $failures = array();
        foreach ($payload as $key => $value) {
            // Support excerpt producers redact free text before assembling JSON evidence.
            if (!is_string($value)
                    || in_array($key, array('user_message', 'reply_email', 'contact_email', 'debug_log_excerpt'), true)) {
                continue;
            }
            $text = $key === 'error_signature'
                ? ABJ404_Solution_SignaturePathRedaction::redact($value)
                : (HostPathRedactor::redact($value) ?? '[Path redaction failed]');
            try {
                $payload[$key] = (new Redactor())->redact($text);
            } catch (Throwable $cause) {
                $payload[$key] = '[Redaction failed]';
                $failures[] = $key . '=' . ($cause instanceof PackageError ? $cause->getCode() : get_class($cause));
            }
        }
        if ($failures !== array()) {
            ABJ404_Solution_FeedbackTransportLog::log('warn',
                'abj404_transport: payload fields withheld, redaction failed (' . implode(', ', $failures) . ')');
        }
        $evidence = $payload['debug_log_evidence'] ?? null;
        if ($evidence instanceof stdClass) {
            $evidence = get_object_vars($evidence);
        }
        if (is_array($evidence) && is_string($evidence['error_excerpt'] ?? null)) {
            $evidence['error_excerpt'] = HostPathRedactor::redact($evidence['error_excerpt']) ?? '[Path redaction failed]';
            $payload['debug_log_evidence'] = $evidence;
            $payload = ABJ404_Solution_DebugLogEvidenceBudget::normalizePayload($payload);
        }
        return $payload;
    }

    /**
     * Log warn-level contract warnings for any per-type local schema
     * violations. The local schema is a tighter subset of the shared
     * report schema that catches producer drift the shared schema would
     * accept but the server treats as malformed.
     *
     * @param array<string, mixed> $payload
     * @param string $type One of: error, heartbeat, uninstall, support_request
     * @return void
     */
    public static function logContractWarnings(array $payload, string $type): void {
        static $schemas = null;
        if ($schemas === null) {
            if (ABJ404_Solution_ReleaseBoundary::replaced()) {
                return;
            }
            $schemaFile = __DIR__ . '/../schema/feedback_payload_schema.php';
            $presence = ABJ404_Solution_HostFilesystemCall::fileExists($schemaFile);
            if ($presence['warning'] !== null) {
                ABJ404_Solution_FeedbackTransportLog::log('warn', 'Feedback payload schema presence probe failed: ' . $presence['warning']);
                return;
            }
            if (!$presence['result']) {
                return;
            }
            $load = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(static function() use ($schemaFile) {
                return require $schemaFile;
            });
            if ($load['warning'] !== null) {
                ABJ404_Solution_FeedbackTransportLog::log('warn', 'Feedback payload schema load failed: ' . $load['warning']);
                return;
            }
            $schemas = $load['result'];
        }
        if (!isset($schemas[$type])) {
            return;
        }
        $violations = ABJ404_Solution_PayloadSchema::validate($schemas[$type], $payload);
        if (empty($violations)) {
            return;
        }
        ABJ404_Solution_FeedbackTransportLog::log('warn', sprintf(
            'abj404_transport: internal payload contract warning for type=%s: %s',
            $type,
            implode('; ', $violations)
        ));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FeedbackPayloadSchemaGuard::class);
}
