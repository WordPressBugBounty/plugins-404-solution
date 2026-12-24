<?php
/** Shared opt-in sending, explicit sends and durable queue draining. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AdoptResult;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron\CronEventSource;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\DeclaredName;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Outbox as OutboxContract;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Receipt;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\UserActRequired;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\UserInitiated;

/**
 * One sending job per plugin, using the same delivery flow for every entry point.
 *
 * @phpstan-import-type SendingStore from SendingSection
 */
final class Outbox implements OutboxContract, Job, CronEventSource
{
    private SendingSection $config;
    private Clock $clock;
    private OutboxQueue $queue;
    private OutboxAdoption $adoption;
    private ReportRenderer $renderer;
    private Delivery $delivery;
    private OutboxDrain $drainer;

    /** Build the job without registering hooks or performing I/O. */
    public function __construct(SendingSection $config, RuntimeConfig $runtime, Clock $clock)
    {
        $this->config = $config;
        $this->clock = $clock;
        $home = new HomeBinding($config->currentHome);
        $consent = new ConsentGate($runtime);
        $this->queue = new OutboxQueue($config, $consent, $home, $clock);
        $this->adoption = new OutboxAdoption($consent);
        $this->renderer = new ReportRenderer($config);
        $this->delivery = new Delivery($config, $clock, $consent, $home);
        $this->drainer = new OutboxDrain($config, $clock, $home, $this->queue, $this->delivery);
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
        DeclaredName::subscribe($this->config->subscribeDrain, [$this->config->cronHook], fn () => $this->drain(), 'sending.subscribeDrain');
    }

    /** @internal Run the existing nonblocking drain for newly queued work. */
    public function drainOnShutdown(): void
    {
        $this->drainer->run(false);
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
            'first' => null, 'wanted' => null, 'lock' => null, 'consume' => 'before', 'on' => 'admin', 'write' => $this->config->writeDrain,
            'pending' => fn (): bool => $this->drainer->hasPending(),
            // Delivery already claims each record before sending, on both the cron and recovery paths.
            'slice' => function (float $deadline): array {
                $result = $this->drainer->run(true, $deadline);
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
            $this->drainer->arm($this->clock->now() + 1);
        }
    }

    /** Drain due reports with a bounded window for acknowledged attempts. */
    public function drain(): void
    {
        $this->drainer->run(true);
    }

    /** @return array{projected: array, json: string} The projection and exact unsigned JSON bytes. */
    public function preview(Report $report): array
    {
        return $this->renderer->preview($report);
    }

    /** Persist proof of this explicit submission before attempting delivery. */
    public function sendNow(Report $report, UserInitiated $act, bool $deferAttempt = false): Receipt
    {
        $spec = $this->store($report->kind, true);
        /** @var array $record Explicit submissions do not use the automatic quota. */
        $record = $this->queue->put($spec, $report, true);
        if ($deferAttempt) {
            $this->drainer->defer($report->kind, $report->id);
        }
        $this->drainer->arm($this->clock->now() + 1);
        $attempts = DeliveryRecord::attempts($record);
        if (($record['state'] ?? '') === 'sent') {
            return new Receipt($report->id, 'sent', $attempts);
        }
        if ($deferAttempt || !$this->drainer->ready($spec['store']->read(), $record, $this->clock->now())) {
            return new Receipt($report->id, 'queued', $attempts);
        }
        $result = $this->delivery->attempt($spec, $record, true);
        return self::receipt($report->id, $attempts, $result);
    }

    /** Import decoded legacy records without making an HTTP request. */
    public function adopt(string $kind, iterable $legacyRecords): AdoptResult
    {
        $result = $this->adoption->adopt($this->store($kind), $legacyRecords);
        if ($result->imported > 0) {
            $this->drainer->arm($this->clock->now() + 1);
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
        $this->adoption->release($this->store($store), $id);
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
}
