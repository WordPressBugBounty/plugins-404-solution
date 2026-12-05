<?php
/** Runtime boundary for time and site-local date formatting. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

/** Time source used by runtime jobs. */
interface Clock
{
    /** Return current epoch seconds. */
    public function now(): int;

    /** Return the configured named zone or numeric UTC offset. */
    public function timezoneString(): string;

    /** Format epoch seconds in the site timezone. */
    public function format(int $ts, string $format): string;
}
