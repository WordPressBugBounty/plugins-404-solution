<?php
/** Plugin contract for a pure signature and body transform. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

/** Build request data using credentials the plugin has already loaded. */
interface RequestSignerInterface
{
    /**
     * Sign one JSON body, or return null when the route is unavailable so the
     * record stays pending without a delivery attempt. Perform no I/O. Preserve
     * the body's bytes or apply a deterministic reversible encoding such as gzip.
     */
    public function sign(string $kind, string $body): ?SignedRequest;
}
