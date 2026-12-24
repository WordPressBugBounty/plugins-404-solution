<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Persists one checkpoint record with bounded lock acquisition.
 *
 * A held filesystem lock must never manufacture the timeout this diagnostic
 * is measuring. The journal lock sequences normal writes and rotation. All
 * writers hold the active inode lock from capacity check through flush or
 * rename, including the paired O_APPEND write after a journal lock timeout.
 */
final class ABJ404_Solution_CheckpointJournalWriter {

    const CHECKPOINT_FILE = 'abj404_ajax_checkpoints.jsonl';
    const ROTATED_FILE = 'abj404_ajax_checkpoints.old.jsonl';
    const LOCK_FILE = 'abj404_ajax_checkpoints.lock';
    /**
     * The single pending generation. Rotation cannot reuse this path until
     * ABJ404_Solution_RequiredEvidenceRetention has published its evidence.
     */
    const EVICTING_FILE = 'abj404_ajax_checkpoints.evicting.jsonl';
    /**
     * One current plus one rotated file retain a measured worst-case session.
     *
     * Sized against the measurement, not chosen for tidiness, and raised once
     * per schema that adds per-record volume -- because the failure mode of an
     * undersized cap is not "less detail", it is rotation DELETING the first
     * failures of a session before support extraction can ever rank them.
     * Schema 3 added host pressure and recorder cost and forced the move from
     * 512 KB to 1 MB. Schema 4 adds the intra-stage per-query and per-row
     * channels, which take a table request from 26-27 records (~13-16 KB) to
     * ~59 records (~30 KB); the worst-case session this project calibrates
     * against -- six failing attempts, the seven-step canary ladder, and sixty
     * detect-only polls, 69 requests in all -- measures 2,096,927 bytes, so a
     * 1 MB cap rotated twice and deleted every one of the six failures.
     *
     * Retention worst case is ONE cap's worth (immediately after a rotation
     * the current file is empty), so the cap itself, not cap*2, is what has to
     * exceed a whole session. 4 MB leaves roughly 1.9x headroom over the
     * measured one. SupportEvidenceWorstCaseVolumeTest is that measurement
     * turned into a gate, and it fails if this drifts back under it.
     *
     * The ~59 records / ~30 KB per table request above predates the write-ahead
     * brackets. Measured on 2026-12-06 with debug mode on, one Redirects table
     * request writes ~2,050 records / ~915 KB (hook-lifecycle brackets 34%,
     * per-query preflight brackets 17%), and a whole page load with its count
     * and pagination requests ~2 MB. No cap sized to a session can promise
     * that a given request outlives the traffic after it, so the evidence
     * that is read back by identity rather than by volume does not rely on
     * the cap: rotation hands the generation it deletes to
     * ABJ404_Solution_RequiredEvidenceRetention first.
     */
    const MAX_CHECKPOINT_BYTES = 4194304;
    const LOCK_WAIT_TIMEOUT_US = 50000;

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed> Measured write result for the next record.
     */
    public static function append(string $directory, array $record): array {
        $startedNs = self::monotonicNanoseconds();
        $event = is_string($record['event'] ?? null) ? $record['event'] : 'unknown';
        $requestId = is_string($record['request_id'] ?? null) ? $record['request_id'] : 'unknown00';
        $path = $directory . self::CHECKPOINT_FILE;
        $json = ABJ404_Solution_Utf8SafeRecord::encode($record, 'AJAX checkpoint record', JSON_UNESCAPED_SLASHES);
        if ($json === '') {
            self::reportFailure('AJAX checkpoint JSON encoding failed.');
            return self::result(array('status' => 'failed', 'reason' => 'json_encode_failed',
                'request_id' => $requestId, 'event' => $event, 'started_ns' => $startedNs));
        }

        $lockPath = $directory . self::LOCK_FILE;
        $acquired = ABJ404_Solution_DiagnosticAppendStream::acquireExclusive(
            $lockPath,
            self::LOCK_WAIT_TIMEOUT_US
        );
        if ($acquired['status'] === 'failed') {
            self::reportFailure('AJAX checkpoint lock file could not be opened: ' . $lockPath
                . ($acquired['warning'] !== '' ? ' (' . $acquired['warning'] . ')' : ''));
            return self::result(array('status' => 'failed', 'reason' => 'lock_open_failed',
                'request_id' => $requestId, 'event' => $event, 'started_ns' => $startedNs));
        }
        $status = 'complete';
        $reason = '';
        $pending = '';
        try {
            if ($acquired['status'] === 'lock_timeout') {
                $status = 'lock_timeout';
                $reason = 'lock_wait_exceeded';
                $waitUs = self::elapsedMicroseconds($startedNs);
                self::appendLockTimeoutRecord(array(
                    'path' => $path,
                    'record' => $record,
                    'line' => $json . "\n",
                    'blocked_event' => $event,
                    'wait_us' => $waitUs,
                ));
                self::reportFailure('AJAX checkpoint lock timed out after ' . $waitUs . 'us: ' . $path);
                return self::result(array('status' => $status, 'reason' => $reason,
                    'request_id' => $requestId, 'event' => $event, 'started_ns' => $startedNs));
            }
            $outcome = self::appendUnderLock(array(
                'directory' => $directory,
                'path' => $path,
                'line' => $json . "\n",
            ));
            $status = $outcome['status'];
            $reason = $outcome['reason'];
            $pending = $outcome['pending'];
        } finally {
            $released = ABJ404_Solution_DiagnosticAppendStream::release($lockPath);
            if ($released['status'] === 'failed') {
                $status = 'failed';
                $reason = 'unlock_failed';
                self::reportFailure('AJAX checkpoint lock could not be released: ' . $path);
            }
        }
        if ($pending !== '') {
            // Outside the append lock: reading a whole generation must not
            // make every concurrent writer wait out its lock deadline.
            ABJ404_Solution_RequiredEvidenceRetention::retain($directory, $pending);
        }
        return self::result(array('status' => $status, 'reason' => $reason,
            'request_id' => $requestId, 'event' => $event, 'started_ns' => $startedNs));
    }

