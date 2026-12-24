<?php

// allow-no-test-found: exercised by PermalinkCacheChainAlreadyArmedTest race and stale-owner scenarios.

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Lease;

/**
 * Serializes the permalink-cache hook probe with its WordPress cron write.
 *
 * WordPress de-duplicates scheduled events by hook and arguments. The cache
 * chain changes its arguments on every link, so two callers that both inspect
 * an empty cron store can otherwise both add a link. This lease makes that
 * check-and-write critical section exclusive across PHP requests.
 */
final class ABJ404_Solution_PermalinkCacheScheduleLock {

    private const LEASE_NAME = 'permalink-cache-schedule';

    /** A killed request may delay, but never permanently wedge, the chain. */
    private const TTL_SECONDS = 180;

    /** @var array<string, Lease> Owner token to the lease this instance holds. */
    private $held = array();

    /**
     * @return string|null The owner token to hand back to release(), or null while another live caller owns it.
     * @phpstan-impure
     */
    public function acquire(): ?string {
        // The second record is what 4.4.3 takes for this schedule. Delete with 4.4.3 update support.
        $lease = ABJ404_Solution_SharedLocks::lease(self::LEASE_NAME, self::TTL_SECONDS,
            ABJ404_Solution_ReleasedLockRecord::expiringAt('abj404_permalink_cache_schedule_lock', self::TTL_SECONDS));
        if ($lease === null) {
            return null;
        }
        $this->held[$lease->token()] = $lease;
        return $lease->token();
    }

    /** Release only the lease this instance acquired under that token. */
    public function release(string $ownerToken): void {
        if (!isset($this->held[$ownerToken])) {
            return;
        }
        ABJ404_Solution_SharedLocks::release($this->held[$ownerToken]);
        unset($this->held[$ownerToken]);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PermalinkCacheScheduleLock::class);
}
