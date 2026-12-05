<?php
/** Shared report data passed from collection to storage and delivery. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

/** Fully initialized by create(). Treat all fields as read-only after construction. */
final class Report
{
    /** Error and fatal reports. */
    public const KIND_ERROR = 'error';
    /** Usage aggregates. */
    public const KIND_USAGE = 'usage';
    /** Deactivation feedback. */
    public const KIND_SURVEY = 'survey';
    /** User-initiated support requests. */
    public const KIND_SUPPORT = 'support';

    private const KINDS = [self::KIND_ERROR, self::KIND_USAGE, self::KIND_SURVEY, self::KIND_SUPPORT];
    private const FIELD_TYPES = [
        'kind' => 'string',
        'id' => 'string',
        'fingerprint' => 'string',
        'occurredAt' => 'integer',
        'count' => 'integer',
        'code' => 'string',
        'message' => 'string',
        'file' => '?string',
        'line' => '?integer',
        'frames' => 'array',
        'level' => 'string',
        'context' => 'array',
        'logExcerpt' => 'array',
    ];

    /** One of the KIND constants. */
    public string $kind;
    /** The report UUID, used as a replay key. */
    public string $id;
    /** Stable grouping key. */
    public string $fingerprint;
    /** Epoch seconds in UTC. */
    public int $occurredAt;
    /** Number of occurrences represented. */
    public int $count;
    /** Machine-readable event code. */
    public string $code;
    /** Report message. */
    public string $message;
    /** Source location, if available. */
    public ?string $file;
    /** Source line, if available. */
    public ?int $line;
    /** Stack frames. */
    public array $frames;
    /** Event severity. */
    public string $level;
    /** Redacted event-specific context. */
    public array $context;
    /** Redacted log entries. */
    public array $logExcerpt;

    private function __construct(array $fields)
    {
        foreach (self::FIELD_TYPES as $field => $type) {
            $this->{$field} = $fields[$field];
        }
    }

    /**
     * Validate and freeze the initial report fields, generating an id if omitted.
     *
     * @throws InvalidReport If a field is absent, unknown or invalid.
     */
    public static function create(array $fields): self
    {
        self::validateFields($fields);
        if (!in_array($fields['kind'], self::KINDS, true)) {
            throw new InvalidReport('REPORT_INVALID_FIELD', 'kind', 'Report kind is unrecognized.', 'Use a recognized report kind.');
        }
        if (array_key_exists('id', $fields)) {
            if (preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $fields['id']) !== 1) {
                throw new InvalidReport('REPORT_INVALID_FIELD', 'id', 'Report id is not a UUID.', 'Supply a UUID or omit id.');
            }
        } else {
            $fields['id'] = RandomUuid::generate();
        }
        return new self($fields);
    }

    /** Return the storage fields in declaration order. */
    public function toArray(): array
    {
        return array_intersect_key(get_object_vars($this), self::FIELD_TYPES);
    }

    private static function validateFields(array $fields): void
    {
        foreach (array_keys(array_diff_key($fields, self::FIELD_TYPES)) as $field) {
            throw new InvalidReport('REPORT_UNKNOWN_FIELD', \esc_html((string) $field), 'Report field is unrecognized.', 'Remove this field.');
        }
        foreach (self::FIELD_TYPES as $field => $type) {
            if (!array_key_exists($field, $fields)) {
                if ($field === 'id') {
                    continue;
                }
                throw new InvalidReport('REPORT_MISSING_FIELD', \esc_html($field), 'Report field is missing.', \esc_html('Supply a value of type ' . $type . '.'));
            }
            $value = $fields[$field];
            $nullable = $type[0] === '?';
            if (gettype($value) !== ltrim($type, '?') && !($nullable && $value === null)) {
                throw new InvalidReport('REPORT_INVALID_FIELD', \esc_html($field), 'Report field has the wrong type.', \esc_html('Supply a value of type ' . $type . '.'));
            }
        }
    }
}
