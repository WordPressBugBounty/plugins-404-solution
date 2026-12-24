<?php
/** Drain the due records of every store within a time window, and keep one cron wake armed for what remains. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/**
 * @internal
 * @phpstan-import-type SendingStore from SendingSection
 */
final class OutboxDrain
{
    private const CRON_REARM_SECONDS = 60;
    private const DRAIN_SECONDS = 15;
    private const SHUTDOWN_SECONDS = 5;

    private SendingSection $config;
    private Clock $clock;
    private HomeBinding $home;
    private OutboxQueue $queue;
    private Delivery $delivery;
    private Cron $cron;

    /** @var array<string, array<string, true>> Items deferred past this request's shutdown, keyed by store and id. */
    private array $deferred = [];

    /** Build the drain without registering hooks or performing I/O. */
    public function __construct(SendingSection $config, Clock $clock, HomeBinding $home, OutboxQueue $queue, Delivery $delivery)
    {
        $this->config = $config;
        $this->clock = $clock;
        $this->home = $home;
        $this->queue = $queue;
        $this->delivery = $delivery;
        $this->cron = new Cron($config->cronHook, $config->writeDrain);
    }

    /** Leave this record to a later request: the shutdown drain of this request must not attempt it. */
    public function defer(string $kind, string $id): void
    {
        $this->deferred[$kind][$id] = true;
    }

    /** Make sure a drain event is scheduled, logging a failure instead of failing the caller. */
    public function arm(int $when): void
    {
        try {
            $this->cron->ensure($when);
        } catch (Throwable $cause) {
            Diagnostic::write(self::failure('SENDING_CRON_FAILED', 'cronHook', $cause));
        }
    }

    /** Whether the stored record is pending, due and owned by this site. */
    public function ready(array $option, array $record, int $now): bool
    {
        return DeliveryRecord::isPending($record) && DeliveryRecord::dueAt($record, $now) <= $now && $this->home->allows($option, $record);
    }

    /** Whether any store holds a record this site would still deliver. */
    public function hasPending(): bool
    {
        foreach ($this->config->stores as $spec) {
            if ($this->nextDue($spec['store']->read()) !== null) {
                return true;
            }
        }
        return false;
    }

    /** @return array{wake: ?int, progressed: bool} */
    public function run(bool $blocking, ?float $recoveryDeadline = null): array
    {
        $deadline = $recoveryDeadline ?? $this->clock->now() + ($blocking ? self::DRAIN_SECONDS : self::SHUTDOWN_SECONDS);
        $shutdownAttempted = false;
        $progressed = false;
        $wake = null;
        foreach ($this->config->stores as $key => $spec) {
            try {
                $deferred = $blocking ? [] : ($this->deferred[$key] ?? []);
                $next = $this->drainStore($spec, $deadline, $recoveryDeadline !== null, $blocking, $shutdownAttempted, $progressed, $deferred);
            } catch (Throwable $cause) {
                Diagnostic::write(self::failure('SENDING_DRAIN_FAILED', 'stores.' . $key, $cause));
                $next = $this->clock->now() + self::CRON_REARM_SECONDS;
            }
            if ($next !== null) {
                $wake = min($wake ?? $next, $next);
            }
        }
        if ($wake !== null) {
            $now = $this->clock->now();
            // A near-term event also covers new work queued during a long backoff.
            $this->arm(max($now + 1, min($wake, $now + self::CRON_REARM_SECONDS)));
        }
        return ['wake' => $wake, 'progressed' => $progressed];
    }

    /**
     * @param SendingStore $spec
     * @param array<string, true> $deferred
     */
    private function drainStore(
        array $spec,
        float $deadline,
        bool $strictDeadline,
        bool $blocking,
        bool &$shutdownAttempted,
        bool &$progressed,
        array $deferred
    ): ?int {
        $option = $this->queue->drainable($spec);
        $touched = false;
        foreach ($option['items'] as $record) {
            if (!is_array($record)) {
                $touched = true;
                DeliveryClaims::dropInvalid($spec, $record, new PackageError(
                    'SENDING_RECORD_INVALID', 'sending.record', 'The stored report is not an array.', 'Check the legacy outbox data.'
                ));
                continue;
            }
            $now = $this->clock->now();
            $id = $record['request_id'] ?? null;
            if (($strictDeadline ? microtime(true) : $now) >= $deadline || $shutdownAttempted || (!$blocking && DeliveryRecord::attempts($record) > 0)
                || (is_string($id) && isset($deferred[$id]))
                || !$this->ready($option, $record, $now)
            ) {
                continue;
            }
            $touched = true;
            $shutdownAttempted = !$blocking;
            $this->delivery->attempt($spec, $record, $blocking, $deadline, $strictDeadline);
        }
        $stored = $touched ? $spec['store']->read() : $option;
        $progressed = $progressed || $stored['items'] !== $option['items'];
        return $this->nextDue($stored);
    }

    private function nextDue(array $option): ?int
    {
        $next = null;
        $now = $this->clock->now();
        foreach ($option['items'] as $record) {
            if (is_array($record) && DeliveryRecord::isPending($record) && $this->home->allows($option, $record)) {
                $due = DeliveryRecord::dueAt($record, $now);
                $next = min($next ?? $due, $due);
            }
        }
        return $next;
    }

    private static function failure(string $code, string $key, Throwable $cause): PackageError
    {
        return new PackageError(
            $code,
            'sending.' . $key,
            'The outbox could not finish a background operation.',
            'Check the outbox diagnostic cause and current WordPress setup.',
            $cause
        );
    }
}
