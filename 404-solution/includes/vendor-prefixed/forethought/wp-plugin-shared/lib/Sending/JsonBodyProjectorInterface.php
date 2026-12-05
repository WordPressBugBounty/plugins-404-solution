<?php
/** Plugin contract for a report whose stored data is already its exact JSON body. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;

/** Replay the stored wire bytes of a report. */
interface JsonBodyProjectorInterface
{
    /** Return the exact JSON request body, an object, sent byte for byte. */
    public function projectJson(Report $report): string;
}
