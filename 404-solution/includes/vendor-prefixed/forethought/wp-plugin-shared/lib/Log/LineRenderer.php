<?php
/** Human log rendering ported from Link Rot Repair's LogLineRenderer. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/**
 * Print site-local timestamps and readable context for a log viewer.
 *
 * Templates use {field} for a context value and [optional text {field}] for
 * a segment that needs every field present. Other events render as
 * event key=value with fields encoded as needed.
 */
final class LineRenderer
{
    /** Longest single field value shown; longer values end in "...". */
    private const FIELD_CLIP = 300;

    private const LEVEL_WIDTH = 5;

    private Clock $clock;

    /** @var array<string, string> Plugin-owned event templates. */
    private array $templates;

    /** @param array<string, string> $templates Optional translated templates by event name. */
    public function __construct(Clock $clock, array $templates = [])
    {
        $this->clock = $clock;
        $this->templates = $templates;
    }

    /** Render one log entry using the site's clock, or return legacy text verbatim. */
    public function render(LogEntry $entry): string
    {
        if ($entry->legacy) {
            return $entry->raw;
        }
        $level = $entry->level === null ? '?' : strtoupper($entry->level);
        $stamp = $this->stamp($entry->ts);
        return ($stamp === '' ? '' : $stamp . '  ')
            . str_pad($level, self::LEVEL_WIDTH) . '  '
            . $this->message($entry->event, $entry->context);
    }

    private function stamp(?string $ts): string
    {
        if ($ts === null || $ts === '') {
            return '';
        }
        $unix = strtotime($ts);
        if ($unix === false) {
            return self::clean($ts);
        }
        try {
            return $this->clock->format($unix, 'Y-m-d H:i:s P');
        } catch (Throwable $cause) {
            Diagnostic::write(new PackageError(
                'LOG_TIME_FORMAT_FAILED',
                'log.timezone',
                'The log timestamp could not be formatted in the site timezone.',
                'Check timezone_string and gmt_offset.',
                $cause
            ));
            return gmdate('Y-m-d H:i:s P', $unix);
        }
    }

    /** @param array<string, mixed> $context */
    private function message(string $event, array $context): string
    {
        $template = $this->templates[$event] ?? null;
        if ($template === null) {
            return $this->generic($event, $context);
        }
        $withOptional = preg_replace_callback('/\[([^\[\]]*)\]/', static function (array $match) use ($context): string {
            preg_match_all('/\{([a-z_]+)\}/', $match[1], $fields);
            foreach ($fields[1] as $field) {
                if (self::text($context[$field] ?? null) === '') {
                    return '';
                }
            }
            return $match[1];
        }, $template);
        $text = preg_replace_callback('/\{([a-z_]+)\}/', static function (array $match) use ($context): string {
            $value = self::text($context[$match[1]] ?? null);
            return $value === '' ? '?' : $value;
        }, is_string($withOptional) ? $withOptional : $template);
        return is_string($text) ? $text : $event;
    }

    /**
     * `event key=value ...` for an event with no template: every stored field
     * is kept, a value with spaces or quotes is written as a JSON string and a
     * list or map as its JSON.
     *
     * @param array<string, mixed> $context
     */
    private function generic(string $event, array $context): string
    {
        $parts = [self::clean($event)];
        foreach ($context as $key => $value) {
            $text = self::text($value);
            if (!is_array($value) && ($text === '' || preg_match('/^[A-Za-z0-9_.:\/@%+\-]+\z/', $text) !== 1)) {
                $quoted = json_encode($text, LogEntry::JSON_FLAGS);
                $text = is_string($quoted) ? $quoted : '""';
            }
            $parts[] = self::clean((string) $key) . '=' . $text;
        }
        return implode(' ', $parts);
    }

    /**
     * A context value as one short line of text: booleans read yes or no, a
     * list or map keeps its JSON, control characters (a newline in a post
     * title) become spaces so a record never spans lines, and a very long
     * value ends in "...".
     *
     * @param mixed $value
     */
    private static function text($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (is_array($value)) {
            $encoded = json_encode($value, LogEntry::JSON_FLAGS);
            $value = is_string($encoded) ? $encoded : '';
        }
        if (!is_scalar($value)) {
            return '';
        }
        $text = self::clean((string) $value);
        if (preg_match('/\\A.{' . self::FIELD_CLIP . '}(?=.)/us', $text, $prefix) === 1) {
            return $prefix[0] . '...';
        }
        return $text;
    }

    private static function clean(string $text): string
    {
        $cleaned = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text);
        return is_string($cleaned) ? trim($cleaned) : '';
    }
}
