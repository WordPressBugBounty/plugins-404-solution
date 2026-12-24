<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * KD-565: the calls the current N-gram rebuild code makes to CronScheduler members that release 4.4.2 did not have, for the
 * length of a plugin update.
 *
 * WordPress replaces the plugin directory underneath a request that is already running. 4.4.2 builds the cron scheduler on
 * first use, through abj_cron_scheduler() or ServiceLocator::cronScheduler() (28 files of 4.4.2 reach it so), so a request
 * that used the scheduler before the swap
 * holds 4.4.2's class while the files it autoloads from then on are the next release's. That class has no
 * lastScheduleDatabaseError(), which the N-gram
 * rebuild scheduler and the reschedule failure report ask after a refused cron write for the database error that contributed
 * to it, so a request that reached either report ended on an undefined method, and the one log line that tells a hosting
 * problem from a plugin one and the admin notice for the database error were both lost. This class is new in the current
 * release, so it always loads from the current files, whichever CronScheduler is in memory (the autoloader of a request that
 * booted on 4.4.2 re-reads the classmap on a miss when the classmap changed on disk). A class that 4.4.2 also shipped cannot
 * hold this code, because it can be 4.4.2's in memory too.
 *
 * It asks the scheduler in memory whether it has the current member and, when it does not, does what 4.4.2 did at those two
 * calls: it reads the database's last error, as the report is written. The check is a method_exists() on the object, so it
 * needs no version or state of its own. The next request boots on the current release and gets the captured error.
 *
 * Delete with 4.4.2 update support: delete this file and its classmap entry, and have both callers ask the scheduler directly
 * again.
 */
// allow-no-test-found: update-window fallback, covered by tests/PluginUpdateReleasedCronSchedulerTest.php through child processes whose cron scheduler in memory is the frozen 4.4.2 file.
final class ABJ404_Solution_CronSchedulerFallback {

    /**
     * The database error that contributed to the scheduler's last refused write.
     *
     * @param ABJ404_Solution_CronScheduler $scheduler The scheduler the caller holds, which can be 4.4.2's.
     * @return string|null Null when there is none.
     */
    public static function lastScheduleDatabaseError(ABJ404_Solution_CronScheduler $scheduler): ?string {
        if (method_exists($scheduler, 'lastScheduleDatabaseError')) { // @phpstan-ignore function.alreadyNarrowedType (the class in memory can be 4.4.2's, declared before the swap)
            return $scheduler->lastScheduleDatabaseError();
        }
        global $wpdb;
        $dbError = is_object($wpdb) ? ($wpdb->last_error ?? null) : null;
        return is_string($dbError) && $dbError !== '' ? $dbError : null;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_CronSchedulerFallback::class);
}
