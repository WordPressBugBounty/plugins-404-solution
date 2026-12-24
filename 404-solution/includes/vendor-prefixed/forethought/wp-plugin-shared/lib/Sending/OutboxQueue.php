<?php
/** Admission and grouping of new outbox records, and the stored state of a request ID. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Receipt;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;
use Throwable;

/**
 * @internal
 * @phpstan-import-type SendingStore from SendingSection
 */
final class OutboxQueue
{
    private SendingSection $config;
    private ConsentGate $consent;
    private HomeBinding $home;
    private Clock $clock;

    /** Share the admission rules across all configured option stores. */
    public function __construct(SendingSection $config, ConsentGate $consent, HomeBinding $home, Clock $clock)
    {
        $this->config = $config;
        $this->consent = $consent;
        $this->home = $home;
        $this->clock = $clock;
    }

    /** @param SendingStore $spec @return array|null The persisted item, or null at the automatic quota. */
    public function put(array $spec, Report $report, bool $userInitiated): ?array
    {
        if (!$userInitiated && !$this->consent->allowsAutomatic()) {
            throw new ConsentRequired(\esc_html($report->kind));
        }
        $now = $this->clock->now();
        $home = $this->home->current();
        $record = $this->encode($spec['codec'], $report, $userInitiated, $now, $home);
        if (!$userInitiated && !$this->consent->allowsAutomatic()) {
            throw new ConsentRequired(\esc_html($report->kind));
        }
        [$stored, $evicted] = $spec['store']->mutate(function (array &$option) use ($spec, $report, $record, $userInitiated, $now, $home): array {
            $existing = DeliveryRecord::find($option['items'], $report->id);
            if ($existing !== null) {
                if ($userInitiated && !ConsentGate::hasUserAct($existing, $spec['codec'])) {
                    throw DeliveryRecord::error('SENDING_REQUEST_ID_IN_USE', 'The request ID already belongs to an automatic report.');
                }
                return [$existing, 0];
            }
            $delivered = ReceiptLedger::find($option, $report->id);
            if (($delivered['status'] ?? null) === ReceiptLedger::SENT) {
                if ($userInitiated && !isset($delivered['explicit'])) {
                    throw DeliveryRecord::error('SENDING_REQUEST_ID_IN_USE', 'The request ID already belongs to an automatic report.');
                }
                // A delivered ID is not admitted again; callers see the delivered state.
                return [['request_id' => $report->id, 'state' => 'sent', 'attempts' => $delivered['attempts']], 0];
            }
            if (!$userInitiated && $this->config->groupBy === 'fingerprint') {
                $merged = $this->merge($option, $spec, $report, $now, $home);
                if ($merged !== null) {
                    return [$merged, 0];
                }
            }
            if (!$userInitiated && !$this->reserveQuota($option, $report->fingerprint, $now)) {
                return [null, 0];
            }
            $evicted = $this->makeRoom($option['items'], $spec['maxItems'], $now);
            HomeBinding::initialize($option, $record);
            $option['items'][] = $record;
            return [$record, $evicted];
        });
        if ($evicted > 0) {
            Diagnostic::write(DeliveryRecord::error('SENDING_OUTBOX_EVICTED', 'The outbox evicted older records at its configured capacity.'));
        }
        return $stored;
    }

    /**
     * The stored delivery state of one request ID, read once: a row first, then its receipt.
     *
     * @param SendingStore $spec
     */
    public function status(array $spec, string $id): ?Receipt
    {
        $option = $spec['store']->read();
        $row = DeliveryRecord::find($option['items'], $id);
        if ($row !== null && ($row['state'] ?? '') === 'sent') {
            return new Receipt($id, 'sent', DeliveryRecord::attempts($row));
        }
        if ($row !== null && DeliveryRecord::isPending($row)) {
            // A row owned by another site (a cloned copy) is never delivered from this one.
            return new Receipt($id, $this->home->allows($option, $row) ? 'queued' : 'failed', DeliveryRecord::attempts($row));
        }
        $entry = ReceiptLedger::find($option, $id);
        return isset($entry['status']) ? new Receipt($id, $entry['status'], $entry['attempts']) : null;
    }

    /** @param SendingStore $spec Remove automatic items when off and return the current list. */
    public function drainable(array $spec): array
    {
        if ($this->consent->allowsAutomatic()) {
            return $spec['store']->read();
        }
        [$option, $errors] = $spec['store']->mutate(static function (array &$option) use ($spec): array {
            $errors = [];
            foreach ($option['items'] as $index => $record) {
                try {
                    if (is_array($record) && (($record['state'] ?? '') === 'sent' || ConsentGate::hasUserAct($record, $spec['codec']))) {
                        continue;
                    }
                } catch (Throwable $cause) {
                    $errors[] = DeliveryRecord::error('SENDING_USER_ACT_UNVERIFIED', 'The codec could not attest the stored user act.', $cause);
                }
                unset($option['items'][$index]);
            }
            return [$option, $errors];
        });
        foreach ($errors as $error) {
            Diagnostic::write($error);
        }
        return $option;
    }

