<?php
/** Outcome counts for a legacy outbox import. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

/** Count every record by its import outcome. */
final class AdoptResult
{
    /** Records added to the configured store. */
    public int $imported = 0;
    /** Records already present by request ID, or already transferred by an earlier adopt() call. */
    public int $skipped_duplicate = 0;
    /** Automatic records excluded by the consent gate. */
    public int $dropped_no_consent = 0;
    /** Records rejected by the legacy codec. */
    public int $rejected = 0;
    /** @var array<string, int> Rejected records grouped by machine-readable reason. */
    public array $rejection_codes = [];

    /** Count a rejected record while retaining the code without its contents. */
    public function reject(string $code): void
    {
        $this->rejected++;
        $this->rejection_codes[$code] = ($this->rejection_codes[$code] ?? 0) + 1;
    }
}
