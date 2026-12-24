<?php
/** The shared local JSON-lines job, ported from Link Rot Repair's LogFile. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cursor;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\LogWriteResult;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RandomUuid;
use Throwable;

/**
 * Coordinate the file and fallback sinks without taking ownership of plugin settings.
 *
 * It builds the redacted, bounded line. ActiveFileAppender writes it, FallbackSink holds what the file refuses, and
 * LogSnapshots captures the consistent view that LogReader streams.
 */
final class FileLog implements Log, Job
{
    private static ?string $requestId = null;

    private LogSection $section;
    private Clock $clock;
    private Redactor $redactor;
    private LogReader $reader;
    private FallbackSink $fallback;
    private ActiveFileAppender $appender;
    private LogSnapshots $snapshots;

    /** Construct a lazy job. No filesystem or WordPress calls run here. */
    public function __construct(LogSection $section, Clock $clock)
    {
        $this->section = $section;
        $this->clock = $clock;
        $this->redactor = $section->redactor();
        $this->reader = new LogReader($section);
        $this->fallback = new FallbackSink($section);
        $this->appender = new ActiveFileAppender($section, $this->fallback);
        $this->snapshots = new LogSnapshots($this->fallback);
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
            LogFailure::diagnose('encode', $cause);
            return new LogWriteResult(LogWriteResult::REFUSED);
        }

        $path = $this->path();
        if ($path !== null && !AppendLock::isHeld()) {
            try {
                LogGuard::ensure(dirname($path));
                $this->appender->write($path, $line);
                return new LogWriteResult(LogWriteResult::FILE);
            } catch (Throwable $cause) {
                LogFailure::diagnose('append', $cause);
            }
        }
        if ($this->fallback->store($line)) {
            return new LogWriteResult(LogWriteResult::FALLBACK);
        }

        // Both durable sinks refused the write. Try the final sink with the already-redacted line.
        PhpRuntime::writeErrorLog('[wp-plugin-shared] ' . $line);
        return new LogWriteResult(LogWriteResult::REFUSED);
    }

    /** Yield at most the requested count across archives, active file and fallback. */
    public function tail(int $n): iterable
    {
        if ($n > 0) {
            yield from $this->snapshots->view(
                fn (): ?string => $this->path(),
                fn (array $snapshot): iterable => $this->reader->tail($snapshot, $n),
                false
            );
        }
    }

    /** Resume after the specified physical line of the active file, then read the fallback. */
    public function entries(Cursor $from): iterable
    {
        yield from $this->snapshots->view(
            fn (): ?string => $this->path(),
            fn (array $snapshot): iterable => $this->reader->entries($snapshot, $from),
            true
        );
    }

    private function lineFields(string $level, string $event, array $context): array
    {
        try {
            $event = $this->redactor->redact($event);
            $context = $this->redactor->context($context);
        } catch (Throwable $cause) {
            LogFailure::diagnose('redact', $cause);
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
        $line = LineBudget::fit(LogEntry::encode($fields), $this->section->maxBytes() - 1);
        if ($line === null) {
            throw new PackageError(
                'LOG_RECORD_TOO_LARGE',
                'log.encode',
                'The log record exceeds the byte limit even without its event and context.',
                'Increase the configured rotation size.'
            );
        }
        return $line;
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
}
