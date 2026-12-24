<?php
/** What the package's other jobs (database, log, sending, cron) add to the declared uninstall inventory. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron\CronSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\LogSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending\SendingSection;

/** @internal */
final class JobInventory
{
    public ?DatabaseSection $database;
    public ?LogSection $log;
    /** @var list<string> */
    public array $packageOptions = [];
    /** @var list<string> */
    public array $volatileOptions = [];
    /** @var list<string> Declared cron hooks plus the hooks the sending and cron jobs schedule. */
    public array $cron;
    /** @var list<string> */
    public array $transientNames = [];

    /**
     * Read the other jobs' sections without running their callbacks.
     *
     * @param list<string> $declaredCron Hooks the plugin declared in its uninstall inventory.
     * @param array $tables The declared tables inventory, checked against the database job's table families.
     */
    public function __construct(RuntimeConfig $runtime, ?CronSection $cron, array $declaredCron, array $tables, bool $hasTablePrefixes)
    {
        $database = $runtime->section('database');
        $this->database = $database === null ? null : new DatabaseSection($database, $runtime->tablePrefixMode());
        if ($this->database !== null && $hasTablePrefixes) {
            self::validateOwnedFamilies($this->database->ownedTables, $tables);
        }
        $log = $runtime->section('log');
        $this->log = $log === null ? null : LogSection::fromArray($log);
        $fallback = $this->log === null ? null : $this->log->fallbackOption();
        if ($fallback !== null) {
            $this->packageOptions[] = $fallback['name'];
        }
        $this->cron = $declaredCron;
        $sending = $runtime->section('sending');
        if ($sending !== null) {
            $parsed = SendingSection::fromArray($sending);
            $this->packageOptions = array_merge($this->packageOptions, $parsed->optionNames());
            $this->cron = array_values(array_unique(array_merge($this->cron, [$parsed->cronHook])));
        }
        $this->deriveCron($cron, $sending['cronHook'] ?? null);
    }

    /** @param list<string> $families */
    private static function validateOwnedFamilies(array $families, array $tables): void
    {
        $fold = static fn (string $prefix): string => strtr($prefix, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
        $excludes = array_map($fold, $tables['exclude']);
        foreach ($families as $family) {
            $covered = false;
            foreach ($tables['prefixes'] as $sweep) {
                if (strpos($family, $sweep) === 0) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                throw new ConfigError('CONFIG_CONFLICT', 'uninstall.tables.prefixes', 'A database table family is outside the uninstall sweep.',
                    'Include the database family ' . \esc_html($family) . ' in the uninstall sweep.');
            }
            $folded = $fold($family);
            foreach ($excludes as $exclude) {
                if (strpos($folded, $exclude) === 0 || strpos($exclude, $folded) === 0) {
                    throw new ConfigError('CONFIG_CONFLICT', 'uninstall.tables.prefixes', 'A database table family overlaps an uninstall exclusion.',
                        'Keep the database family ' . \esc_html($family) . ' outside the uninstall exclusions.');
                }
            }
        }
    }

    private function deriveCron(?CronSection $cron, ?string $sendingHook): void
    {
        if ($cron === null) {
            return;
        }
        $hooks = array_column($cron->events, 'hook');
        if ($sendingHook !== null) {
            $hooks[] = $sendingHook;
        }
        $this->cron = array_values(array_unique(array_merge($this->cron, $hooks)));
        $this->transientNames[] = $cron->cooldownTransient;
        $this->volatileOptions = [$cron->stallOption, $cron->leasePrefix . $cron->leasePass, $cron->leasePrefix . $cron->leaseRearm,
            $cron->leasePrefix . CronSection::LEASE_LOOPBACK];
    }
}
