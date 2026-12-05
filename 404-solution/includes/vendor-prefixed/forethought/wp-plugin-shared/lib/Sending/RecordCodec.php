<?php
/** Translate between the common report and a plugin's durable record. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;

/** Preserve the plugin's stored schema and attest explicit legacy submissions. */
interface RecordCodec
{
    /** Encode the report and its shared delivery bookkeeping using the existing record keys. */
    public function encode(Report $report, array $delivery): array;

    /**
     * Decode stored fields without changing their replay ID. In variant stores
     * set context['stream'] to the configured variant. Reject invalid records
     * with a typed error carrying a stable code.
     */
    public function decode(array $record): Report;

    /** Return true only if this stored record proves an explicit user act. */
    public function isUserInitiated(array $record): bool;
}
