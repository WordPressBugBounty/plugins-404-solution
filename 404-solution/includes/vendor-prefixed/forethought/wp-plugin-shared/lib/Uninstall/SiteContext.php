<?php
/** The site and network IDs supplied to uninstall callbacks. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

final class SiteContext
{
    public int $siteId;
    public int $networkId;

    /** @internal WordPress network IDs are positive, with zero reserved for single site. */
    public function __construct(int $siteId, int $networkId)
    {
        $this->siteId = $siteId;
        $this->networkId = $networkId;
    }
}
