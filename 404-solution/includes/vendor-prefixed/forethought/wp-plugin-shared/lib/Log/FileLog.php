<?php
/** The shared local JSON-lines job, ported from Link Rot Repair's LogFile. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ErrorException;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Cursor;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\LogWriteResult;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RandomUuid;
use Throwable;

/**
 * Coordinate the file and fallback sinks without taking ownership of plugin settings.
 *
 * @phpstan-import-type Snapshot from LogReader
 */
final class FileLog implements Log, Job
{
    private const MAX_ACTIVE_ATTEMPTS = 3;
    /** Pauses between append-lock attempts when a ring is configured; about one second in total. */
    private const APPEND_LOCK_WAITS_MICROS = [1000, 2000, 4000, 8000, 16000, 32000, 64000, 128000, 256000, 500000];

    private static ?string $requestId = null;
    /** Whether this process holds the active file's append lock for a write or read snapshot. */
    private static bool $holdingAppendLock = false;

    private LogSection $section;
    private Clock $clock;
    private Redactor $redactor;
    private Rotation $rotation;
    private LogReader $reader;
    private ?DbFallbackRing $fallback;

    /** Construct a lazy job. No filesystem or WordPress calls run here. */
    public function __construct(LogSection $section, Clock $clock)
    {
        $this->section = $section;
        $this->clock = $clock;
        $this->redactor = $section->redactor();
        $this->rotation = new Rotation($section);
        $this->reader = new LogReader($section);
        $option = $section->fallbackOption();
        $this->fallback = $option === null ? null : new DbFallbackRing($option['name'], $option['versionKey']);
    }

    /** The log job uses no WordPress hooks. */
    public function register(): void
    {
    }

    /** Write one bounded, redacted line, moving to the next sink if the file refuses it. */
    public function write(string $level, string $event, array $context = []): LogWriteResult
    {
        if (!in_array($level, LogEntry::LEVELS, true) || $event === '') {
            throw new PackageError(
                'LOG_INVALID_EVENT',
                'log.write',
                'A log event needs a recognized level and a message.',
                'Supply a lowercase log level and non-empty event.'
            );
        }
        try {
            $line = $this->encodeBoundedLine($this->lineFields($level, $event, $context));
        } catch (Throwable $cause) {
            self::diagnose('encode', $cause);
            return new LogWriteResult(LogWriteResult::REFUSED);
        }

        $path = $this->path();
        if ($path !== null && !self::$holdingAppendLock) {
            try {
                LogGuard::ensure(dirname($path));
                $this->writeToFile($path, $line);
                return new LogWriteResult(LogWriteResult::FILE);
            } catch (Throwable $cause) {
                self::diagnose('append', $cause);
            }
        }
        return $this->buffer($line);
    }

    /** Yield at most the requested count across archives, active file and fallback. */
    public function tail(int $n): iterable
    {
        if ($n > 0) {
            yield from $this->read(fn (array $snapshot): iterable => $this->reader->tail($snapshot, $n), false);
        }
    }

    /** Resume after the specified physical line of the active file, then read the fallback. */
    public function entries(Cursor $from): iterable
    {
        yield from $this->read(fn (array $snapshot): iterable => $this->reader->entries($snapshot, $from), true);
    }

    /** @param callable(Snapshot): iterable $view */
    private function read(callable $view, bool $requiresActivePrefix): iterable
    {
        // A nested read cannot wait for its own drain or safely observe it halfway through.
        if ($this->fallback !== null && self::$holdingAppendLock) {
            return;
        }
        $path = $this->path();
        for ($attempt = 0; $attempt < self::MAX_ACTIVE_ATTEMPTS; $attempt++) {
            $handle = LogReader::open($path);
            // The ring's physical positions depend on the readable file prefix.
            if ($handle === false && $requiresActivePrefix && $this->fallback !== null) {
                return;
            }
            try {
                if (!is_resource($handle)) {
                    $stat = null;
                    $pending = $this->pending($path);
                    // A writer can create the first file and drain before the ring read completes.
                    if ($handle === null && $this->fallback !== null && $path !== null && LogReader::isFile($path)) {
                        continue;
                    }
                } else {
                    $captured = $this->captureActive($path, $handle);
                    if ($captured === null) {
                        continue;
                    }
                    [$stat, $pending] = $captured;
                }
                yield from $view([
                    'path' => $path, 'handle' => $handle ?: null, 'stat' => $stat, 'pending' => self::pendingRecords($pending),
                ]);
                return;
            } catch (PackageError $error) {
                Diagnostic::write($error);
                return;
            } finally {
                if (is_resource($handle)) {
                    LogFilesystem::close($handle);
                }
            }
        }
        Diagnostic::write(LogReader::readFailure('active_changed'));
    }

