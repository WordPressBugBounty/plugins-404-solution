<?php
/** Disabled deactivation feedback for a plugin that omits the survey section. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Survey;

/** Install no deactivation survey. */
final class DisabledSurvey implements Survey, Job
{
    /** Register no hooks. */
    public function register(): void
    {
    }
}
