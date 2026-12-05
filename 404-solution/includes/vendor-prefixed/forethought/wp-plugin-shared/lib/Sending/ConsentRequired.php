<?php
/** Typed refusal of automatic transmission without the site's opt-in. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** Identify a missing automatic-send opt-in. */
final class ConsentRequired extends PackageError
{
    /** Carry the stable code and the affected report kind. */
    public function __construct(string $kind)
    {
        parent::__construct(
            'CONSENT_REQUIRED',
            'sending.' . $kind,
            'Automatic report delivery requires consent.',
            'Enable automatic reporting in the plugin settings before queuing a report.'
        );
    }
}
