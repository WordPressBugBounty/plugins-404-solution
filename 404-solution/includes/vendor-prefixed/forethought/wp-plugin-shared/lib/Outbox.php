<?php
/** Report delivery and legacy adoption contract. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

/** Access automatic delivery and explicitly user-initiated delivery. */
interface Outbox
{
    /** Queue a report for consent-gated delivery. */
    public function enqueue(Report $report): void;

    /** Attempt any queued reports that are due. */
    public function drain(): void;

    /** Describe the payload for a report without sending it. */
    public function preview(Report $report): array;

    /** Submit with proof of a user act, optionally deferring past the automatic request shutdown. */
    public function sendNow(Report $report, UserInitiated $act, bool $deferAttempt = false): Receipt;

    /**
     * Import legacy records without sending them.
     *
     * Each imported or already-known record is held as transferred until releaseAdopted(), so a
     * resumed import reports it as skipped_duplicate even after the outbox delivered it.
     */
    public function adopt(string $kind, iterable $legacyRecords): AdoptResult;

    /**
     * What the configured store knows about one request ID: queued, sent or failed, or null when
     * nothing is known (not admitted yet, removed without a final result, or the result aged out).
     */
    public function status(string $store, string $id): ?Receipt;

    /** Forget the adoption hold for an ID once the caller deleted its legacy source. */
    public function releaseAdopted(string $store, string $id): void;
}