    /**
     * @param array{directory: string, path: string, line: string} $write
     * @return array{status: string, reason: string, pending: string} pending is
     *   the path to fold after unlocking, or '' when no fold is needed.
     */
    private static function appendUnderLock(array $write): array {
        $path = $write['path'];
        $line = $write['line'];
        $bytes = strlen($line);
        if ($bytes > self::MAX_CHECKPOINT_BYTES) {
            self::reportFailure('AJAX checkpoint record exceeds the journal size limit: ' . $path);
            return array('status' => 'failed', 'reason' => 'record_too_large', 'pending' => '');
        }
        // A request that began on 4.4.2 or 4.4.3 can still hold its append stream after the update.
        if (!method_exists(ABJ404_Solution_DiagnosticAppendStream::class, 'acquireCurrentExclusive')) { // @phpstan-ignore function.alreadyNarrowedType (the released class can be in memory)
            self::reportFailure('AJAX checkpoint skipped after plugin update because the active journal reservation is unavailable: ' . $path);
            return array('status' => 'failed', 'reason' => 'released_append_stream', 'pending' => '');
        }
        $pending = '';
        for ($generation = 0; $generation < 2; $generation++) {
            $active = ABJ404_Solution_DiagnosticAppendStream::acquireCurrentExclusive($path);
            if ($active['bytes'] === null) {
                if ($active['reason'] === 'lock_open_failed') {
                    $warning = $active['warning'] !== '' ? ' (' . $active['warning'] . ')' : '';
                    self::reportFailure('AJAX checkpoint file could not be opened: ' . $path . $warning);
                    return array('status' => 'failed', 'reason' => 'journal_open_failed', 'pending' => $pending);
                }
                $cause = $active['warning'] !== '' ? $active['warning'] : $active['reason'];
                self::reportFailure('AJAX checkpoint live file could not be locked and measured: ' . $path . ' (' . $cause . ')');
                return array('status' => 'failed', 'reason' => $active['reason'], 'pending' => $pending);
            }
            try {
                if ($bytes <= self::MAX_CHECKPOINT_BYTES - $active['bytes']) {
                    return self::appendToLockedJournal($path, $line, $pending);
                }
                if ($generation === 0) {
                    $rotation = self::rotateUnderLock($write['directory']);
                    if ($rotation['status'] !== 'complete') {
                        return $rotation;
                    }
                    $pending = $rotation['pending'];
                }
            } finally {
                // Rotation already closed the retired descriptor.
                $released = ABJ404_Solution_DiagnosticAppendStream::release($path);
                if ($released['status'] === 'failed') {
                    ABJ404_Solution_DiagnosticAppendStream::invalidate($path);
                    self::reportFailure('AJAX checkpoint live file lock could not be released: ' . $path);
                }
            }
        }
        // A timeout writer can fill the replacement after rename.
        self::reportFailure('AJAX checkpoint record exceeds the remaining capacity of the replacement journal: ' . $path);
        return array('status' => 'failed', 'reason' => 'replacement_at_capacity', 'pending' => $pending);
    }