    /**
     * A decoded record must retain the request ID and the configured stream.
     *
     * @param SendingStore $spec
     * @param mixed $record
     */
    public static function decode(array $spec, $record): Report
    {
        if (!is_array($record)) {
            throw DeliveryRecord::error('SENDING_RECORD_INVALID', 'The stored record must be an array.');
        }
        $report = $spec['codec']->decode($record);
        if (($record['request_id'] ?? null) !== $report->id || $report->kind !== $spec['kind']
            || ($spec['variant'] !== null && ($report->context['stream'] ?? null) !== $spec['variant'])
        ) {
            throw DeliveryRecord::error('SENDING_RECORD_IDENTITY_INVALID', 'The codec changed the request ID, kind or stream.');
        }
        return $report;
    }

    private function encode(RecordCodec $codec, Report $report, bool $userInitiated, int $now, string $home): array
    {
        $delivery = [
            'request_id' => $report->id, 'state' => 'queued', 'attempts' => 0,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z', $now), 'next_attempt_at' => null,
        ];
        if ($userInitiated) {
            $delivery[ConsentGate::USER_ACT] = true;
        }
        $record = $codec->encode($report, $delivery);
        unset($record['payload_hash'], $record['delivery_claim'], $record[ConsentGate::USER_ACT]);
        return HomeBinding::stamp(array_replace($record, $delivery), $home);
    }

    private function merge(array &$option, array $spec, Report $incoming, int $now, string $home): ?array
    {
        foreach ($option['items'] as $index => $record) {
            if (!is_array($record) || ($record['state'] ?? 'queued') !== 'queued'
                || DeliveryRecord::attempts($record) !== 0 || isset($record['payload_hash']) || isset($record['delivery_claim'])
                || !$this->home->allows($option, $record, $home)
            ) {
                continue;
            }
            if (ConsentGate::hasUserAct($record, $spec['codec'])) {
                continue;
            }
            $report = self::decode($spec, $record);
            if ($report->fingerprint === $incoming->fingerprint) {
                $option['items'][$index] = self::mergeOccurrence($record, $spec['codec'], $report, $incoming, $now);
                return $option['items'][$index];
            }
        }
        return null;
    }

    private static function mergeOccurrence(array $record, RecordCodec $codec, Report $report, Report $incoming, int $now): array
    {
        $fields = $report->toArray();
        $count = $report->count + $incoming->count;
        $fields['count'] = is_int($count) ? $count : ($count > 0 ? PHP_INT_MAX : PHP_INT_MIN);
        $fields['context']['last_at'] = gmdate('Y-m-d\TH:i:s\Z', $now);
        $delivery = array_intersect_key($record, array_flip(['request_id', 'state', 'attempts', 'created_at', 'next_attempt_at']));
        $delivery['attempts'] = 0;
        $delivery['last_at'] = $fields['context']['last_at'];
        $encoded = $codec->encode(Report::create($fields), $delivery);
        unset($encoded['origin_home_url'], $encoded['owner_home_url'], $encoded[ConsentGate::USER_ACT]);
        unset($encoded['payload_hash'], $encoded['delivery_claim']);
        return array_replace($record, $encoded, $delivery);
    }

    private function reserveQuota(array &$option, string $fingerprint, int $now): bool
    {
        $limit = $this->config->perFingerprintPerDay;
        if ($limit === null) {
            return true;
        }
        $day = gmdate('Y-m-d', $now);
        $window = $option['fingerprint_daily'] ?? [];
        $counts = ($window['day'] ?? null) === $day && is_array($window['counts'] ?? null) ? $window['counts'] : [];
        $key = hash('sha256', $fingerprint);
        $count = is_int($counts[$key] ?? null) ? max(0, $counts[$key]) : 0;
        if ($count >= $limit) {
            return false;
        }
        $counts[$key] = $count + 1;
        $option['fingerprint_daily'] = ['day' => $day, 'counts' => $counts];
        return true;
    }

    private function makeRoom(array &$items, int $limit, int $now): int
    {
        $removed = 0;
        while (count($items) >= $limit) {
            $oldest = null;
            foreach ($items as $index => $item) {
                if (!is_array($item) || ($item['state'] ?? '') === 'sent') {
                    $oldest = $index;
                    break;
                }
                if ($oldest === null && (!isset($item['delivery_claim']) || DeliveryRecord::dueAt($item, $now) <= $now)) {
                    $oldest = $index;
                }
            }
            if ($oldest === null) {
                throw DeliveryRecord::error('SENDING_OUTBOX_FULL', 'Every record in the full outbox has an active claim.');
            }
            unset($items[$oldest]);
            $removed++;
        }
        return $removed;
    }
}
