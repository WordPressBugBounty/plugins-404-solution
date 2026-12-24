<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\LogEntry;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Project stored log records while redacting the private details of historical Search Console warnings.
 * A debug reader loaded after an update can still hold the previous LegacyLogLine class.
 */
final class ABJ404_Solution_LegacyLogProjection {

    /** @return array{text: string, level: string|null} */
    public static function project(string $raw): array {
        if ($raw[0] === '{' && class_exists(LogEntry::class)) {
            $entry = LogEntry::fromLine(rtrim($raw, "\r\n"));
            if (!$entry->legacy && $entry->level !== null) {
                $terminator = substr($raw, strlen($entry->raw));
                return [
                    'text' => self::legacyLine($entry) . $terminator,
                    'level' => $entry->level,
                ];
            }
        }
        return ['text' => $raw, 'level' => null];
    }

    /** Render the old report line while omitting details from historical GSC warnings. */
    public static function legacyLine(LogEntry $entry): string {
        $safeWarning = $entry->level === 'warn' ? self::boundedGscWarning($entry->event) : null;
        if ($entry->legacy || $entry->ts === null || $entry->ts === '' || $entry->level === null) {
            return $safeWarning ?? $entry->raw;
        }
        $event = $safeWarning ?? $entry->event;
        if (self::isLegacyImport($entry)) {
            return $event;
        }
        try {
            $timestamp = (new DateTimeImmutable($entry->ts))->getTimestamp();
        } catch (Exception $cause) {
            abj404_logPhpFallback('logger-internal', '[SHARED_LOG_TIMESTAMP_INVALID] Could not project log timestamp ('
                . get_class($cause) . ' code ' . $cause->getCode() . ').');
            return $safeWarning === null ? $entry->raw : '(WARN): ' . $safeWarning;
        }
        $stamp = (new ABJ404_Solution_LogTimestampFormatter())->format($timestamp);
        return $stamp . ' (' . strtoupper($entry->level) . '): ' . $event;
    }

    /** Replace a historical Search Console warning, keeping its header and status if present. */
    public static function boundedGscWarning(string $line): ?string {
        if (strpos($line, 'GSC API ') === false) {
            return null;
        }
        $header = '';
        if (preg_match(ABJ404_Solution_LegacyLogHeader::PATTERN, $line, $parts) === 1) {
            if ($parts[2] !== 'WARN') {
                return null;
            }
            $header = $parts[0];
        } elseif (strpos($line, '(WARN):') === 0) {
            $header = '(WARN):';
        }
        $message = ltrim(substr($line, strlen($header)), " \t");
        if (strpos($message, 'GSC API transport error:') === 0) {
            $summary = 'GSC API transport error.';
        } elseif (preg_match('/^(GSC API returned HTTP -?[0-9]+):/', $message, $parts) === 1) {
            $summary = $parts[1] . '.';
        } else {
            return null;
        }
        return $header === '' ? $summary : $header . ' ' . $summary;
    }

    /** Imported and preformatted records carry their original display line as the event. */
    public static function isLegacyImport(LogEntry $entry): bool {
        return !$entry->legacy && ($entry->context['legacy_import'] ?? false) === true;
    }
}
