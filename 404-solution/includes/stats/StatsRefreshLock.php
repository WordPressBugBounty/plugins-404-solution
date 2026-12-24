<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Lease;

/**
 * Coordinates stats refresh work through shared-runtime leases, one per cache key.
 */
class ABJ404_Solution_StatsRefreshLock {

    /**
     * Distributed lock lifetime. This must exceed the longest guarded query
     * budget (the 60-second high-impact count) so a live worker is never
     * mistaken for a stale lock while its query is still running.
     *
     * @var int
     */
    const REFRESH_LOCK_COOLDOWN_SECONDS = 120;

    /** @var array<string, Lease> Cache key to the lease this instance holds for it. */
    private $held = array();

    /**
     * Takes and ignores the database core: a request that began on 4.4.x holds the
     * released class, whose constructor requires it, so every caller still passes it.
     *
     * @param object|null $dbCore
     */
    public function __construct($dbCore = null) { // @phpstan-ignore constructor.unusedParameter (the released class requires it)
    }

    /** @param string $cacheKey @return bool */
    public function acquire(string $cacheKey): bool {
        // The second record is what 4.4.3 takes for this refresh. Delete with 4.4.3 update support.
        $lease = ABJ404_Solution_SharedLocks::lease($this->leaseName($cacheKey), self::REFRESH_LOCK_COOLDOWN_SECONDS,
            ABJ404_Solution_ReleasedLockRecord::acquiredAt(
                ABJ404_Solution_ReleasedLockRecord::siteName('abj404_view_cache_lock_' . md5($cacheKey)),
                self::REFRESH_LOCK_COOLDOWN_SECONDS));
        if ($lease === null) {
            return false;
        }
        $this->held[$cacheKey] = $lease;
        return true;
    }

    /** @param string $cacheKey @return void */
    public function release(string $cacheKey): void {
        if (!isset($this->held[$cacheKey])) {
            return;
        }
        ABJ404_Solution_SharedLocks::release($this->held[$cacheKey]);
        unset($this->held[$cacheKey]);
    }

    /** Lease names allow 64 characters of a-z, 0-9 and punctuation, so the free-form cache key is hashed. */
    private function leaseName(string $cacheKey): string {
        return 'stats-refresh-' . md5($cacheKey);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_StatsRefreshLock::class);
}