    /**
     * Capture the byte boundary and ring while no drain can change the active file.
     *
     * @param resource $handle
     * @return array{array, ?array}|null Null if rotation moved this inode before the snapshot.
     */
    private function captureActive(string $path, $handle): ?array
    {
        $lock = $this->fallback !== null;
        if ($lock) {
            $failure = $this->lockActive($handle, LOCK_SH, $warning);
            if ($failure !== null) {
                $error = LogReader::readFailure($failure, $warning);
                throw $error;
            }
            self::$holdingAppendLock = true;
        }
        try {
            $stat = LogFilesystem::capture(static fn () => fstat($handle), $warning);
            if ($stat === false) {
                $error = LogReader::readFailure('size', $warning);
                throw $error;
            }
            if (!LogReader::matchesActive($path, $stat, $warning)) {
                if ($warning !== null) {
                    Diagnostic::write(LogReader::readFailure('stat', $warning));
                }
                return null;
            }
            return [$stat, $this->pending($path)];
        } finally {
            if ($lock) {
                try {
                    if (!LogFilesystem::capture(static fn (): bool => flock($handle, LOCK_UN), $warning)) {
                        $error = LogReader::readFailure('unlock', $warning);
                        throw $error;
                    }
                } finally {
                    self::$holdingAppendLock = false;
                }
            }
        }
    }

