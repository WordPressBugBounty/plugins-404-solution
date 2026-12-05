<?php
/** Adapt shared log records to 404 Solution's feedback text conventions. */

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log\LogEntry;

if (!defined('ABSPATH')) {
    exit;
}

final class ABJ_404_Solution_LegacyLogLine {

    /** Existing wire budget shared by the recent tail and anchored evidence. */
    const REPORT_EVIDENCE_MAX_BYTES = 262144;

    /** Maximum bytes reserved for an error that sits outside the recent tail. */
    const ERROR_EXCERPT_MAX_BYTES = 65536;

    /** Marker retained when a reportable entry reaches its byte budget. */
    const TRUNCATION_MARKER = "\n[404 Solution] debug-log entry truncated.";

    /** Render the old report line, preserving the bytes of older records. */
    public static function legacyLine(LogEntry $entry): string {
        if ($entry->legacy || $entry->ts === null || $entry->ts === '' || $entry->level === null) {
            return $entry->raw;
        }
        if (self::isLegacyImport($entry)) {
            return $entry->event;
        }
        try {
            $timestamp = (new DateTimeImmutable($entry->ts))->getTimestamp();
        } catch (Exception $cause) {
            abj404_logPhpFallback('logger-internal', '[SHARED_LOG_TIMESTAMP_INVALID] Could not project log timestamp ('
                . get_class($cause) . ' code ' . $cause->getCode() . ').');
            return $entry->raw;
        }
        $stamp = (new ABJ_404_Solution_LogTimestampFormatter())->format($timestamp);
        return $stamp . ' (' . strtoupper($entry->level) . '): ' . $entry->event;
    }

    /**
     * Interpret the first message line used by the recent-signature report.
     * Legacy logs used a site-local wall clock, with an optional zone label.
     * JSON records already carry an unambiguous UTC timestamp.
     *
     * @return array{level: string, timestamp: int, message: string}|null
     * @throws Exception When the timestamp cannot be parsed.
     */
    public static function signatureFields(LogEntry $entry): ?array {
        if ($entry->level !== 'error' && $entry->level !== 'warn') {
            return null;
        }
        $event = $entry->event;
        $firstLine = substr($event, 0, strcspn($event, "\r\n"));
        if ($entry->legacy || self::isLegacyImport($entry)) {
            // The shared decoder preserves the original line and recognizes
            // its level, but leaves the legacy timestamp unset.
            if (preg_match(ABJ_404_Solution_LegacyLogHeader::PATTERN, $firstLine, $parts) !== 1
                || !in_array($parts[2], ['ERROR', 'WARN'], true)) {
                return null;
            }
            return [
                'level' => $parts[2],
                'timestamp' => (new DateTimeImmutable($parts[1], ABJ_404_Solution_SiteTimezone::resolve()))
                    ->getTimestamp(),
                'message' => trim(substr($firstLine, strlen($parts[0]))),
            ];
        }
        if ($entry->ts === null || $entry->ts === '') {
            return null;
        }
        return [
            'level' => strtoupper($entry->level),
            'timestamp' => (new DateTimeImmutable($entry->ts))->getTimestamp(),
            'message' => trim($firstLine),
        ];
    }

    /** Imported and preformatted records carry their original display line as the event. */
    private static function isLegacyImport(LogEntry $entry): bool {
        return !$entry->legacy && ($entry->context['legacy_import'] ?? false) === true;
    }

    /**
     * Classify projected text for the legacy report and support windows.
     * For JSON the stored level is authoritative, including when message text
     * quotes a different level or contains timestamped debug breadcrumbs.
     *
     * @return array{int|false, bool, bool} Error marker offset, reportability, continuation.
     */
    public static function reportChunk(string $line, ?string $level, bool $first): array {
        $continues = !$first || ($level === null && preg_match('/^\d{4}-\d{2}-\d{2}[ T].*\(\w+\):\s.*$/', $line) !== 1);
        if (($level !== null && !$first)
            || stripos($line, 'SQL query error: DELETE command denied to user') !== false
        ) {
            return [false, false, $continues];
        }
        $error = $level === null || $level === 'error' ? stripos($line, '(ERROR)') : false;
        $warn = ($level === null || $level === 'warn') && stripos($line, '(WARN)') !== false;
        return [$error, $error !== false || $warn, $continues];
    }

    /**
     * Cap one line to the per-entry byte budget.
     *
     * @param bool $truncated Set to true when the line had to be cut.
     */
    public static function boundedLine(string $line, bool &$truncated): string {
        if (strlen($line) <= self::ERROR_EXCERPT_MAX_BYTES) {
            return $line;
        }
        $truncated = true;
        $keep = max(0, self::ERROR_EXCERPT_MAX_BYTES - strlen(self::TRUNCATION_MARKER));
        return substr($line, 0, $keep) . self::TRUNCATION_MARKER;
    }

    /**
     * Append one continuation chunk to an entry held as a single text block.
     *
     * @param bool $truncated Set to true once the entry reaches its byte budget.
     */
    public static function appendToText(string &$entry, string $line, bool &$truncated): void {
        if ($truncated) {
            return;
        }
        // Physical log lines already end in their own newline, so a
        // continuation is appended verbatim. Injecting a separator here
        // corrupted the later chunks of one over-long physical line, and
        // every consumer (dedupe signature, evidence budget, plain-text
        // support excerpt) reads the entry as text, not HTML.
        $addition = $line;
        $available = self::ERROR_EXCERPT_MAX_BYTES - strlen($entry);
        if (strlen($addition) <= $available) {
            $entry .= $addition;
            return;
        }
        $truncated = true;
        $markerBytes = strlen(self::TRUNCATION_MARKER);
        $keepExisting = max(0, self::ERROR_EXCERPT_MAX_BYTES - $markerBytes);
        $entry = substr($entry, 0, $keepExisting) . self::TRUNCATION_MARKER;
    }
}
