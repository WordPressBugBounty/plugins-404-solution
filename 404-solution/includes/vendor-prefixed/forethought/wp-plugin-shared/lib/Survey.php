<?php
/** Deactivation survey job contract. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

/** Register the owning plugin's deactivation survey. */
interface Survey
{
    /** Register the survey hooks. */
    public function register(): void;
}
