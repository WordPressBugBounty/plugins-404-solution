<?php
/** Bounded database fallback for lines the configured file cannot accept. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\OptionRow;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RandomUuid;

/**
 * Read both historical v1 keys and write the key the plugin configured.
 * Append and acknowledge with 404's conditional option-row operations.
 *
 * A row also carries an identity and a running count of the lines ever appended to it, so a line has one absolute
 * position that survives eviction and acknowledgement. A reader that sees a stale copy of the row uses it to tell
 * the lines that are already in the log file from the ones that are not. A row without them (written by an older
 * version) has no position, and none of its lines can be told apart.
 *
 * In the row, a structured record writes its non-ASCII characters as JSON escapes, so a three-byte options table cannot
 * refuse it. It is the same record to anything that reads the row; a snapshot gives back the original bytes.
 *
 * @phpstan-type Snapshot array{fingerprint: ?string, versionKey: string, lines: list<string>, dropped: int, id: ?string, end: int, skip: int}
 */
final class DbFallbackRing
{
    /** Maximum size of one buffered physical log line, as a snapshot returns it. */
    public const MAX_LINE_BYTES = 4000;

    private const MAX_LINES = 200;
    private const MAX_BYTES = 65536;
    private const SCHEMA_VERSION = 1;
    private const MAX_ATTEMPTS = 3;

    private OptionRow $option;
    private string $versionKey;

    /** Use the plugin's fallback option and version key. */
    public function __construct(string $name, string $versionKey)
    {
        $this->versionKey = $versionKey;
        $this->option = new OptionRow($name, new Runner(), false, static fn (string $operation, DatabaseError $error): PackageError => new PackageError(
            'LOG_FALLBACK_DATABASE_FAILED',
            'log.dbFallbackOption.' . $operation,
            'A WordPress option-row operation failed.',
            'Check database access for the configured log fallback option.',
            $error
        ));
    }

    /** @return Snapshot The current lines and their exact option-row identity. */
    public function snapshot(): array
    {
        $row = $this->option->read();
        if ($row !== null && !$row['exact']) {
            throw new PackageError('LOG_FALLBACK_DATABASE_FAILED', 'log.dbFallbackOption.read',
                'The log fallback option cannot be read in the connection character set.',
                'Align the WordPress database connection character set with the options column.');
        }
        $raw = $row['option_value'] ?? '';
        $record = strpos($raw, 'a:') === 0 ? @unserialize($raw, ['allowed_classes' => false]) : null;
        $valid = is_array($record) && (($record['v'] ?? null) === self::SCHEMA_VERSION
            || ($record['schema_version'] ?? null) === self::SCHEMA_VERSION);
        $lines = $valid && is_array($record['lines'] ?? null) ? array_values(array_filter($record['lines'], 'is_string')) : [];
        $lines = array_map([self::class, 'fromRow'], $lines);
        $dropped = $valid && is_int($record['dropped'] ?? null) ? max(0, $record['dropped']) : 0;
        return [
            'fingerprint' => $row['fingerprint'] ?? null,
            'versionKey' => $this->versionKey,
            'lines' => $lines,
            'dropped' => $dropped,
            'id' => $valid && is_string($record['id'] ?? null) && $record['id'] !== '' && is_int($record['end'] ?? null)
                ? $record['id'] : null,
            'end' => $valid && is_int($record['end'] ?? null) ? max(count($lines), $record['end']) : 0,
            // Lines at the front the caller knows are already in the log file; the ring never sets it.
            'skip' => 0,
        ];
    }

