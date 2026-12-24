<?php
/** Import legacy records into a store while keeping their replay identifiers. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AdoptResult;
use Throwable;

/**
 * @internal
 * @phpstan-import-type SendingStore from SendingSection
 */
final class OutboxAdoption
{
    private ConsentGate $consent;

    /** Share the consent policy with the rest of the outbox. */
    public function __construct(ConsentGate $consent)
    {
        $this->consent = $consent;
    }

    /**
     * Import codec records while retaining their replay identifiers.
     *
     * Each imported or already-known ID is held in the store's receipts in the same option write,
     * so a resumed import after delivery still reports skipped_duplicate.
     *
     * @param SendingStore $spec
     */
    public function adopt(array $spec, iterable $records): AdoptResult
    {
        $result = new AdoptResult();
        foreach ($records as $record) {
            try {
                $report = OutboxQueue::decode($spec, $record);
                $allowed = ConsentGate::hasUserAct($record, $spec['codec']) || $this->consent->allowsAutomatic();
            } catch (Throwable $cause) {
                $code = (string) $cause->getCode();
                $result->reject($code === '0' || $code === '' ? 'SENDING_RECORD_REJECTED' : $code);
                continue;
            }
            $outcome = $spec['store']->mutate(static function (array &$option) use ($spec, $report, $record, $allowed): string {
                if (DeliveryRecord::find($option['items'], $report->id) !== null || ReceiptLedger::find($option, $report->id) !== null) {
                    ReceiptLedger::hold($option, $report->id, $spec['maxItems']);
                    return 'skipped_duplicate';
                }
                if (!$allowed) {
                    return 'dropped_no_consent';
                }
                if (count($option['items']) >= $spec['maxItems']) {
                    return 'SENDING_OUTBOX_FULL';
                }
                unset($record['first_unconfirmed']);
                HomeBinding::initialize($option, $record);
                $option['items'][] = $record;
                ReceiptLedger::hold($option, $report->id, $spec['maxItems']);
                return 'imported';
            });
            if ($outcome === 'SENDING_OUTBOX_FULL') {
                $result->reject($outcome);
            } else {
                $result->{$outcome}++;
            }
        }
        return $result;
    }

    /** @param SendingStore $spec Drop the adoption hold for one ID. */
    public function release(array $spec, string $id): void
    {
        $spec['store']->mutate(static function (array &$option) use ($spec, $id): void {
            ReceiptLedger::release($option, $id, $spec['maxItems']);
        });
    }
}
