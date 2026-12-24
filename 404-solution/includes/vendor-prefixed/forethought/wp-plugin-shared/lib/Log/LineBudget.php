<?php
/** Fit one structured log line into a sink's byte limit without losing what names the failure. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

/**
 * Cut the least useful parts of a record first, and only as much as the limit needs:
 *
 * 1. entries from the end of context lists, such as the deepest stack frames, keeping the first few;
 * 2. the ends of long context text, largest first, then of a long event;
 * 3. whole context values, largest first;
 * 4. what is left of the event.
 *
 * A cut record carries `cut_from_bytes`, the size of the line before cutting.
 *
 * @internal
 */
final class LineBudget
{
    private const KEPT_LIST_ENTRIES = 5;
    private const KEPT_TEXT_BYTES = 300;
    private const ELLIPSIS = '...';

    /**
     * @param int $limit The largest line in bytes, without its terminator.
     * @return string|null The line unchanged or cut to the limit; null when it is not a structured record or even its
     *                     bare fields exceed the limit.
     */
    public static function fit(string $line, int $limit): ?string
    {
        if (strlen($line) <= $limit) {
            return $line;
        }
        $fields = json_decode($line, true);
        if (!is_array($fields) || !is_string($fields['event'] ?? null)) {
            return null;
        }
        $context = is_array($fields['context'] ?? null) ? $fields['context'] : [];
        $fields['context'] = ['cut_from_bytes' => strlen($line)] + $context;

        $fields = self::shortenLists($fields, self::excess($fields, $limit));
        $fields = self::shortenContextText($fields, self::excess($fields, $limit));
        $fields['event'] = self::shorten($fields['event'], self::excess($fields, $limit), self::KEPT_TEXT_BYTES);
        $fields = self::dropValues($fields, self::excess($fields, $limit));
        $fields['event'] = self::shorten($fields['event'], self::excess($fields, $limit), 0);
        return self::excess($fields, $limit) > 0 ? null : LogEntry::encode($fields);
    }

    private static function excess(array $fields, int $limit): int
    {
        return strlen(LogEntry::encode($fields)) - $limit;
    }

    private static function shortenLists(array $fields, int $excess): array
    {
        foreach (self::largestFirst(array_filter($fields['context'], 'is_array')) as $key) {
            // Each entry's size is counted once, so a list of many thousands costs one pass.
            while ($excess > 0 && count($fields['context'][$key]) > self::KEPT_LIST_ENTRIES) {
                $excess -= self::bytes(array_pop($fields['context'][$key])) + 1;
            }
        }
        return $fields;
    }

    private static function shortenContextText(array $fields, int $excess): array
    {
        foreach (self::largestFirst(array_filter($fields['context'], 'is_string')) as $key) {
            $text = $fields['context'][$key];
            $fields['context'][$key] = self::shorten($text, $excess, self::KEPT_TEXT_BYTES);
            // Every removed byte frees at least one byte of JSON; escapes only free more.
            $excess -= strlen($text) - strlen($fields['context'][$key]);
        }
        return $fields;
    }

    /** Take up to $excess bytes off the end of a text, leaving it at least $keep bytes long. */
    private static function shorten(string $text, int $excess, int $keep): string
    {
        $length = strlen($text);
        return $excess <= 0 || $length <= $keep ? $text : self::clip($text, max($keep, $length - $excess));
    }

    private static function dropValues(array $fields, int $excess): array
    {
        foreach (self::largestFirst($fields['context']) as $key) {
            if ($excess <= 0) {
                break;
            }
            $excess -= self::bytes($fields['context'][$key]) + self::bytes((string) $key) + 2;
            unset($fields['context'][$key]);
        }
        return $fields;
    }

    /** @return list<int|string> The keys, the one with the longest JSON first. */
    private static function largestFirst(array $values): array
    {
        $sizes = array_map([self::class, 'bytes'], $values);
        arsort($sizes);
        return array_keys($sizes);
    }

    /** @param mixed $value */
    private static function bytes($value): int
    {
        return strlen((string) json_encode($value, LogEntry::JSON_FLAGS));
    }

    /** Cut valid UTF-8 text to at most $bytes, ending in "..." and never inside a character. */
    private static function clip(string $text, int $bytes): string
    {
        $end = $bytes - strlen(self::ELLIPSIS);
        if ($end <= 0) {
            return '';
        }
        // Back up over continuation bytes to the start of the character the cut fell in.
        while ($end > 0 && (ord($text[$end]) & 0xC0) === 0x80) {
            $end--;
        }
        return substr($text, 0, $end) . self::ELLIPSIS;
    }
}
