<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The bounded, per-site options buffer for diagnostics the debug file could not take.
 *
 * @phpstan-type Buffer array{lines: list<string>, dropped: int}
 * @phpstan-type Snapshot array{status: 'found'|'absent'|'failed', stored: ?string, lines: list<string>, dropped: int}
 */
final class ABJ404_Solution_LogFallbackStore {
    public const OPTION = 'abj404_log_fallback';
    private const VERSION = 1;
    /** Line limit of the emergency log buffer. */
    public const MAX_LINES = 200;
    public const MAX_BYTES = 65536;
    public const MAX_LINE_BYTES = 4000;

    /** @var bool SQL errors may themselves be logged while a swap is in progress. */
    private static $accessingOption = false;

    /** Report whether diagnostic storage is already on this request's call stack. */
    public static function isAccessingOption(): bool {
        return self::$accessingOption;
    }

    /** @return Buffer The currently readable buffered lines, oldest first. */
    public static function read(): array {
        $snapshot = self::snapshot();
        return ['lines' => $snapshot['lines'], 'dropped' => $snapshot['dropped']];
    }

    /** @return Snapshot A fresh, byte-exact read for a reader or a physical drain. */
    public static function snapshot(): array {
        if (self::$accessingOption || !self::canUseOptions()) {
            return ['status' => 'failed', 'stored' => null] + self::decode(null);
        }
        self::$accessingOption = true;
        try {
            $result = ABJ404_Solution_OptionRowCompareAndSwap::readResult(self::OPTION);
            $raw = $result['status'] === 'found' ? $result['value'] : null;
            return ['status' => $result['status'], 'stored' => $raw] + self::decode($raw);
        } catch (Throwable $error) {
            abj404_logPhpFallback('logger-internal', 'Debug log fallback read failed ('
                . get_class($error) . ' ' . $error->getCode() . '): ' . $error->getMessage());
            return ['status' => 'failed', 'stored' => null] + self::decode(null);
        } finally {
            self::$accessingOption = false;
        }
    }

    /**
     * Append a batch with the same compare-and-swap used for one ordinary line.
     *
     * @param list<string> $lines Already sanitized, without record separators.
     * @return string|null The storage failure, or null when it succeeded.
     */
    public static function append(array $lines): ?string {
        if ($lines === []) {
            return null;
        }
        if (self::$accessingOption) {
            return 'diagnostic option access is already in progress';
        }
        if (!self::canUseOptions()) {
            return 'WordPress options are unavailable';
        }

        $boundedLines = array_map([self::class, 'truncateLine'], $lines);
        $failure = null;
        self::$accessingOption = true;
        try {
            $result = ABJ404_Solution_OptionRowCompareAndSwap::update([
                'optionName' => self::OPTION,
                'compute' => static function (?string $raw) use ($boundedLines): string {
                    $buffer = self::decode($raw);
                    $buffer['lines'] = array_merge($buffer['lines'], $boundedLines);
                    $buffer = self::withinBounds($buffer);
                    return serialize(['v' => self::VERSION] + $buffer);
                },
                'onFailure' => static function (string $error) use (&$failure): void {
                    $failure = $error;
                },
            ]);
            // A full queue of identical lines may produce the same value once
            // the dropped counter saturates. The retained record still counts.
            if ($result === ABJ404_Solution_OptionRowCompareAndSwap::RESULT_SWAPPED
                || $result === ABJ404_Solution_OptionRowCompareAndSwap::RESULT_UNCHANGED) {
                return null;
            }
            return $failure ?? ('diagnostic option write ' . $result);
        } catch (Throwable $error) {
            return get_class($error) . ' ' . $error->getCode() . ': ' . $error->getMessage();
        } finally {
            self::$accessingOption = false;
        }
    }

    /**
     * Acknowledge a successfully written snapshot. A racing append may have
     * trimmed some of its lines, so only remove its surviving written prefix.
     *
     * @param Snapshot $snapshot
     */
    public static function acknowledge(array $snapshot): bool {
        if ($snapshot['stored'] === null || $snapshot['lines'] === [] || self::$accessingOption) {
            return false;
        }
        self::$accessingOption = true;
        try {
            if (ABJ404_Solution_OptionRowCompareAndSwap::deleteIfValueIs([
                'optionName' => self::OPTION,
                'expectedValue' => $snapshot['stored'],
            ])) {
                return true;
            }
            return self::acknowledgeAfterAppend($snapshot);
        } finally {
            self::$accessingOption = false;
        }
    }

