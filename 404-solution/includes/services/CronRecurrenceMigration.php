<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 and 4.4.3 daily-recurrence migration, which the shared cron schedule replaced.
 *
 * A request that booted on one of those releases can ask for this class after an update swapped the files (its email
 * digest scheduling does). It changes nothing and reports that, so the old code finishes without a "Class not found"
 * fatal; the next request runs the current schedule. Nothing in this release uses it. Delete with 4.4.x update support:
 * delete this file, its classmap entry and ABJ404_Solution_ServiceLocator::cronRecurrenceMigration().
 */
class ABJ404_Solution_CronRecurrenceMigration {

    /**
     * @param array<int, mixed> $args
     * @return bool Always false: this request leaves the hook as it found it.
     */
    public function ensureDailyRecurrence(string $hook, int $delaySeconds = 0, array $args = array()): bool {
        return false;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_CronRecurrenceMigration::class);
}
