<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Process resource usage and wall time taken when the plugin boots, so request
 * diagnostics (fatal reports, the phase timeline, checkpoint records) can state
 * per-request deltas on long-lived workers where getrusage() counts the whole
 * process.
 */
final class ABJ404_Solution_BootResourceSnapshot {

    /** @var array<string,mixed>|null */
    private static $usage = null;

    /** @var float|null Epoch seconds. */
    private static $wallTime = null;

    /**
     * Take the snapshot once per process. A failure is logged and leaves the
     * snapshot empty: every reader treats an absent snapshot as "no delta".
     *
     * @return void
     */
    public static function recordAtBoot(): void {
        if (self::$wallTime !== null) {
            return;
        }
        try {
            self::record(PhpRuntime::resourceUsage(), ABJ404_Solution_ServiceLocator::clock()->nowFloat());
        } catch (\Throwable $e) {
            abj404_logPhpFallback('boot-resource-snapshot', 'boot resource snapshot failed (code ' . $e->getCode() . '): ' . $e->getMessage());
        }
    }

    /**
     * Record a snapshot. Passing nulls clears it.
     *
     * @param array<string,mixed>|null $usage getrusage()-shaped usage.
     * @param float|null $wallTime Epoch seconds.
     * @return void
     */
    public static function record(?array $usage, ?float $wallTime): void {
        self::$usage = $usage;
        self::$wallTime = $wallTime;
    }

    /**
     * @return array{usage: array<string,mixed>|null, wall: float|null}
     */
    public static function read(): array {
        return array('usage' => self::$usage, 'wall' => self::$wallTime);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_BootResourceSnapshot::class);
}
