<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../core/RequestKind.php';

/**
 * Immutable record of a fatal-error "crash beacon".
 *
 * When a request fatals or runs out of memory, the HTTP telemetry path never
 * runs, so the worst incidents are invisible to the feedback server by
 * construction (see the 4.3.0 OOM, docs/crash-beacon-design.md). This value
 * object captures the minimum PII-safe facts about a fatal so that a LATER
 * healthy request (possibly after a plugin update, since the on-disk file lives
 * in the uploads dir and survives the plugin-directory replacement) can phone
 * home a post-mortem `error` report.
 *
 * The shared runtime writes the versioned record, and the recovered plugin
 * reads it tolerantly. CrashBeaconStore leaves newer formats untouched.
 *
 * PII: the persisted message is redacted AT REST (absolute paths replaced by
 * "[path]", non-printable bytes dropped, long digit runs folded) because the
 * uploads dir can be web-accessible or backed up. The stored "file" is always
 * plugin-relative or a bare basename, never an absolute server path.
 */
final class ABJ404_Solution_CrashBeacon {

    /**
     * On-disk format version. Bump ONLY on a breaking shape change. Readers
     * discard older shapes and leave newer shapes untouched (see CrashBeaconStore).
     */
    const SCHEMA_VERSION = 1;

    /** @var string */
    private $pluginVersion;
    /** @var int PHP error-level constant (E_ERROR, E_PARSE, ...). */
    private $errorType;
    /** @var string plugin-relative path, or a bare basename for foreign-scope files. */
    private $relativeFile;
    /** @var int */
    private $line;
    /** @var string redacted, truncated, ASCII-only. */
    private $message;
    /** @var int epoch seconds. */
    private $capturedAt;
    /** @var array<string, mixed>|null Original request primitives captured before fatal handling. */
    private $failureFrame;
    /** @var array<string, mixed>|null Class-link evidence (opcache guard, stamp, limits, file identities) captured at fatal time. */
    private $linkEvidence;
    /** @var string|null Stable request kind captured before fatal handling. */
    private $requestKind;
    /** @var string|null Sanitized admin-ajax action, when applicable. */
    private $requestAction;

    /**
     * @param string $pluginVersion
     * @param int    $errorType
     * @param string $relativeFile
     * @param int    $line
     * @param string $message
     * @param int    $capturedAt
     */
    public function __construct(string $pluginVersion, int $errorType, string $relativeFile, int $line, string $message, int $capturedAt) {
        $this->pluginVersion = $pluginVersion;
        $this->errorType = $errorType;
        $this->relativeFile = $relativeFile;
        $this->line = $line;
        $this->message = $message;
        $this->capturedAt = $capturedAt;
        $this->failureFrame = null;
        $this->linkEvidence = null;
        $this->requestKind = null;
        $this->requestAction = null;
    }

    /**
     * @return array<string,mixed> serializable form (the on-disk contract).
     */
    public function toArray(): array {
        $record = array(
            'beacon_schema_version' => self::SCHEMA_VERSION,
            'plugin_version' => $this->pluginVersion,
            'error_type' => $this->errorType,
            'file' => $this->relativeFile,
            'line' => $this->line,
            'message' => $this->message,
            'captured_at' => $this->capturedAt,
        );
        // The shared capture job carries one plugin-supplied "failure_frame" object; the
        // link evidence rides inside it beside the request frame's own allowlisted keys.
        $frame = ($this->failureFrame() ?? array())
            + ($this->linkEvidence !== null ? array('link_evidence' => $this->linkEvidence) : array());
        if ($frame !== array()) { $record['failure_frame'] = $frame; }
        if ($this->requestKind !== null) { $record['request_kind'] = $this->requestKind; }
        if ($this->requestAction !== null) { $record['request_action'] = $this->requestAction; }
        return $record;
    }

