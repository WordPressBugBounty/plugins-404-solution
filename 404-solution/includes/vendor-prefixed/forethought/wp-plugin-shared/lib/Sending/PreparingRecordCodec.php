<?php
/** A store codec that finishes a stored record on its first drain. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

/**
 * A store codec that finishes a stored record on its first drain.
 *
 * prepare() runs outside any option write on every attempt of such a store, and
 * the record it returns is frozen in the claim of the attempt that wins. It must:
 * - return the same array when the record is already prepared, so a frozen
 *   record, whatever its attempt count, is never collected again;
 * - change only the report fields of the record, never the package fields
 *   (request_id, state, attempts, timestamps, home binding, user act, payload_hash,
 *   delivery_claim);
 * - have no durable effect (no option, transient, mail or HTTP), because a losing
 *   concurrent drain discards its result;
 * - degrade instead of throwing when a collector fails; a throw drops the record
 *   through the existing SENDING_RECORD_INVALID path.
 *
 * It extends RecordCodec on purpose: the codec already owns how this store's records
 * are written and read, so the prepared record is written in the codec's own shape and
 * read back by its own decode().
 */
interface PreparingRecordCodec extends RecordCodec
{
    /**
     * Return the record finished for sending, or the same array when it is already finished.
     *
     * @param array<string, mixed> $record The stored record as observed.
     * @return array<string, mixed>
     */
    public function prepare(array $record): array;
}
