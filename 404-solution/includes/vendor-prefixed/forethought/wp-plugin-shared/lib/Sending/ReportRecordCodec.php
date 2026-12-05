<?php
/** Default records for plugins without a legacy outbox shape. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;

/**
 * Store the public report fields alongside the delivery keys.
 *
 * A field holding any non-ASCII byte is stored as its JSON text, which is ASCII, and named in
 * `text_json`, so a three-byte options table cannot refuse a four-byte character and bytes that
 * are not UTF-8 are repaired as the JSON wire repairs them. A field of plain ASCII stays as it is.
 */
final class ReportRecordCodec implements RecordCodec
{
    /** Record key naming the fields stored as JSON text; always written so a merge replaces a stale list. */
    private const WRAPPED = 'text_json';

    /** Serialize the report fields with the package-owned delivery metadata. */
    public function encode(Report $report, array $delivery): array
    {
        $fields = $report->toArray();
        $wrapped = [];
        foreach ($fields as $name => $value) {
            if (is_string($value) || is_array($value)) {
                if (preg_match('/[^\x00-\x7f]/', serialize($value)) === 1) {
                    $fields[$name] = self::toJson($name, $value);
                    $wrapped[] = $name;
                }
            }
        }
        $fields[self::WRAPPED] = $wrapped;
        return array_replace($fields, $delivery);
    }

    /** Decode just the report fields and the time of its last merged occurrence. */
    public function decode(array $record): Report
    {
        $fields = array_intersect_key($record, get_class_vars(Report::class));
        foreach (self::wrappedNames($record) as $name) {
            if (array_key_exists($name, $fields)) {
                $fields[$name] = self::fromJson($name, $fields[$name]);
            }
        }
        if (!array_key_exists('id', $fields)) {
            $fields['id'] = $record['request_id'] ?? '';
        }
        if (is_array($fields['context'] ?? null) && is_string($record['last_at'] ?? null)) {
            $fields['context']['last_at'] = $record['last_at'];
        }
        return Report::create($fields);
    }

    /** Accept the persisted marker, which the outbox writes from a verified user act. */
    public function isUserInitiated(array $record): bool
    {
        return ($record[ConsentGate::USER_ACT] ?? null) === true;
    }

    /** @return list<string> */
    private static function wrappedNames(array $record): array
    {
        $names = $record[self::WRAPPED] ?? [];
        if (!is_array($names)) {
            // Built before the throw because WPCS cannot escape a Throwable argument (docs/exception-escaping.md).
            $failure = self::invalid(self::WRAPPED, 'The record lists its JSON text fields in an unreadable form.');
            throw $failure;
        }
        return array_values(array_filter($names, 'is_string'));
    }

    /** @param string|array $value */
    private static function toJson(string $name, $value): string
    {
        $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            $failure = new PackageError(
                'REPORT_RECORD_TEXT_UNENCODABLE',
                \esc_html($name),
                'A report field could not be stored as JSON text: ' . json_last_error_msg() . '.',
                'Keep report fields to strings, numbers, booleans, null and arrays of them.'
            );
            throw $failure;
        }
        return $json;
    }

    /** @param mixed $stored */
    private static function fromJson(string $name, $stored)
    {
        $value = is_string($stored) ? json_decode($stored, true) : null;
        if ($value === null && $stored !== 'null') {
            $failure = self::invalid($name, 'A stored report field is marked as JSON text but does not hold valid JSON.');
            throw $failure;
        }
        return $value;
    }

    private static function invalid(string $key, string $message): PackageError
    {
        return new PackageError('REPORT_RECORD_TEXT_INVALID', \esc_html($key), $message,
            'Check the configured store and its record codec.');
    }
}