    /** Keep one bounded structured line without overwriting a concurrent append. */
    public function append(string $line): void
    {
        $line = self::boundedLine($line);
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $record = $this->snapshot();
            if ($record['id'] === null) {
                // A new row, or one an older version wrote: its present lines take positions 0 up.
                $record['id'] = str_replace('-', '', RandomUuid::generate());
                $record['end'] = count($record['lines']);
            }
            $record['lines'][] = $line;
            $record['end']++;
            $record = self::bounded($record);
            if ($this->option->swap($record['fingerprint'], self::serializeRecord($record))) {
                return;
            }
        }
        throw self::conflict('append');
    }

    private static function boundedLine(string $line): string
    {
        $fitted = LineBudget::fit($line, self::MAX_LINE_BYTES);
        if ($fitted !== null) {
            return $fitted;
        }
        $entry = LogEntry::fromLine($line);
        return LogEntry::encode([
            'ts' => $entry->ts,
            'level' => $entry->level,
            'event' => 'log.fallback_line_too_large',
            'request_id' => $entry->requestId,
            'context' => ['line_bytes' => strlen($line)],
        ]);
    }

    /**
     * Forget only the lines this writer persisted, preserving concurrent appends.
     *
     * @param Snapshot $written
     */
    public function acknowledge(array $written): void
    {
        if ($this->option->swap($written['fingerprint'], null)) {
            return;
        }
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $current = $this->snapshot();
            if ($current['fingerprint'] === null) {
                return;
            }
            $remaining = self::afterWrittenPrefix($current, $written);
            $value = $remaining['lines'] === [] ? null : self::serializeRecord($remaining);
            if ($this->option->swap($remaining['fingerprint'], $value)) {
                return;
            }
        }
        throw self::conflict('acknowledge');
    }

    /** @param Snapshot $record @return Snapshot */
    private static function bounded(array $record): array
    {
        $bytes = strlen(implode("\n", array_map([self::class, 'toRow'], $record['lines'])));
        while (count($record['lines']) > self::MAX_LINES || $bytes > self::MAX_BYTES) {
            $bytes -= strlen(self::toRow(array_shift($record['lines']))) + 1;
            if ($record['dropped'] < PHP_INT_MAX) {
                $record['dropped']++;
            }
        }
        return $record;
    }

    /** @param Snapshot $current @param Snapshot $written @return Snapshot */
    private static function afterWrittenPrefix(array $current, array $written): array
    {
        // A concurrent append may have evicted some of the written prefix.
        $trimmed = $current['dropped'] - $written['dropped'];
        $prefix = array_slice($written['lines'], max(0, $trimmed));
        $count = count($prefix);
        if ($trimmed < 0 || $prefix !== array_slice($current['lines'], 0, $count)) {
            throw self::conflict('acknowledge');
        }
        $current['lines'] = array_slice($current['lines'], $count);
        $current['dropped'] = max(0, $trimmed - count($written['lines']));
        return $current;
    }

    /** @param Snapshot $record */
    private static function serializeRecord(array $record): string
    {
        return serialize([
            $record['versionKey'] => self::SCHEMA_VERSION,
            'lines' => array_map([self::class, 'toRow'], $record['lines']),
            'dropped' => $record['dropped'],
        ] + ($record['id'] === null ? [] : ['id' => $record['id'], 'end' => $record['end']]));
    }

    /** Spell a structured record's non-ASCII characters as JSON escapes; any other line is stored as it is. */
    private static function toRow(string $line): string
    {
        if (preg_match('/[^\x00-\x7f]/', $line) !== 1 || LogEntry::fromLine($line)->legacy) {
            return $line;
        }
        // A record that parsed holds such characters only inside JSON strings, where an escape means the same.
        return (string) preg_replace_callback(
            '/[^\x00-\x7f]+/u',
            static fn (array $run): string => substr((string) json_encode($run[0]), 1, -1),
            $line
        );
    }

    /** Undo toRow(), byte for byte for a line LogEntry encoded. */
    private static function fromRow(string $line): string
    {
        if (strpos($line, '\\u') === false || LogEntry::fromLine($line)->legacy) {
            return $line;
        }
        // Every escape is matched whole, so a "u" after an escaped backslash stays the text it is.
        return (string) preg_replace_callback(
            '/\\\\(?:ud[89ab][0-9a-f]{2}\\\\ud[c-f][0-9a-f]{2}|u[0-9a-f]{4}|.)/',
            static function (array $escape): string {
                $character = json_decode('"' . $escape[0] . '"');
                // LogEntry escapes ASCII controls and the two Unicode line separators itself, so those stay.
                return is_string($character) && ord($character[0]) > 0x7f && !in_array($character, ["\u{2028}", "\u{2029}"], true)
                    ? $character : $escape[0];
            },
            $line
        );
    }

    private static function conflict(string $operation): PackageError
    {
        return new PackageError(
            'LOG_FALLBACK_CONFLICT',
            'log.dbFallbackOption.' . $operation,
            'The fallback option changed during the log operation.',
            'Check for another writer using the same fallback option.'
        );
    }
}
