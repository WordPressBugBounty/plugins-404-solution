<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Persists pre-operation checkpoint intent without touching WordPress paths.
 *
 * Healthy boot captures the guarded uploads directory for the crash beacon.
 * The intent sink reuses that path. Appends use O_APPEND under the same
 * nonblocking lock as rotation, so an intent cannot follow a retired inode.
 */
final class ABJ404_Solution_CheckpointIntentStore {

    /**
     * Retain at least the ordinary checkpoint journal's measured session.
     *
     * This sink is deliberately independent of the ordinary writer, so the
     * value stays literal instead of loading that class before the first
     * intent append. CheckpointIntentStoreTest pins the two retention
     * windows together. A smaller window lets sibling AJAX traffic rotate an
     * unmatched pre-directory intent away while the same session remains in
     * the ordinary journal and before a support request can rank it.
     */
    const MAX_BYTES = 4194304;

    /**
     * Append one intent record. Never throws.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function append(array $record): array {
        $startedNs = self::monotonicNanoseconds();
        $requestId = self::recordString($record, 'request_id', 'unknown00');
        $event = self::recordString($record, 'intended_event', 'unknown');
        try {
            $paths = self::pathMap();
            if ($paths === null) {
                $count = $GLOBALS['abj404_checkpoint_intent_skipped'] ?? 0;
                $GLOBALS['abj404_checkpoint_intent_skipped'] = (is_int($count) ? $count : 0) + 1;
                return self::result('skipped', 'uploads_directory_unavailable',
                    $requestId, $event, $startedNs);
            }
            $json = ABJ404_Solution_Utf8SafeRecord::encode($record, 'AJAX checkpoint intent record', JSON_UNESCAPED_SLASHES);
            if ($json === '') {
                self::reportFailure('AJAX checkpoint intent JSON encoding failed.');
                return self::result('failed', 'json_encode_failed',
                    $requestId, $event, $startedNs);
            }
            $outcome = self::appendLine($paths, $json . "\n");
            return self::result($outcome['status'], $outcome['reason'],
                $requestId, $event, $startedNs);
        } catch (Throwable $e) {
            self::reportFailure('AJAX checkpoint intent append failed: ' . $e->getMessage());
            return self::result('failed', 'unexpected_failure',
                $requestId, $event, $startedNs);
        }
    }

    /**
     * Existing fallback files, oldest first, for support collection.
     *
     * @return array<int, string>
     */
    public static function paths(): array {
        return array_values(array_filter(self::candidatePaths(), static function (string $path): bool {
            clearstatcache(true, $path);
            $isFile = ABJ404_Solution_HostFilesystemCall::isFile($path);
            if ($isFile['warning'] !== null && $isFile['warning'] !== '') {
                self::reportFailure('AJAX checkpoint intent path check failed: ' . $path . ' (' . $isFile['warning'] . ')');
            }
            return $isFile['warning'] === null && (bool)$isFile['result'];
        }));
    }

    /**
     * Deterministic fallback candidates for cleanup and failure verification.
     *
     * @return array<int, string>
     */
    public static function candidatePaths(): array {
        $paths = self::pathMap();
        return $paths === null ? array() : array($paths['rotated'], $paths['current']);
    }

    /**
     * @param array{current: string, rotated: string, lock: string} $paths
     * @return array{status: string, reason: string}
     */
    private static function appendLine(array $paths, string $line): array {
        $incomingBytes = strlen($line);
        if ($incomingBytes > self::MAX_BYTES) {
            self::reportFailure('AJAX checkpoint intent record exceeds the journal size limit: ' . $paths['current']);
            return array('status' => 'failed', 'reason' => 'record_too_large');
        }
        $warningMessages = array_fill(0, 0, '');
        $warningHandler = static function (int $severity, string $message) use (&$warningMessages): bool {
            if (($severity & (E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE)) !== 0) {
                $warningMessages[] = $message;
                return true;
            }
            return false;
        };
        set_error_handler($warningHandler, E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE);
        try {
            // This handler owns only the synchronous sink operations below.
            // Its local message keeps repeated identical warnings attributable
            // without changing the caller's last-error snapshot.
            $acquired = ABJ404_Solution_DiagnosticAppendStream::acquireExclusive($paths['lock'], 0);
            if ($acquired['status'] !== 'complete') {
                self::reportFailure('AJAX checkpoint intent lock could not be acquired: ' . $paths['lock']
                    . ' (' . ($acquired['warning'] !== '' ? $acquired['warning'] : $acquired['reason']) . ')');
                // Opening the sidecar is part of opening the intent sink.
                $reason = $acquired['reason'] === 'lock_open_failed' ? 'intent_open_failed' : 'intent_lock_failed';
                return array('status' => 'failed', 'reason' => $reason);
            }
            try {
                $size = ABJ404_Solution_DiagnosticAppendStream::revalidatedSizeOf($paths['current']);
                if (($size + $incomingBytes) > self::MAX_BYTES && !self::rotate($paths, $warningMessages)) {
                    return array('status' => 'failed', 'reason' => 'intent_rotation_failed');
                }
                $outcome = self::writeLine($paths['current'], $line, $warningMessages);
                if ($outcome['status'] === 'complete' && $warningMessages !== array()) {
                    self::reportFailure('AJAX checkpoint intent completed with filesystem warnings: '
                        . self::warningSuffix($warningMessages));
                }
                return $outcome;
            } finally {
                ABJ404_Solution_DiagnosticAppendStream::release($paths['lock']);
            }
        } finally {
            // Restore the request's previous handler and its error mask before
            // returning to the caller, including every failure path above.
            restore_error_handler();
        }
    }

