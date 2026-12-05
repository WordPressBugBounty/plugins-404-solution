<?php
/** Plugin contract for the report's existing wire fields. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;

/** Render a report from its stored data, preserving order and values on replay. */
interface PayloadProjectorInterface
{
    /** Return the wire fields in their existing JSON order. */
    public function project(Report $report): array;
}