    /** Delete the admin's current buffer without deleting a racing append. */
    public static function discard(): bool {
        $snapshot = self::snapshot();
        if ($snapshot['status'] === 'absent') {
            return true;
        }
        if ($snapshot['stored'] === null) {
            return false;
        }
        self::$accessingOption = true;
        try {
            return ABJ404_Solution_OptionRowCompareAndSwap::deleteIfValueIs([
                'optionName' => self::OPTION,
                'expectedValue' => $snapshot['stored'],
            ]);
        } finally {
            self::$accessingOption = false;
        }
    }

    /** @param Snapshot $snapshot */
    private static function acknowledgeAfterAppend(array $snapshot): bool {
        $acknowledged = false;
        $result = ABJ404_Solution_OptionRowCompareAndSwap::update([
            'optionName' => self::OPTION,
            'compute' => static function (?string $raw) use ($snapshot, &$acknowledged): ?string {
                $acknowledged = $raw === null;
                $current = self::decode($raw);
                $trimmed = $current['dropped'] - $snapshot['dropped'];
                if ($trimmed < 0) {
                    return null;
                }
                $prefix = array_slice($snapshot['lines'], $trimmed);
                $startOfNewLines = count($prefix);
                if ($prefix !== array_slice($current['lines'], 0, $startOfNewLines)) {
                    return null;
                }
                $newLines = array_slice($current['lines'], $startOfNewLines);
                if ($newLines === []) {
                    return null;
                }
                // Dropped lines already written to disk are no longer missing.
                $dropped = max(0, $trimmed - count($snapshot['lines']));
                $acknowledged = true;
                return serialize(['v' => self::VERSION, 'lines' => $newLines, 'dropped' => $dropped]);
            },
        ]);
        return $acknowledged && ($result === ABJ404_Solution_OptionRowCompareAndSwap::RESULT_SWAPPED
            || $result === ABJ404_Solution_OptionRowCompareAndSwap::RESULT_UNCHANGED);
    }

    /** @return Buffer A missing or malformed value supplies no lines. */
    private static function decode(?string $raw): array {
        $empty = ['lines' => [], 'dropped' => 0];
        if ($raw === null || strncmp($raw, 'a:', 2) !== 0) {
            return $empty;
        }
        $record = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($record) || ($record['v'] ?? null) !== self::VERSION
            || !is_array($record['lines'] ?? null) || !is_int($record['dropped'] ?? null)
            || $record['dropped'] < 0 || array_values($record['lines']) !== $record['lines']) {
            return $empty;
        }
        foreach ($record['lines'] as $line) {
            if (!is_string($line)) {
                return $empty;
            }
        }
        return ['lines' => $record['lines'], 'dropped' => $record['dropped']];
    }

    /**
     * @param Buffer $buffer
     * @return Buffer
     */
    private static function withinBounds(array $buffer): array {
        $bytes = strlen(implode("\n", $buffer['lines']));
        while (count($buffer['lines']) > self::MAX_LINES || $bytes > self::MAX_BYTES) {
            $bytes -= strlen((string)array_shift($buffer['lines'])) + 1;
            if ($buffer['dropped'] < PHP_INT_MAX) {
                $buffer['dropped']++;
            }
        }
        return $buffer;
    }

    private static function truncateLine(string $line): string {
        $bounded = substr($line, 0, self::MAX_LINE_BYTES);
        if (preg_match('//u', $bounded) === 1) {
            return $bounded;
        }
        // WP options may require UTF-8. A byte cut can end inside a character.
        $encoded = json_encode($bounded, JSON_INVALID_UTF8_IGNORE | JSON_THROW_ON_ERROR);
        $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        return is_string($decoded) ? $decoded : '';
    }

    private static function canUseOptions(): bool {
        return isset($GLOBALS['wpdb']) && function_exists('get_option');
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogFallbackStore::class);
}
