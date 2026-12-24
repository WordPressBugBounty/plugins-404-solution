<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 and 4.4.3 admin-view recovery of a queued cron event, which shared missed-cron
 * recovery replaced.
 *
 * A request that booted on one of those releases builds this late, from an admin screen or its maintenance code, after
 * an update may have swapped the files. It arms nothing and runs nothing: the queued event stays in WP-Cron's store and
 * the next request recovers it on the current code. Nothing in this release uses it. Delete with 4.4.x update support:
 * delete this file and its classmap entry.
 */
final class ABJ404_Solution_QueuedCronEventAdminContinuation {

    /** The released maintenance drain and post-change delivery set their post-response deadline from this. */
    public const AFTER_RESPONSE_BUDGET_SECONDS = 5.0;

    // No constructor: the released code passes its dependencies to `new`, and PHP ignores them.

    /** @return bool Always false: nothing was armed. */
    public function arm(): bool {
        return false;
    }

    public function runAfterResponse(): void {
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_QueuedCronEventAdminContinuation::class);
}
