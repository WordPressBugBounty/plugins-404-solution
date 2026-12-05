<?php
/** Link Rot Repair's capped retry sequence for transient report failures. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

/** Repeat the daily interval once the final rung is reached. */
final class RetryLadder
{
    private const DELAYS = [30, 60, 120, 240, 900, 1800, 3600, 7200, 14400, 43200, 86400];

    /** Return the backoff in seconds after the given number of attempts. */
    public static function delay(int $attempts): int
    {
        return self::DELAYS[min(max(1, $attempts), count(self::DELAYS)) - 1];
    }
}
