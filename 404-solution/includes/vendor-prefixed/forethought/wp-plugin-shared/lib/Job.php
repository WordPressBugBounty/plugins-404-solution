<?php
/** Internal registration contract for runtime jobs. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

/** @internal */
interface Job
{
    /** Register the job's hooks at boot. */
    public function register(): void;
}
