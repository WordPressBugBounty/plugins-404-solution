<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Names of the background leases that more than one class takes.
 *
 * They live on a class of their own, not on one of the lock holders: a request that is running while the plugin updates
 * keeps the old copy of every class it already loaded, so a constant added to an existing class is missing on that copy
 * (tests/PluginUpdateReleasedClassConstantsTest.php). The values never change, because requests of two releases share
 * the leases while an update is in progress.
 */
final class ABJ404_Solution_BackgroundLockNames {

    /** Daily maintenance and everything that must not run beside it. */
    public const MAINTENANCE_PASS = 'maintenance_pass';

    public const PERMALINK_CACHE_UPDATE = 'permalink_cache_update';
}
