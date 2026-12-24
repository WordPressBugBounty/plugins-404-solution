<?php
/** Enumerate the sites of this install and run an operation inside one site's context. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;

/** @internal */
final class SiteWalker
{
    private const PAGE = 100;

    private Runner $runner;

    public function __construct(Runner $runner)
    {
        $this->runner = $runner;
    }

    /** @return iterable<int> Site IDs across all networks, or only the current site. */
    public function siteIds(bool $networkWide): iterable
    {
        if (!$networkWide || !\is_multisite()) {
            yield (int) \get_current_blog_id();
            return;
        }
        $offset = 0;
        do {
            $ids = $this->runner->call('sites.list', static fn () => \get_sites([
                'number' => self::PAGE, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC',
                'network_id' => null, 'fields' => 'ids',
            ]));
            foreach ($ids as $id) {
                yield (int) $id;
            }
            $offset += count($ids);
        } while (count($ids) === self::PAGE);
    }

    /** The site and the network it belongs to, refusing a site whose network cannot be read. */
    public function context(int $id): SiteContext
    {
        if (!\is_multisite()) {
            return new SiteContext($id, 0);
        }
        $site = $this->runner->call('sites.network', static fn () => \get_site($id));
        $network = (int) ($site->site_id ?? 0);
        if ($network < 1) {
            throw UninstallFailure::of('UNINSTALL_STEP_FAILED', 'sites.network');
        }
        return new SiteContext($id, $network);
    }

    /** @return mixed */
    public function onSite(int $id, callable $operation)
    {
        $original = (int) \get_current_blog_id();
        if ($id === $original) {
            return $operation();
        }
        try {
            if (!\switch_to_blog($id)) {
                throw UninstallFailure::of('UNINSTALL_STEP_FAILED', 'sites.switch');
            }
            return $operation();
        } finally {
            if ((int) \get_current_blog_id() !== $original) {
                \restore_current_blog();
            }
        }
    }
}