    private function lineFields(string $level, string $event, array $context): array
    {
        try {
            $event = $this->redactor->redact($event);
            $context = $this->redactor->context($context);
        } catch (Throwable $cause) {
            self::diagnose('redact', $cause);
            $event = 'log.redact_failed';
            $context = [];
        }
        if (self::$requestId === null) {
            self::$requestId = str_replace('-', '', RandomUuid::generate());
        }
        return [
            'ts' => gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()),
            'level' => $level,
            'event' => $event,
            'request_id' => self::$requestId,
            'context' => $context,
        ];
    }

    /** Encode the redacted record within the rotation budget, including its newline. */
    private function encodeBoundedLine(array $fields): string
    {
        $limit = $this->section->maxBytes() - 1;
        $line = LogEntry::encode($fields);
        if (strlen($line) <= $limit) {
            return $line;
        }

        $event = $fields['event'];
        $fields['event'] = '';
        $line = LogEntry::encode($fields);
        $available = $limit - strlen($line);
        if ($available < 0) {
            throw new PackageError(
                'LOG_RECORD_TOO_LARGE',
                'log.encode',
                'The log record fields exceed the byte limit even with an empty event.',
                'Reduce the log context or increase the configured rotation size.'
            );
        }

        $quoted = json_encode($event, LogEntry::JSON_FLAGS | JSON_THROW_ON_ERROR);
        $end = min($available + 1, strlen($quoted) - 1);
        // Keep the opening quote and back up by at most five bytes to a complete escape or character.
        do {
            $fields['event'] = json_decode(substr($quoted, 0, $end) . '"');
            $end--;
        } while ($fields['event'] === null);
        return LogEntry::encode($fields);
    }

    private function writeToFile(string $path, string $line): void
    {
        $incomingBytes = strlen($line) + 1; // Include the JSON line terminator.
        if ($this->rotation->isDue($path, $incomingBytes)) {
            $locked = $this->rotation->withLock($path, function () use ($path, $line, $incomingBytes): void {
                $this->rotation->rotateIfDue($path, $incomingBytes);
                $this->append($path, $line);
            });
            if ($locked) {
                return;
            }
        }
        $this->append($path, $line);
    }

    /** Append one line, draining older fallback lines ahead of it under the same inode lock. */
    private function append(string $path, string $line): void
    {
        $warning = null;
        for ($attempt = 0; $attempt < self::MAX_ACTIVE_ATTEMPTS; $attempt++) {
            $handle = LogFilesystem::capture(static fn () => fopen($path, 'a+b'), $warning);
            if ($handle === false) {
                $error = self::appendFailure('open', $warning);
                throw $error;
            }
            try {
                $failure = $this->lockActive($handle, LOCK_EX, $warning);
                if ($failure !== null) {
                    $error = self::appendFailure($failure, $warning);
                    throw $error;
                }
                // Set for as long as this process holds the lock, so a nested write from any call below skips the file.
                self::$holdingAppendLock = true;
                try {
                    $opened = LogFilesystem::capture(static fn () => fstat($handle), $warning);
                    if ($opened === false) {
                        $error = self::appendFailure('size', $warning);
                        throw $error;
                    }
                    // A rotator may have acquired this inode between open and flock.
                    if (!LogReader::matchesActive($path, $opened, $warning)) {
                        continue;
                    }
                    $pending = $this->pending($path);
                    $lines = self::pendingRecords($pending);
                    $lines[] = $line;
                    self::writePayload($handle, implode("\n", $lines) . "\n", $opened['size']);
                    if (($pending['lines'] ?? []) !== []) {
                        // The lines are in the file now; a reader that still sees them in the ring must skip them.
                        (new DrainRecord($path))->record($pending);
                        $this->acknowledge($pending);
                    }
                    return;
                } finally {
                    self::$holdingAppendLock = false;
                }
            } finally {
                LogFilesystem::close($handle);
            }
        }
        $error = self::appendFailure('active_changed', $warning);
        throw $error;
    }

    /**
     * Take the active file's append lock. With a ring the wait is bounded: the holder may be
     * waiting on a ring row that this request's own open transaction has locked.
     *
     * @param resource $handle
     * @return string|null The failed lock operation, or null on success.
     */
    private function lockActive($handle, int $mode, ?ErrorException &$warning): ?string
    {
        if ($this->fallback === null) {
            // No database work runs under the lock without a ring, so a plain wait cannot form a cycle.
            return LogFilesystem::capture(static fn (): bool => flock($handle, $mode), $warning) ? null : 'lock';
        }
        foreach ([0, ...self::APPEND_LOCK_WAITS_MICROS] as $micros) {
            if ($micros > 0) {
                usleep($micros);
            }
            $wouldBlock = 0;
            $locked = LogFilesystem::capture(
                static function () use ($handle, $mode, &$wouldBlock): bool {
                    return flock($handle, $mode | LOCK_NB, $wouldBlock);
                },
                $warning
            );
            if ($locked) {
                return null;
            }
            if (!$wouldBlock) {
                return 'lock';
            }
        }
        return 'lock_wait';
    }

    /** @param resource $handle The current active inode, locked for this append. */
    private static function writePayload($handle, string $payload, int $length): void
    {
        if ($length > 0) {
            // A legacy file may end in an incomplete write without a newline.
            $last = LogFilesystem::capture(
                static fn () => fseek($handle, $length - 1) === 0 ? fread($handle, 1) : false,
                $warning
            );
            if ($last === false || $last === '') {
                $error = self::appendFailure('line_boundary', $warning);
                throw $error;
            }
            if ($last !== "\n") {
                $payload = "\n" . $payload;
            }
        }
        $written = LogFilesystem::capture(static fn () => fwrite($handle, $payload), $warning);
        if ($written === strlen($payload)) {
            return;
        }
        if (is_int($written) && $written > 0
            && !LogFilesystem::capture(static fn (): bool => ftruncate($handle, $length), $rollbackWarning)) {
            $error = self::appendFailure('rollback', $rollbackWarning ?? $warning);
            throw $error;
        }
        $error = self::appendFailure('write', $warning);
        throw $error;
    }

    private function path(): ?string
    {
        try {
            return $this->section->path();
        } catch (PackageError $error) {
            Diagnostic::write($error);
            return null;
        }
    }

    /** The ring's current row, marked with how many of its front lines the log file at $path already holds. */
    private function pending(?string $path): ?array
    {
        try {
            $snapshot = $this->fallback === null ? null : $this->fallback->snapshot();
            if ($snapshot !== null && $path !== null) {
                $snapshot['skip'] = (new DrainRecord($path))->skipFor($snapshot);
            }
            return $snapshot;
        } catch (Throwable $cause) {
            self::diagnose('fallback_read', $cause);
            return null;
        }
    }

    /** @return list<string> Pending records, less those already in the file, as they will appear in the active file. */
    private static function pendingRecords(?array $pending): array
    {
        $lines = array_slice($pending['lines'] ?? [], $pending['skip'] ?? 0);
        if ($lines === [] || $pending['versionKey'] !== 'v') {
            return $lines;
        }

        // An existing 404 sent cursor already counts this summary as a physical line.
        $summary = '[' . count($lines)
            . ' line(s) kept in the database while the log file was unwritable; '
            . $pending['dropped'] . ' older dropped]';
        return array_merge([$summary], $lines);
    }

    private function acknowledge(array $pending): void
    {
        try {
            $this->fallback->acknowledge($pending);
        } catch (Throwable $cause) {
            self::diagnose('fallback_acknowledge', $cause);
        }
    }

    private function buffer(string $line): LogWriteResult
    {
        if ($this->fallback !== null) {
            try {
                $this->fallback->append($line);
                return new LogWriteResult(LogWriteResult::FALLBACK);
            } catch (Throwable $cause) {
                self::diagnose('fallback_write', $cause);
            }
        }

        // Both durable sinks refused the write. Try the final sink with the already-redacted line.
        PhpRuntime::writeErrorLog('[wp-plugin-shared] ' . $line);
        return new LogWriteResult(LogWriteResult::REFUSED);
    }

    private static function appendFailure(string $operation, ?ErrorException $warning): PackageError
    {
        return new PackageError(
            'LOG_APPEND_FAILED',
            \esc_html('log.file.' . $operation),
            'The local log line could not be stored.',
            'Check the permissions and free space for the log directory.',
            $warning
        );
    }

    private static function diagnose(string $operation, Throwable $cause): void
    {
        Diagnostic::write($cause instanceof PackageError ? $cause : new PackageError(
            'LOG_OPERATION_FAILED',
            'log.' . $operation,
            'A log operation failed.',
            'Check the log diagnostics and configuration.',
            $cause
        ));
    }
}