    /** @return array{status: string, reason: string, pending: string} */
    private static function appendToLockedJournal(string $path, string $line, string $pending): array {
        $written = ABJ404_Solution_DiagnosticAppendStream::append($path, $line);
        if ($written['status'] === 'complete') {
            return array('status' => 'complete', 'reason' => '', 'pending' => $pending);
        }
        // The append stream captured the native cause; name it in the report.
        $cause = $written['warning'] !== '' ? ' (' . $written['warning'] . ')' : '';
        if ($written['reason'] === 'open_failed') {
            self::reportFailure('AJAX checkpoint file could not be opened: ' . $path . $cause);
            return array('status' => 'failed', 'reason' => 'journal_open_failed', 'pending' => $pending);
        }
        self::reportFailure('AJAX checkpoint append/flush failed: ' . $path . $cause);
        return array('status' => 'failed', 'reason' => 'append_flush_failed', 'pending' => $pending);
    }

    /** @return array{status: string, reason: string, pending: string} */
    private static function rotateUnderLock(string $directory): array {
        $pending = $directory . self::EVICTING_FILE;
        clearstatcache(true, $pending);
        if (ABJ404_Solution_HostFilesystemCall::fileExists($pending)['result']) {
            // This append would exceed the cap. Keep the pending evidence
            // for the fold this request retries after releasing the lock.
            return array('status' => 'failed', 'reason' => 'retirement_pending', 'pending' => $pending);
        }

        // The lock used to measure capacity still seals the active inode.
        try {
            return self::moveJournalGenerations($directory);
        } finally {
            // Close the rotated descriptor and release its inode lock. A
            // writer that opened it earlier must recheck the active name.
            ABJ404_Solution_DiagnosticAppendStream::invalidate($directory . self::CHECKPOINT_FILE);
        }
    }

    /** @return array{status: string, reason: string, pending: string} */
    private static function moveJournalGenerations(string $directory): array {
        $pending = $directory . self::EVICTING_FILE;
        $old = $directory . self::ROTATED_FILE;
        $pendingPath = '';
        if (ABJ404_Solution_HostFilesystemCall::isFile($old)['result']) {
            $retired = ABJ404_Solution_HostFilesystemCall::rename($old, $pending);
            if (!$retired['result']) {
                self::reportFailure('AJAX checkpoint rotated file could not be retired: ' . $old
                    . ($retired['warning'] !== null ? ' (' . $retired['warning'] . ')' : ''));
                return array('status' => 'failed', 'reason' => 'rotated_file_retire_failed', 'pending' => '');
            }
            $pendingPath = $pending;
        }

        $path = $directory . self::CHECKPOINT_FILE;
        if (ABJ404_Solution_HostFilesystemCall::isFile($path)['result']) {
            $renamed = ABJ404_Solution_HostFilesystemCall::rename($path, $old);
            if (!$renamed['result']) {
                self::reportFailure('AJAX checkpoint file could not be rotated: ' . $path
                    . ($renamed['warning'] !== null ? ' (' . $renamed['warning'] . ')' : ''));
                return array('status' => 'failed', 'reason' => 'rotation_rename_failed', 'pending' => $pendingPath);
            }
        }
        return array('status' => 'complete', 'reason' => '', 'pending' => $pendingPath);
    }

    /**
     * Preserve the checkpoint and report the lock timeout in one emergency append.
     *
     * Deliberately opens its own descriptor rather than reusing the
     * request-scoped one: this path exists because the ordinary write path is
     * stuck, so it must not depend on that path's state. It is also rare by
     * construction (once per stuck lock), so the open it pays for is not the
     * per-record cost DiagnosticAppendStream removes.
     *
     * @param array{path: string, record: array<string, mixed>, line: string, blocked_event: string, wait_us: int} $timeout
     */
    private static function appendLockTimeoutRecord(array $timeout): void {
        $path = $timeout['path'];
        $blockedRecord = $timeout['record'];
        $blockedEvent = $timeout['blocked_event'];
        $waitUs = $timeout['wait_us'];
        $timeoutRecord = $blockedRecord;
        $timeoutRecord['event'] = 'lock_timeout';
        $timeoutRecord['blocked_event'] = $blockedEvent;
        $timeoutRecord['lock_wait_us'] = $waitUs;
        $timeoutRecord['lock_timeout_us'] = self::LOCK_WAIT_TIMEOUT_US;
        $json = ABJ404_Solution_Utf8SafeRecord::encode($timeoutRecord, 'AJAX checkpoint lock-timeout record', JSON_UNESCAPED_SLASHES);
        if ($json === '') {
            self::reportFailure('AJAX checkpoint lock-timeout JSON encoding failed.');
            return;
        }
        self::appendTimeoutPair($path, $timeout['line'] . $json . "\n");
    }

