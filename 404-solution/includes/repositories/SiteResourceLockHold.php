<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Hold a site resource lock, whichever release declared the lock class in memory.
 *
 * WordPress replaces the plugin directory underneath a request that is already running. SiteResourceLock is loaded by
 * every request at boot, so a request that booted on 4.4.2 or 4.4.3 holds that release's class, which has acquire() and
 * release() and no hold(), while the files it autoloads from then on are the next release's. Their calls to hold() ended
 * the request on an undefined method: a settings save, a setup wizard submit, restoring the defaults, the upgrade. This
 * class is new, so it always loads from the current files, whichever SiteResourceLock is in memory. It cannot live on
 * SiteResourceLock itself, which can be the released one.
 *
 * With the released class in memory it does what that release did: acquire, run, release.
 *
 * Delete with 4.4.x update support: delete this file and its classmap entry, and have each caller call hold() again.
 */
// allow-no-test-found: update-window fallback, covered by tests/PluginUpdateClassmapCompatibilityTest.php through child processes whose SiteResourceLock in memory is the frozen 4.4.2 file.
final class ABJ404_Solution_SiteResourceLockHold {

    /**
     * @template T
     * @template B
     * @param ABJ404_Solution_SiteResourceLock $lock A lock that is not held yet.
     * @param callable(ABJ404_Solution_SiteResourceLock): T $body Receives the held lock.
     * @param callable(): B $onBusy Answers when the lock was busy or could not be taken; the body did not run.
     * @return T|B
     */
    public static function run(ABJ404_Solution_SiteResourceLock $lock, callable $body, callable $onBusy) {
        if (method_exists($lock, 'hold')) { // @phpstan-ignore function.alreadyNarrowedType (the class in memory can be the released one, declared before the swap)
            return $lock->hold($body, $onBusy);
        }
        if (!$lock->acquire()) {
            return $onBusy();
        }
        try {
            return $body($lock);
        } finally {
            $lock->release();
        }
    }
}
