<?php
/** Standalone uninstall entry and WordPress lifecycle integration. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use Throwable;

final class Uninstall
{
    private const PAGE = 100;

    private UninstallSection $config;
    private UninstallStore $store;
    private SiteEraser $eraser;

    /** @internal Bind only the checked database boundary. Uninstall must never boot runtime jobs. */
    public function __construct(UninstallSection $config)
    {
        $this->config = $config;
        // Reporting and recovery sinks are deliberately absent during erasure: they can write state being removed.
        $this->store = new UninstallStore(new Runner($config->database), $config->tablePrefix);
        $this->eraser = new SiteEraser($config, $this->store);
    }

    /** Run from uninstall.php after OtherCopies and the plugin autoloader. */
    public static function run(array $config): UninstallReport
    {
        $report = new UninstallReport();
        $buffer = ob_get_level();
        try {
            ob_start();
            try {
                $inventory = new UninstallSection(RuntimeConfig::fromArray($config));
                $inventory->checkIdentity();
            } catch (Throwable $cause) {
                $code = $cause->getCode() === 'CONFIG_CONFLICT' ? 'CONFIG_CONFLICT' : 'UNINSTALL_CONFIG_INVALID';
                $report->recordFailure(self::failure($code, 'config', $cause));
                return $report;
            }
            (new self($inventory))->erase($report);
        } catch (Throwable $cause) {
            $report->recordFailure(self::failure('UNINSTALL_DELETE_FAILED', 'uninstall', $cause));
        } finally {
            self::discardOutput($buffer, $report);
        }
        return $report;
    }

    private static function discardOutput(int $floor, UninstallReport $report): void
    {
        for ($level = ob_get_level(); $level > $floor; $level = ob_get_level()) {
            try {
                if (!@ob_end_clean()) {
                    $report->recordFailure(self::failure('UNINSTALL_STEP_FAILED', 'output'));
                    return;
                }
            } catch (Throwable $cause) {
                // A callback handler can throw while PHP removes its buffer. Continue to our own buffer if it did.
                $report->recordFailure(self::failure('UNINSTALL_STEP_FAILED', 'output', $cause));
            }
            if (ob_get_level() >= $level) {
                return;
            }
        }
    }

    /** @internal Only normal runtime boot installs the site-deletion filter. */
    public function register(): void
    {
        \add_filter('wpmu_drop_tables', [$this, 'dropSiteTables'], 10, 2);
    }

    /** @internal Return the original core list if the plugin's table inventory cannot be resolved. */
    public function dropSiteTables(array $tables, int $siteId): array
    {
        try {
            $owned = $this->store->tables($this->store->sitePrefix($siteId), $this->config->tables, true);
            return array_values(array_unique(array_merge($tables, array_values($owned))));
        } catch (Throwable $cause) {
            Diagnostic::write(self::failure('UNINSTALL_DELETE_FAILED', 'site.' . $siteId . '.drop_tables', $cause));
            return $tables;
        }
    }

    /** @internal Clear volatile state on the current site or every site in this install. */
    public function clearVolatile(bool $networkWide): void
    {
        try {
            foreach ($this->siteIds($networkWide) as $id) {
                try {
                    $this->onSite($id, fn () => $this->eraser->clearVolatile());
                } catch (Throwable $cause) {
                    Diagnostic::write(self::failure('UNINSTALL_DELETE_FAILED', "site.$id.volatile", $cause));
                }
            }
        } catch (Throwable $cause) {
            Diagnostic::write(self::failure('UNINSTALL_DELETE_FAILED', 'deactivation.sites', $cause));
        }
    }

    /** @internal Construct a diagnostic with only the operation key and cause type/code. */
    public static function failure(string $code, string $key, ?Throwable $cause = null): PackageError
    {
        if ($cause instanceof PackageError && $cause->key !== $key) {
            $key = strpos($cause->key, $key . '.') === 0 ? $cause->key : $key . '.' . $cause->key;
        }
        return new PackageError($code, $key, 'An uninstall operation failed.', 'Check the named operation before retrying uninstall.', $cause);
    }

    private function erase(UninstallReport $report): void
    {
        $multisite = \is_multisite();
        $sharedChoice = $multisite && $this->config->userMeta['keys'] !== [] && $this->config->userMeta['category'] !== 'always';
        $sharedMetaAllowed = true;
        $decisions = [];
        $live = [];
        foreach ($this->siteIds(true) as $id) {
            $live[$id] = true;
            $this->visit($id, $report, function (SiteContext $site) use ($report, $sharedChoice, &$decisions, &$sharedMetaAllowed): ?array {
                $decision = $this->eraser->prepare($site, $report);
                if (!$sharedChoice) {
                    return $this->eraser->erase($site, $decision, true);
                }
                $decisions[$site->siteId] = $decision;
                $sharedMetaAllowed = $sharedMetaAllowed && $this->eraser->permitsUserMeta($decision);
                return null;
            });
            if ($report->sites[$id]['failure'] !== null) {
                unset($decisions[$id]);
            }
        }
        // WordPress uses one usermeta table for all networks. A site that could not make a choice also vetoes erasure.
        $sharedMetaAllowed = $sharedMetaAllowed && count($decisions) === count($live);
        foreach ($decisions as $id => $decision) {
            $this->visit($id, $report, fn (SiteContext $site): array => $this->eraser->erase($site, $decision, $sharedMetaAllowed));
        }
        $this->eraseNetworks($report);
        if ($multisite) {
            $this->store->deleteTables($this->store->deletedSiteTables($this->config->tables, $live));
        }
    }

    private function visit(int $id, UninstallReport $report, callable $operation): void
    {
        $site = null;
        $result = ['erased' => [], 'kept' => [], 'failure' => null];
        try {
            $operationResult = $this->onSite($id, function () use ($id, $operation, &$site): ?array {
                $site = $this->context($id);
                return $operation($site);
            });
            $result = $operationResult ?? $result;
        } catch (Throwable $cause) {
            $code = $cause->getCode() === 'UNINSTALL_FILE_REFUSED' ? 'UNINSTALL_FILE_REFUSED' : 'UNINSTALL_DELETE_FAILED';
            $result['failure'] = $code;
            $report->recordFailure(self::failure($code, "site.$id", $cause));
        }
        $report->sites[$id] = ['networkId' => $site === null ? 0 : $site->networkId] + $result;
    }

    private function eraseNetworks(UninstallReport $report): void
    {
        if ($this->config->steps['network'] === [] && $this->config->network['names'] === []
            && $this->config->network['prefixes'] === [] && $this->config->network['last'] === []) {
            return;
        }
        $sites = [];
        $blocked = [];
        foreach ($report->sites as $id => $result) {
            $network = $result['networkId'];
            if ($network === 0 && \is_multisite()) {
                // A failed lookup could belong to any network. Leave all network data intact.
                return;
            }
            $sites[$network] = $sites[$network] ?? $id;
            if ($result['kept'] !== [] || $result['failure'] !== null) {
                $blocked[$network] = true;
            }
        }
        foreach ($sites as $network => $id) {
            if (isset($blocked[$network])) {
                $report->networks[$network] = 'kept';
                continue;
            }
            try {
                $site = new SiteContext($id, $network);
                $this->onSite($id, fn () => $this->eraser->network($site));
                $report->networks[$network] = 'erased';
            } catch (Throwable $cause) {
                $code = $cause->getCode() === 'UNINSTALL_STEP_FAILED' ? 'UNINSTALL_STEP_FAILED' : 'UNINSTALL_DELETE_FAILED';
                $report->recordFailure(self::failure($code, "network.$network", $cause));
                $report->networks[$network] = 'failed';
            }
        }
    }

    /** @return iterable<int> Site IDs across all networks, or only the current site. */
    private function siteIds(bool $networkWide): iterable
    {
        if (!$networkWide || !\is_multisite()) {
            yield (int) \get_current_blog_id();
            return;
        }
        $offset = 0;
        do {
            $ids = $this->store->call('sites.list', static fn () => \get_sites([
                'number' => self::PAGE, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC',
                'network_id' => null, 'fields' => 'ids',
            ]));
            foreach ($ids as $id) {
                yield (int) $id;
            }
            $offset += count($ids);
        } while (count($ids) === self::PAGE);
    }

    private function context(int $id): SiteContext
    {
        if (!\is_multisite()) {
            return new SiteContext($id, 0);
        }
        $site = $this->store->call('sites.network', static fn () => \get_site($id));
        $network = (int) ($site->site_id ?? 0);
        if ($network < 1) {
            throw self::failure('UNINSTALL_STEP_FAILED', 'sites.network');
        }
        return new SiteContext($id, $network);
    }

    /** @return mixed */
    private function onSite(int $id, callable $operation)
    {
        $original = (int) \get_current_blog_id();
        if ($id === $original) {
            return $operation();
        }
        try {
            if (!\switch_to_blog($id)) {
                throw self::failure('UNINSTALL_STEP_FAILED', 'sites.switch');
            }
            return $operation();
        } finally {
            if ((int) \get_current_blog_id() !== $original) {
                \restore_current_blog();
            }
        }
    }
}
