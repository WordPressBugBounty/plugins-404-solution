<?php
/** Shared opt-in sending, explicit sends and durable queue draining. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\AdoptResult;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Outbox as OutboxContract;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Receipt;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\UserActRequired;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\UserInitiated;
use Throwable;

/**
 * One sending job per plugin, using the same delivery flow for every entry point.
 *
 * @phpstan-import-type SendingStore from SendingSection
 */
final class Outbox implements OutboxContract, Job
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

    /** Build the job without registering hooks or performing I/O. */
    public function __construct(SendingSection $config, RuntimeConfig $runtime, Clock $clock)
    {
        $this->config = $config;
        $this->clock = $clock;
        $this->home = new HomeBinding($config->currentHome);
        $consent = new ConsentGate($runtime);
        $this->queue = new OutboxQueue($config, $consent, $this->home, $clock);
        $this->delivery = new Delivery($config, $clock, $consent, $this->home);
        $this->cron = new Cron($config->cronHook);
    }

    /** @internal Serialize token registration across requests with the runtime's locks job; see Delivery. */
    public function serializeRegistrationWith(Locks $locks): void
    {
        $this->delivery->serializeRegistrationWith($locks);
    }

    /** Register bounded shutdown delivery and the blocking cron drain. */
    public function register(): void
    {
        \add_action('shutdown', [$this, 'drainOnShutdown'], PHP_INT_MAX, 0);
        \add_action($this->config->cronHook, fn () => $this->drain(), 10, 0);
    }

    /** @internal Run the existing nonblocking drain for newly queued work. */
    public function drainOnShutdown(): void
    {
        $this->drainPending(false);
    }

    /** @internal Avoid re-creating the wake cleared by deactivation in this request. */
    public function stopShutdownDrain(): void
    {
        \remove_action('shutdown', [$this, 'drainOnShutdown'], PHP_INT_MAX);
    }

    /** @internal Derive the recovery declaration from the configured wake and durable queue. */
    public function cronEvent(): array
    {
        return [
            'hook' => $this->config->cronHook, 'kind' => 'single', 'args' => [], 'schedule' => null,
            'first' => null, 'wanted' => null, 'lock' => null, 'consume' => 'before', 'on' => 'admin',
            'pending' => fn (): bool => $this->hasPending(),
            // Delivery already claims each record before sending, on both the cron and recovery paths.
            'slice' => function (float $deadline): array {
                $result = $this->drainPending(true, $deadline);
                return ['complete' => $result['wake'] === null, 'progressed' => $result['progressed']];
            },
        ];
    }

    /** Persist an automatic report only with a current opt-in. */
    public function enqueue(Report $report): void
    {
        $spec = $this->store($report->kind, true);
        if (!in_array($report->kind, [Report::KIND_ERROR, Report::KIND_USAGE], true)) {
            throw new UserActRequired(
                'USER_ACT_REQUIRED',
                \esc_html('sending.' . $report->kind),
                'This report requires an explicit user act.',
                'Verify the user action and call sendNow.'
            );
        }
        if ($this->queue->put($spec, $report, false) !== null) {
            $this->arm($this->clock->now() + 1);
        }
    }

    /** Drain due reports with a bounded window for acknowledged attempts. */
    public function drain(): void
    {
        $this->drainPending(true);
    }

    /** @return array{projected: array, json: string} The projection and exact unsigned JSON bytes. */
    public function preview(Report $report): array
    {
        return $this->delivery->preview($report);
    }

    /** Persist proof of this explicit submission before attempting delivery. */
    public function sendNow(Report $report, UserInitiated $act, bool $deferAttempt = false): Receipt
    {
        $spec = $this->store($report->kind, true);
        /** @var array $record Explicit submissions do not use the automatic quota. */
        $record = $this->queue->put($spec, $report, true);
        if ($deferAttempt) {
            $this->deferred[$report->kind][$report->id] = true;
        }
        $this->arm($this->clock->now() + 1);
        $attempts = Delivery::attempts($record);
        if (($record['state'] ?? '') === 'sent') {
            return new Receipt($report->id, 'sent', $attempts);
        }
        if ($deferAttempt || !$this->ready($spec['store']->read(), $record, $this->clock->now())) {
            return new Receipt($report->id, 'queued', $attempts);
        }
        $result = $this->delivery->attempt($spec, $record, true);
        return self::receipt($report->id, $attempts, $result);
    }

    /** Import decoded legacy records without making an HTTP request. */
    public function adopt(string $kind, iterable $legacyRecords): AdoptResult
    {
        $result = $this->queue->adopt($this->store($kind), $legacyRecords);
        if ($result->imported > 0) {
            $this->arm($this->clock->now() + 1);
        }
        return $result;
    }

    /** Report the stored delivery state of one request ID without an HTTP request. */
    public function status(string $store, string $id): ?Receipt
    {
        return $this->queue->status($this->store($store), $id);
    }

    /** Release the adoption hold after the caller deleted its legacy source. */
    public function releaseAdopted(string $store, string $id): void
    {
        $this->queue->releaseAdopted($this->store($store), $id);
    }

    /** @return SendingStore */
    private function store(string $key, bool $forIntake = false): array
    {
        $spec = $this->config->stores[$key] ?? null;
        if ($spec === null || ($forIntake && $spec['drainOnly'])) {
            throw new KindNotConfigured(\esc_html($key));
        }
        return $spec;
    }

    /** @return array{wake: ?int, progressed: bool} */
    private function drainPending(bool $blocking, ?float $recoveryDeadline = null): array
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
                Delivery::dropInvalid($spec, $record, new PackageError(
                    'SENDING_RECORD_INVALID', 'sending.record', 'The stored report is not an array.', 'Check the legacy outbox data.'
                ));
                continue;
            }
            $now = $this->clock->now();
            $id = $record['request_id'] ?? null;
            if (($strictDeadline ? microtime(true) : $now) >= $deadline || $shutdownAttempted || (!$blocking && Delivery::attempts($record) > 0)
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

    private function ready(array $option, array $record, int $now): bool
    {
        return Delivery::isPending($record) && Delivery::dueAt($record, $now) <= $now && $this->home->allows($option, $record);
    }

    private function nextDue(array $option): ?int
    {
        $next = null;
        $now = $this->clock->now();
        foreach ($option['items'] as $record) {
            if (is_array($record) && Delivery::isPending($record) && $this->home->allows($option, $record)) {
                $due = Delivery::dueAt($record, $now);
                $next = min($next ?? $due, $due);
            }
        }
        return $next;
    }

    private function hasPending(): bool
    {
        foreach ($this->config->stores as $spec) {
            if ($this->nextDue($spec['store']->read()) !== null) {
                return true;
            }
        }
        return false;
    }

    private function arm(int $when): void
    {
        try {
            $this->cron->ensure($when);
        } catch (Throwable $cause) {
            Diagnostic::write(self::failure('SENDING_CRON_FAILED', 'cronHook', $cause));
        }
    }

    private static function receipt(string $id, int $attempts, ?AttemptResult $result): Receipt
    {
        if ($result === null) {
            return new Receipt($id, 'queued', $attempts);
        }
        $status = [
            AttemptResult::SUCCESS => 'sent',
            AttemptResult::RETRYABLE => 'queued',
            AttemptResult::PERMANENT => 'failed',
        ];
        return new Receipt($id, $status[$result->outcome], $result->attempt, $result);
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
