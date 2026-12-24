<?php
/** Prepare, claim and settle exactly one durable delivery attempt. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;
use Throwable;

/**
 * @internal
 * @phpstan-import-type SendingStore from SendingSection
 */
final class Delivery
{
    private SendingSection $config;
    private Clock $clock;
    private ConsentGate $consent;
    private Transport $transport;
    private ReportRenderer $renderer;
    private DeliveryClaims $claims;
    private ?BearerRegistration $registration = null;
    private ?BearerSequence $bearer = null;

    /** Share the same delivery flow across all dispatch contexts. */
    public function __construct(SendingSection $config, Clock $clock, ConsentGate $consent, HomeBinding $home)
    {
        $this->config = $config;
        $this->clock = $clock;
        $this->consent = $consent;
        $this->transport = new Transport($config->retryStatuses);
        $this->renderer = new ReportRenderer($config);
        $this->claims = new DeliveryClaims($config, $clock, $consent, $home);
        if ($config->bearer !== null) {
            $this->registration = new BearerRegistration($config->bearer, $config, $clock, $this->transport);
            $this->bearer = new BearerSequence($this->claims, $this->registration, $this->transport);
        }
    }

    /** Serialize token registration across requests with the runtime's locks job; see BearerRegistration. */
    public function serializeRegistrationWith(Locks $locks): void
    {
        if ($this->registration !== null) {
            $this->registration->serializeWith($locks);
        }
    }

    /** @param SendingStore $spec Attempt a candidate snapshot, returning null if no attempt is recorded. */
    public function attempt(array $spec, array $record, bool $blocking, ?float $deadline = null, bool $strictDeadline = false): ?AttemptResult
    {
        if (!$blocking && $this->bearer !== null) {
            return null;
        }
        $store = $spec['store'];
        $kind = $spec['kind'];
        try {
            $plan = $this->prepare($spec, $record);
        } catch (Throwable $cause) {
            DeliveryClaims::dropInvalid($spec, $record, $cause);
            return new AttemptResult(
                0,
                AttemptResult::PERMANENT,
                DeliveryRecord::attempts($record),
                (string) ($record['request_id'] ?? ''),
                '',
                'SENDING_RECORD_INVALID',
                AttemptFailure::causeCode($cause)
            );
        }
        if ($plan === null) {
            DeliveryClaims::replace($store, $record, null);
            return null;
        }
        $claim = $this->claims->claim($plan['base'], $plan['digest'], $blocking);
        if (!DeliveryClaims::replace($store, $record, $claim)) {
            return null;
        }
        $result = $this->submit($store, $record, $claim, $kind, $plan, $blocking, $deadline, $strictDeadline);
        if ($result !== null) {
            $prior = $claim['attempts'] - 1;
            $firstBlocking = $blocking && ($prior === 0 || ($prior === 1 && ($claim['first_unconfirmed'] ?? null) === true))
                ? $plan['report'] : null;
            $this->settle($spec, $claim, $result, $plan['explicit'], $firstBlocking);
        }
        return $result;
    }

    /**
     * Render the record that will be sent. A preparing codec finishes the stored record here, after the
     * consent decision and outside any option write, and the claim is built from that prepared record.
     *
     * @param SendingStore $spec
     * @return array{json: string, digest: string, explicit: bool, report: Report, base: array}|null
     */
    private function prepare(array $spec, array $record): ?array
    {
        $codec = $spec['codec'];
        $explicit = ConsentGate::hasUserAct($record, $codec);
        if (!$this->consent->permits($explicit)) {
            return null;
        }
        $base = $codec instanceof PreparingRecordCodec ? $codec->prepare($record) : $record;
        $report = OutboxQueue::decode($spec, $base);
        return $this->renderer->prepare($report, $record) + ['explicit' => $explicit, 'report' => $report, 'base' => $base];
    }

    private function submit(
        SingleOptionStore $store,
        array $previous,
        array $claim,
        string $kind,
        array $plan,
        bool $blocking,
        ?float $deadline,
        bool $strictDeadline
    ): ?AttemptResult {
        if (!$this->claims->admit($store, $previous, $claim, $plan['explicit'])) {
            return null;
        }
        $hooks = $this->config->attemptHooks;
        if ($hooks !== null) {
            self::observe(static fn () => $hooks->before($kind), 'before.' . $kind);
        }
        try {
            $request = $this->config->signer->sign($kind, $plan['json']);
        } catch (Throwable $cause) {
            return AttemptFailure::result($claim, 'SENDING_SIGNER_FAILED', $kind, $cause);
        }
        if ($request === null) {
            DeliveryClaims::replace($store, $claim, $previous);
            return null;
        }
        if ($this->bearer !== null) {
            return $this->bearer->submit($request, $store, $previous, $claim, $kind, $plan, $deadline, $strictDeadline);
        }
        $timeout = $this->claims->timeout($claim, $deadline, $strictDeadline);
        if ($timeout < 1) {
            // Keep the prepared report with its pre-claim delivery fields for the next drain.
            DeliveryClaims::replace($store, $claim, $plan['base']);
            return null;
        }
        if (!$this->claims->admit($store, $previous, $claim, $plan['explicit'])) {
            return null;
        }
        try {
            return $this->transport->attempt($request, $timeout, $claim['attempts'], $claim['request_id'], $blocking);
        } catch (Throwable $cause) {
            return AttemptFailure::result($claim, 'SENDING_TRANSPORT_FAILED', $kind, $cause);
        }
    }

    /** @param SendingStore $spec */
    private function settle(array $spec, array $claim, AttemptResult $result, bool $explicit, ?Report $firstBlocking): void
    {
        $kind = $spec['kind'];
        $hooks = $this->config->attemptHooks;
        if ($hooks !== null && $this->consent->permits($explicit)) {
            self::observe(static fn () => $hooks->after($kind, clone $result, $firstBlocking), 'after.' . $kind);
        }
        if ($result->outcome === AttemptResult::RETRYABLE) {
            $replacement = $claim;
            unset($replacement['delivery_claim']);
            $replacement['next_attempt_at'] = gmdate('Y-m-d\TH:i:s\Z', $this->clock->now() + RetryLadder::delay($result->attempt));
            DeliveryClaims::replace($spec['store'], $claim, $replacement);
        } else {
            DeliveryClaims::finish($spec, $claim, $result, $explicit);
        }
        if ($result->outcome === AttemptResult::PERMANENT) {
            Diagnostic::write(AttemptFailure::error('SENDING_HTTP_PERMANENT', $kind . '.http_' . $result->status, 'The server refused the report.'));
        } elseif ($result->status > 0 && $result->outcome === AttemptResult::RETRYABLE) {
            Diagnostic::write(AttemptFailure::error('SENDING_HTTP_RETRYABLE', $kind . '.http_' . $result->status, 'The server response deferred delivery.'));
        }
    }

    private static function observe(callable $hook, string $phase): void
    {
        try {
            $hook();
        } catch (Throwable $cause) {
            Diagnostic::write(AttemptFailure::error('attempt_hook_failed', $phase, 'An attempt observer threw.', $cause));
        }
    }
}
