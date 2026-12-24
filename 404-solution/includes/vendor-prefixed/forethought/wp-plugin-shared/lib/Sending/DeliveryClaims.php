<?php
/** Own the claim an attempt holds on one stored row, from taking it to settling or dropping the row. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RandomUuid;
use Throwable;

/**
 * @internal
 * @phpstan-import-type SendingStore from SendingSection
 */
final class DeliveryClaims
{
    public const CLAIM_SECONDS = 60;
    public const CONSENT_REVOKED = 'consent_revoked';
    private const CLAIM_CHANGED = 'claim_changed';

    private SendingSection $config;
    private Clock $clock;
    private ConsentGate $consent;
    private HomeBinding $home;

    /** Share one claim policy across every attempt. */
    public function __construct(SendingSection $config, Clock $clock, ConsentGate $consent, HomeBinding $home)
    {
        $this->config = $config;
        $this->clock = $clock;
        $this->consent = $consent;
        $this->home = $home;
    }

    /** The row as this attempt will hold it: counted, hashed, marked with a fresh claim and due when the claim lapses. */
    public function claim(array $record, string $digest, bool $blocking): array
    {
        $prior = DeliveryRecord::attempts($record);
        if ($prior === 0) {
            if ($blocking) {
                unset($record['first_unconfirmed']);
            } else {
                $record['first_unconfirmed'] = true;
            }
        }
        $record['state'] = 'queued';
        $record['attempts'] = min($prior, PHP_INT_MAX - 1) + 1;
        $record['payload_hash'] = $digest;
        $record['delivery_claim'] = str_replace('-', '', RandomUuid::generate());
        $duration = max(self::CLAIM_SECONDS, $this->config->timeoutSeconds + 2);
        $record['next_attempt_at'] = gmdate('Y-m-d\TH:i:s\Z', $this->clock->now() + $duration);
        return $record;
    }

    /** Whether the claim still stands and sending is still allowed; if not, put the row back as it was. */
    public function admit(SingleOptionStore $store, array $previous, array $claim, bool $explicit): bool
    {
        $rejection = $this->rejection($store, $claim, $explicit);
        if ($rejection === null) {
            return true;
        }
        $this->release($store, $previous, $claim, $rejection);
        return false;
    }

    /** The reason the claim may no longer be used, or null while it stands and sending is allowed. */
    public function rejection(SingleOptionStore $store, array $claim, bool $explicit): ?string
    {
        $current = $store->read();
        if (!in_array($claim, $current['items'], true) || !$this->home->allows($current, $claim)) {
            return self::CLAIM_CHANGED;
        }
        return $this->consent->permits($explicit) ? null : self::CONSENT_REVOKED;
    }

    /** Give up a claim: a revoked consent removes the row, anything else restores `$previous`. */
    public function release(SingleOptionStore $store, array $previous, array $claim, ?string $rejection): void
    {
        self::replace($store, $claim, $rejection === self::CONSENT_REVOKED ? null : $previous);
    }

    /** The POST timeout the claim and the caller's deadline leave, possibly below one second. */
    public function timeout(array $claim, ?float $deadline, bool $strictDeadline): int
    {
        $now = $this->clock->now();
        $budget = $deadline === null ? PHP_INT_MAX : (int) floor($deadline - ($strictDeadline ? microtime(true) : $this->clock->now()));
        return min($this->config->timeoutSeconds, DeliveryRecord::dueAt($claim, $now) - $now - 1, $budget);
    }

    /**
     * Swap one stored row for another, or remove it when `$after` is null. False when the row is gone or changed.
     *
     * @param mixed $before
     */
    public static function replace(SingleOptionStore $store, $before, ?array $after): bool
    {
        return $store->mutate(static function (array &$option) use ($before, $after): bool {
            $index = array_search($before, $option['items'], true);
            if ($index === false) {
                return false;
            }
            if ($after === null) {
                unset($option['items'][$index]);
            } else {
                $option['items'][$index] = $after;
            }
            return true;
        });
    }

    /**
     * Remove the settled row and record its final result in one option write.
     *
     * The result is recorded even when the row is already gone, because the server answered;
     * a success also removes any row re-admitted with the same ID while the attempt was in flight.
     *
     * @param SendingStore $spec
     */
    public static function finish(array $spec, array $claim, AttemptResult $result, bool $explicit): void
    {
        $id = (string) $claim['request_id'];
        $status = $result->outcome === AttemptResult::SUCCESS ? ReceiptLedger::SENT : ReceiptLedger::FAILED;
        $spec['store']->mutate(static function (array &$option) use ($spec, $claim, $id, $status, $result, $explicit): void {
            foreach ($option['items'] as $index => $item) {
                if ($item === $claim || ($status === ReceiptLedger::SENT && is_array($item) && ($item['request_id'] ?? null) === $id)) {
                    unset($option['items'][$index]);
                }
            }
            ReceiptLedger::settle($option, $id, $status, $result->attempt, $explicit, $spec['maxItems']);
        });
    }

    /**
     * Log invalid data safely and drop only the observed record, recording a failed result for its ID.
     *
     * @param SendingStore $spec
     * @param mixed $record
     */
    public static function dropInvalid(array $spec, $record, Throwable $cause): void
    {
        Diagnostic::write(AttemptFailure::error('SENDING_RECORD_INVALID', 'record', 'A queued record cannot be delivered.', $cause));
        $id = is_array($record) ? ($record['request_id'] ?? null) : null;
        $spec['store']->mutate(static function (array &$option) use ($spec, $record, $id): void {
            $index = array_search($record, $option['items'], true);
            if ($index === false) {
                return;
            }
            unset($option['items'][$index]);
            if (is_string($id)) {
                ReceiptLedger::settle($option, $id, ReceiptLedger::FAILED, DeliveryRecord::attempts($record), false, $spec['maxItems']);
            }
        });
    }
}
