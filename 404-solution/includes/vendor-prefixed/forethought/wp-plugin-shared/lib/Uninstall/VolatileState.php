<?php
/** Clear a site's volatile inventory and the package's derived recovery state, whatever the owner chose to keep. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Recovery;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\RecoveryCooldowns;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\StoredStateNames;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class VolatileState
{
    private UninstallSection $config;
    private OwnedCron $cron;
    private StoredOptions $options;
    private OwnedTables $tables;

    public function __construct(UninstallSection $config, OwnedCron $cron, StoredOptions $options, OwnedTables $tables)
    {
        $this->config = $config;
        $this->cron = $cron;
        $this->options = $options;
        $this->tables = $tables;
    }

    /**
     * Clear volatile inventory and derived package state, returning whether all cron hooks were cleared.
     *
     * @param callable(PackageError): void $recordFailure
     */
    public function clear(string $siteKey, callable $recordFailure): bool
    {
        $cleared = true;
        foreach ($this->config->cron as $hook) {
            try {
                $this->cron->delete($hook);
            } catch (Throwable $cause) {
                $recordFailure(UninstallFailure::of('UNINSTALL_DELETE_FAILED', $siteKey, $cause));
                $cleared = false;
            }
        }
        $transients = $this->options->transientNames($this->config->transients);
        $volatileOptions = $this->config->volatileOptions;
        $database = $this->config->database;
        if ($database !== null) {
            $tables = $this->tables->tables($this->tables->sitePrefix(), [
                'names' => [], 'prefixes' => $database->ownedTables, 'exclude' => $this->config->tables['exclude'],
            ]);
            // The recovery cooldowns are option rows. Earlier releases kept them as transients, which the names below still cover.
            $cooldowns = array_map(
                static fn (string $key): string => RecoveryCooldowns::optionName($database->stateKey, $key),
                Recovery::stateKeys(array_values($tables))
            );
            $transients = array_merge($transients, StoredStateNames::uninstallNames($database, array_values($tables)));
            // A repair cooldown can outlive its table, so find the stored ones by their hashed-name shape too.
            $repairPrefix = RecoveryCooldowns::optionName($database->stateKey, Recovery::REPAIR_PREFIX);
            $sweep = ['names' => [], 'prefixes' => [$repairPrefix], 'exclude' => []];
            foreach ($this->options->transientNames($sweep) as $name) {
                if (self::isRepairName($name, $repairPrefix)) {
                    $transients[] = $name;
                }
            }
            foreach ($this->options->options(['names' => $cooldowns] + $sweep) as $name) {
                if (in_array($name, $cooldowns, true) || self::isRepairName($name, $repairPrefix)) {
                    $volatileOptions[] = $name;
                }
            }
        }
        $this->options->deleteTransients(array_values(array_unique($transients)));
        $this->options->deleteOptions(array_values(array_unique($volatileOptions)));
        return $cleared;
    }

    private static function isRepairName(string $name, string $repairPrefix): bool
    {
        return preg_match('~\A[a-f0-9]{64}\z~', substr($name, strlen($repairPrefix))) === 1;
    }
}
