<?php
/** Build and publish one redacted report through the shared runtime jobs. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture\Boot\BootGuard;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\Redactor;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Outbox;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use Throwable;

/** Normalize diagnostic values once before they reach the configured sinks. */
final class ReportBuilder
{
    private const LOG_TAIL = 50;
    private const FRAME_LIMIT = 50;
    private const FRAME_FIELDS = ['file' => true, 'line' => true, 'class' => true, 'type' => true, 'function' => true];

    private RuntimeConfig $runtime;
    private Log $log;
    private Outbox $outbox;
    private Clock $clock;
    private Redactor $redactor;
    private bool $includeMessage;

    /** Use the runtime's configured redaction, capture message and delivery settings. */
    public function __construct(RuntimeConfig $runtime, Log $log, Outbox $outbox, Clock $clock, bool $includeMessage)
    {
        $this->runtime = $runtime;
        $this->log = $log;
        $this->outbox = $outbox;
        $this->clock = $clock;
        $this->redactor = new Redactor(
            $runtime->section('log')['redactor']['redactIps'] ?? true,
            Redactor::DIAGNOSTIC,
            [],
            true
        );
        $this->includeMessage = $includeMessage;
    }

    /**
     * Log a captured error locally. When delivery is enabled, hand it to the consumer or enqueue with standing consent.
     *
     * @param array{code:string, message:string, file:?string, line:?int, trace:array, level:string, context:array} $event
     * @param callable(string, Throwable): void $diagnose
     * @param (callable(Report): void)|null $consumer
     */
    public function publish(array $event, callable $diagnose, ?callable $consumer = null, bool $send = true): void
    {
        $fields = $this->fields($event);
        try {
            $this->log->write($fields['level'], $fields['code'], [
                'message' => $fields['message'], 'file' => $fields['file'], 'line' => $fields['line'],
                'fingerprint' => $fields['fingerprint'], 'frames' => $fields['frames'],
            ] + $fields['context']);
        } catch (Throwable $cause) {
            $diagnose('CAPTURE_LOG_WRITE_FAILED', $cause);
        }

        if (!$send) {
            return;
        }
        $consent = $this->runtime->consent();
        if (!$consent && $consumer === null) {
            return;
        }
        $excerpt = [];
        if ($consent) {
            try {
                $excerpt = $this->logExcerpt();
            } catch (Throwable $cause) {
                $diagnose('CAPTURE_LOG_TAIL_FAILED', $cause);
            }
        }
        try {
            $report = Report::create($fields + ['logExcerpt' => $excerpt]);
            if ($consumer === null) {
                $this->outbox->enqueue($report);
            } else {
                $consumer($report);
            }
        } catch (Throwable $cause) {
            $diagnose($consumer === null ? 'CAPTURE_OUTBOX_FAILED' : 'CAPTURE_REPORT_FAILED', $cause);
        }
    }

    private function fields(array $event): array
    {
        $message = $this->includeMessage ? $this->redactor->redact($event['message']) : $event['code'];
        $file = $event['file'] === null ? null : $this->redactor->redact($event['file']);
        return [
            'kind' => Report::KIND_ERROR,
            'fingerprint' => hash('sha256', implode("\0", [$event['code'], $file, $event['line'], $message])),
            'occurredAt' => $this->clock->now(),
            'count' => 1,
            'code' => $event['code'],
            'message' => $message,
            'file' => $file,
            'line' => $event['line'],
            'frames' => $this->frames($event['trace']),
            'level' => $event['level'],
            'context' => $this->redactor->context($event['context']),
        ];
    }

    private function frames(array $trace): array
    {
        $frames = [];
        foreach (array_slice($trace, 0, self::FRAME_LIMIT) as $frame) {
            $frame = array_intersect_key($frame, self::FRAME_FIELDS);
            if (isset($frame['file'])) {
                $path = $frame['file'];
                $frame['file'] = BootGuard::relativeFile($path, $this->runtime->scopePaths())
                    ?? basename(str_replace('\\', '/', $path));
            }
            $frames[] = $frame;
        }
        return $this->redactor->context($frames);
    }

    private function logExcerpt(): array
    {
        $entries = [];
        foreach ($this->log->tail(self::LOG_TAIL) as $entry) {
            $fields = [
                'ts' => $entry->ts, 'level' => $entry->level, 'event' => $entry->event,
                'request_id' => $entry->requestId, 'context' => $entry->context, 'legacy' => $entry->legacy,
            ];
            if ($entry->legacy) {
                $fields['raw'] = $entry->raw;
            }
            $entries[] = $this->redactor->context($fields);
        }
        return $entries;
    }
}