    /** Open the live file again once if rotation won the first attempt. */
    private static function appendTimeoutPair(string $path, string $line): void {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $opened = ABJ404_Solution_HostFilesystemCall::fopen($path, 'a+b');
            $handle = $opened['result'];
            if ($handle === false) {
                self::reportFailure('AJAX checkpoint lock-timeout journal could not be opened: ' . $path
                    . ($opened['warning'] !== null ? ' (' . $opened['warning'] . ')' : ''));
                return;
            }
            try {
                $lock = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
                    static function () use ($handle) { return flock($handle, LOCK_EX | LOCK_NB); }
                );
                if (!$lock['result']) {
                    if ($lock['warning'] === null) {
                        continue;
                    }
                    self::reportFailure('AJAX checkpoint lock-timeout journal could not be locked: '
                        . $path . ' (' . $lock['warning'] . ')');
                    return;
                }
                $identity = ABJ404_Solution_DiagnosticSinkIdentity::inspect($handle, $path);
                if (!$identity['still_names_path']) {
                    continue;
                }
                self::writeTimeoutPair($handle, $path, $line, $identity['bytes']);
                return;
            } finally {
                $closed = ABJ404_Solution_HostFilesystemCall::fclose($handle);
                if (!$closed['result'] && $closed['warning'] !== null) {
                    self::reportFailure('AJAX checkpoint lock-timeout journal could not be closed: ' . $path
                        . ' (' . $closed['warning'] . ')');
                }
            }
        }
        self::reportFailure('AJAX checkpoint lock-timeout journal changed or was busy during both attempts: ' . $path);
    }

    /** @param resource $handle */
    private static function writeTimeoutPair($handle, string $path, string $line, ?int $size): void {
        if ($size === null) {
            self::reportFailure('AJAX checkpoint lock-timeout journal size could not be read: ' . $path);
            return;
        }
        $bytes = strlen($line);
        if ($size + $bytes > self::MAX_CHECKPOINT_BYTES) {
            self::reportFailure('AJAX checkpoint lock-timeout pair exceeds the remaining journal capacity: ' . $path);
            return;
        }
        // One O_APPEND write keeps the original checkpoint and timeout adjacent.
        $written = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
            static function () use ($handle, $line) { return fwrite($handle, $line); }
        );
        $flushed = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
            static function () use ($handle) { return fflush($handle); }
        );
        if ($written['result'] !== $bytes || !$flushed['result']) {
            $warning = $written['warning'] ?? $flushed['warning'];
            self::reportFailure('AJAX checkpoint lock-timeout record could not be appended: ' . $path
                . ($warning !== null ? ' (' . $warning . ')' : ''));
        }
    }

    /**
     * @param array{status: string, reason: string, request_id: string, event: string, started_ns: int} $state
     * @return array<string, mixed>
     */
    private static function result(array $state): array {
        $result = array(
            'status' => $state['status'],
            'request_id' => $state['request_id'],
            'event' => $state['event'],
            'elapsed_us' => self::elapsedMicroseconds($state['started_ns']),
        );
        if ($state['reason'] !== '') {
            $result['reason'] = $state['reason'];
        }
        return $result;
    }

    /**
     * A monotonic nanosecond counter, or 0 when the host has none.
     *
     * This measures the writer's OWN cost, so the reading has to be monotonic:
     * a wall clock can step backwards under NTP and would report a write that
     * took a full second as instantaneous. hrtime() has been core since PHP
     * 7.3 and this plugin requires 7.4, so the only way it is missing is an
     * explicit `disable_functions`. On such a host the honest answer is that
     * the writer's cost is unmeasurable -- both readings return 0, so
     * elapsedMicroseconds() reports 0 -- rather than a number fabricated from
     * a different, non-monotonic time source. Keeping this class free of the
     * clock service is deliberate: it is the last writer standing when the
     * rest of the diagnostic stack is what is broken.
     */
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
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_CheckpointJournalWriter::class);
}