    /**
     * Rotate an over-capacity journal while the caller owns the intent lock.
     *
     * @param array{current: string, rotated: string, lock: string} $paths
     * @param list<string> $warningMessages
     */
    private static function rotate(array $paths, array &$warningMessages): bool {
        clearstatcache(true, $paths['rotated']);
        if (is_file($paths['rotated']) && !unlink($paths['rotated'])) {
            self::reportFailure('AJAX checkpoint intent rotated file could not be deleted: '
                . $paths['rotated'] . self::warningSuffix($warningMessages));
            return false;
        }
        if (!rename($paths['current'], $paths['rotated'])) {
            self::reportFailure('AJAX checkpoint intent file could not be rotated: '
                . $paths['current'] . self::warningSuffix($warningMessages));
            return false;
        }
        ABJ404_Solution_DiagnosticAppendStream::invalidate($paths['current']);
        return true;
    }
    /**
     * @param list<string> $warningMessages
     * @return array{status: string, reason: string}
     */
    private static function writeLine(string $path, string $line, array &$warningMessages): array {
        $result = ABJ404_Solution_DiagnosticAppendStream::append($path, $line);
        if ($result['status'] === 'complete') {
            return array('status' => 'complete', 'reason' => '');
        }
        // The append stream captures its own native warnings, so the handler
        // that fills $warningMessages never sees them: carry the cause over.
        if ($result['warning'] !== '') {
            $warningMessages[] = $result['warning'];
        }
        if ($result['reason'] === 'open_failed') {
            self::reportFailure('AJAX checkpoint intent file could not be opened: '
                . $path . self::warningSuffix($warningMessages));
            return array('status' => 'failed', 'reason' => 'intent_open_failed');
        }
        self::reportFailure('AJAX checkpoint intent append/flush failed: '
            . $path . self::warningSuffix($warningMessages));
        return array('status' => 'failed', 'reason' => 'intent_append_failed');
    }

    /** @return array{current: string, rotated: string, lock: string}|null */
    private static function pathMap(): ?array {
        $beaconPath = $GLOBALS['abj404_crash_beacon_path'] ?? null;
        if (!is_string($beaconPath) || $beaconPath === '') {
            return null;
        }
        $scope = defined('ABSPATH') ? (string)ABSPATH : __DIR__;
        $digest = strtr(hash('sha256', $scope), '0123456789', 'abcdefghij');
        $stem = dirname($beaconPath) . DIRECTORY_SEPARATOR . 'abj-checkpoint-intent-' . $digest;
        return array(
            'current' => $stem . '.jsonl',
            'rotated' => $stem . '.old.jsonl',
            'lock' => $stem . '.lock',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function result(
        string $status,
        string $reason,
        string $requestId,
        string $event,
        int $startedNs
    ): array {
        $result = array('status' => $status, 'request_id' => $requestId,
            'event' => $event, 'elapsed_us' => self::elapsedMicroseconds($startedNs));
        if ($reason !== '') {
            $result['reason'] = $reason;
        }
        return $result;
    }

    /** @param array<string, mixed> $record */
    private static function recordString(array $record, string $key, string $fallback): string {
        return isset($record[$key]) && is_string($record[$key]) ? $record[$key] : $fallback;
    }

    /** @param list<string> $warningMessages */
    private static function warningSuffix(array $warningMessages): string {
        if ($warningMessages === array()) {
            return '';
        }
        return ' (' . implode('; ', $warningMessages) . ')';
    }

    private static function monotonicNanoseconds(): int {
        return function_exists('hrtime') ? (int)hrtime(true) : 0;
    }

    private static function elapsedMicroseconds(int $startedNs): int {
        return max(0, (int)round((self::monotonicNanoseconds() - $startedNs) / 1000));
    }

    private static function reportFailure(string $message): void {
        abj404_logPhpFallback('ajax-checkpoint', $message);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_CheckpointIntentStore::class);
}
