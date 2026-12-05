<?php
/** JSON lines and legacy physical-line values for the local log. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;

/** One stored line, with its original bytes and parsed fields. */
final class LogEntry
{
    /** The union of the levels already used by the plugins. */
    public const LEVELS = ['debug', 'info', 'notice', 'warn', 'warning', 'error', 'fatal', 'trace'];

    /** Native JSON handling for the version-1 log line. */
    public const JSON_FLAGS = JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** UTC timestamp as stored, if present. */
    public ?string $ts;

    /** Lowercase level, if the line has a recognized tag. */
    public ?string $level;

    /** Structured message, or the original text of a legacy line. */
    public string $event;

    /** Request identifier, if present. */
    public ?string $requestId;

    /** @var array Structured context as stored. */
    public array $context;

    /** Whether this was a physical line outside the JSON format. */
    public bool $legacy;

    /** Original record bytes excluding the line terminator. */
    public string $raw;

    private function __construct()
    {
    }

    /** Decode one JSON log entry or preserve a legacy line verbatim. */
    public static function fromLine(string $line): self
    {
        $entry = new self();
        $entry->raw = $line;
        $fields = json_decode($line, true);
        if (is_array($fields) && is_string($fields['event'] ?? null)) {
            $entry->ts = is_string($fields['ts'] ?? null) ? $fields['ts'] : null;
            $entry->level = is_string($fields['level'] ?? null) ? self::level($fields['level']) : null;
            $entry->event = $fields['event'];
            $entry->requestId = is_string($fields['request_id'] ?? null) ? $fields['request_id'] : null;
            $entry->context = is_array($fields['context'] ?? null) ? $fields['context'] : [];
            $entry->legacy = false;
            return $entry;
        }

        $levels = implode('|', self::LEVELS);
        $tagged = preg_match('/\((' . $levels . ')\)[ \t]*:/i', $line, $tag);
        $entry->ts = null;
        $entry->level = $tagged === 1 ? strtolower($tag[1]) : null;
        $entry->event = $line;
        $entry->requestId = null;
        $entry->context = [];
        $entry->legacy = true;
        return $entry;
    }

    /** @internal Encode a single redacted record, retaining a marker if JSON refuses its data. */
    public static function encode(array $fields): string
    {
        $fields['context'] = (object) $fields['context'];
        $json = json_encode($fields, self::JSON_FLAGS);
        if ($json !== false) {
            return $json;
        }

        $fields['event'] = 'log.encode_failed';
        $fields['context'] = (object) ['json_error' => json_last_error()];
        return json_encode($fields, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
    }

    private static function level(string $level): ?string
    {
        $normalized = strtolower($level);
        return in_array($normalized, self::LEVELS, true) ? $normalized : null;
    }
}