    /**
     * Tolerant reverse of toArray(). Returns null when $data is not an array or
     * its beacon_schema_version is not the version this code understands. The
     * caller (CrashBeaconStore) distinguishes "older/corrupt" (discardable) from
     * "newer" (leave untouched) by inspecting the raw version itself, so this
     * method only needs to accept the exact known version. Missing scalar fields
     * default rather than fail.
     *
     * @param mixed $data
     * @return self|null
     */
    public static function fromArray($data): ?self {
        if (!is_array($data)) {
            return null;
        }
        $ver = isset($data['beacon_schema_version']) && is_scalar($data['beacon_schema_version'])
            ? (int)$data['beacon_schema_version'] : 0;
        if ($ver !== self::SCHEMA_VERSION) {
            return null;
        }
        $defaults = array(
            'plugin_version' => '',
            'error_type' => 0,
            'file' => '',
            'line' => 0,
            'message' => '',
            'captured_at' => 0,
        );
        $values = array_filter(array_intersect_key($data, $defaults), 'is_scalar') + $defaults;
        $beacon = new self(
            (string)$values['plugin_version'],
            (int)$values['error_type'],
            (string)$values['file'],
            (int)$values['line'],
            (string)$values['message'],
            (int)$values['captured_at']
        );
        $rawFrame = $data['failure_frame'] ?? null;
        if (is_array($rawFrame) && class_exists('ABJ404_Solution_RequestFailureFrame')) {
            $beacon->failureFrame = ABJ404_Solution_RequestFailureFrame::normalize($rawFrame);
        }
        if (is_array($rawFrame) && class_exists('ABJ404_Solution_LinkFailureEvidence')) {
            $beacon->linkEvidence = ABJ404_Solution_LinkFailureEvidence::normalize($rawFrame['link_evidence'] ?? null);
        }
        $beacon->requestKind = self::normalizeRequestKind($data['request_kind'] ?? null);
        $beacon->requestAction = $beacon->requestKind === ABJ404_Solution_RequestKind::KIND_ADMIN_AJAX
            ? ABJ404_Solution_RequestKind::sanitizeAjaxAction($data['request_action'] ?? null) : null;
        return $beacon;
    }

    /** @return array<string, mixed>|null */
    public function failureFrame(): ?array {
        return $this->failureFrame;
    }

    /**
     * What the crashing request knew about the class link that failed.
     *
     * @return array<string, mixed>|null
     */
    public function linkEvidence(): ?array {
        return $this->linkEvidence;
    }

    /** @return string */
    public function pluginVersion(): string {
        return $this->pluginVersion;
    }

    /** @return int */
    public function errorType(): int {
        return $this->errorType;
    }

    /** @return string plugin-relative path or bare basename. */
    public function relativeFile(): string {
        return $this->relativeFile;
    }

    /** @return int */
    public function line(): int {
        return $this->line;
    }

    /** @return string */
    public function message(): string {
        return $this->message;
    }

    /** @return int */
    public function capturedAt(): int {
        return $this->capturedAt;
    }

    /** @return string|null */
    public function requestKind(): ?string {
        return $this->requestKind;
    }

    /** @return string|null */
    public function requestAction(): ?string {
        return $this->requestAction;
    }

    /** @param mixed $kind @return string|null */
    private static function normalizeRequestKind($kind): ?string {
        if (!is_string($kind)) { return null; }
        $allowed = array(
            ABJ404_Solution_RequestKind::KIND_ADMIN_AJAX,
            ABJ404_Solution_RequestKind::KIND_REST,
            ABJ404_Solution_RequestKind::KIND_CRON,
            ABJ404_Solution_RequestKind::KIND_ADMIN_PAGE,
            ABJ404_Solution_RequestKind::KIND_FRONT_END,
        );
        return in_array($kind, $allowed, true) ? $kind : null;
    }

    /**
     * Stable grouping key for cooldown and "first crash wins": version + error
     * location, NOT the timestamp or message detail. Matches how the feedback
     * server groups error signatures.
     *
     * @return string
     */
    public function signatureKey(): string {
        return $this->pluginVersion . '|' . $this->errorType . '|' . $this->relativeFile . '|' . $this->line;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_CrashBeacon::class);
}
