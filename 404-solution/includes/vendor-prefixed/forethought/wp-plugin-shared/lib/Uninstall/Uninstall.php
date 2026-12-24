<?php
/** Standalone uninstall entry and WordPress lifecycle integration. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledCapture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledLog;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\DisabledLocks;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Runner as LocksRunner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use Throwable;

final class Uninstall
{
    private UninstallSection $config;
    private OwnedTables $tables;
    private SiteWalker $sites;
    private VolatileState $volatile;
    private SiteEraser $eraser;

    /** @internal Bind only the checked database boundary. Uninstall must never boot runtime jobs. */
    public function __construct(UninstallSection $config)
    {
        $this->config = $config;
        // Reporting and recovery sinks are deliberately absent during erasure: they can write state being removed.
        $runner = new Runner($config->database);
        $options = new StoredOptions($runner);
        $this->tables = new OwnedTables($runner, $config->tablePrefix);
        $this->sites = new SiteWalker($runner);
        $this->volatile = new VolatileState($config, new OwnedCron($runner), $options, $this->tables);
        // A step may need the plugin's own lock (a disconnect under the setup lock), and uninstall.php never boots the
        // runtime that normally owns it. The locks need only the database job; their diagnostics stay disabled like ours.
        $locks = $config->locks === null ? new DisabledLocks()
            : new LocksRunner($config->locks, $runner, new DisabledLog(), new DisabledCapture());
        $this->eraser = new SiteEraser($config, $runner, $options, $this->tables, new OwnedRecords($runner), $this->volatile, $locks);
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
                $report->recordFailure(UninstallFailure::of($code, 'config', $cause));
                return $report;
            }
            (new self($inventory))->erase($report);
        } catch (Throwable $cause) {
            $report->recordFailure(UninstallFailure::of('UNINSTALL_DELETE_FAILED', 'uninstall', $cause));
        } finally {
            // Close every buffer a step left open, then our own. The release rules read the close in this function.
            for ($level = ob_get_level(); $level > $buffer; $level = ob_get_level()) {
                try {
                    if (!@ob_end_clean()) {
                        $report->recordFailure(UninstallFailure::of('UNINSTALL_STEP_FAILED', 'output'));
                        break;
                    }
                } catch (Throwable $cause) {
                    // A callback handler can throw while PHP removes its buffer. Continue to our own buffer if it did.
                    $report->recordFailure(UninstallFailure::of('UNINSTALL_STEP_FAILED', 'output', $cause));
                }
                if (ob_get_level() >= $level) {
                    break;
                }
            }
        }
        return $report;
    }

    /** @internal The slug of the runtime configuration this inventory was built from. */
    public function slug(): string
    {
        return $this->config->slug;
    }

    /** @internal Called by SiteTableDrop for each deleted site. Return the original core list if the inventory cannot be resolved. */
    public function dropSiteTables(array $tables, int $siteId): array
    {
        try {
            $owned = $this->tables->tables($this->tables->sitePrefix($siteId), $this->config->tables, true);
            return array_values(array_unique(array_merge($tables, array_values($owned))));
        } catch (Throwable $cause) {
            Diagnostic::write(UninstallFailure::of('UNINSTALL_DELETE_FAILED', 'site.' . $siteId . '.drop_tables', $cause));
            return $tables;
        }
    }

    /** @internal Clear volatile state on the current site or every site in this install. */
    public function clearVolatile(bool $networkWide): void
    {
        try {
            foreach ($this->sites->siteIds($networkWide) as $id) {
                try {
                    $this->sites->onSite($id, fn () => $this->volatile->clear("site.$id.volatile", [Diagnostic::class, 'write']));
                } catch (Throwable $cause) {
                    Diagnostic::write(UninstallFailure::of('UNINSTALL_DELETE_FAILED', "site.$id.volatile", $cause));
                }
            }
        } catch (Throwable $cause) {
            Diagnostic::write(UninstallFailure::of('UNINSTALL_DELETE_FAILED', 'deactivation.sites', $cause));
        }
    }

    private function erase(UninstallReport $report): void
    {
        $multisite = \is_multisite();
        $sharedChoice = $multisite && $this->config->userMeta['keys'] !== [] && $this->config->userMeta['category'] !== 'always';
        $sharedMetaAllowed = true;
        $decisions = [];
        $live = [];
        foreach ($this->sites->siteIds(true) as $id) {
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
            $this->tables->deleteTables($this->tables->deletedSiteTables($this->config->tables, $live));
        }
    }

    private function visit(int $id, UninstallReport $report, callable $operation): void
    {
        $site = null;
        $result = ['erased' => [], 'kept' => [], 'failure' => null];
        try {
            $operationResult = $this->sites->onSite($id, function () use ($id, $operation, &$site): ?array {
                $site = $this->sites->context($id);
                return $operation($site);
            });
            $result = $operationResult ?? $result;
        } catch (Throwable $cause) {
            $code = $cause->getCode() === 'UNINSTALL_FILE_REFUSED' ? 'UNINSTALL_FILE_REFUSED' : 'UNINSTALL_DELETE_FAILED';
            $result['failure'] = $code;
            $report->recordFailure(UninstallFailure::of($code, "site.$id", $cause));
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
                $this->sites->onSite($id, fn () => $this->eraser->network($site));
                $report->networks[$network] = 'erased';
            } catch (Throwable $cause) {
                $code = $cause->getCode() === 'UNINSTALL_STEP_FAILED' ? 'UNINSTALL_STEP_FAILED' : 'UNINSTALL_DELETE_FAILED';
                $report->recordFailure(UninstallFailure::of($code, "network.$network", $cause));
                $report->networks[$network] = 'failed';
            }
        }
    }


}
