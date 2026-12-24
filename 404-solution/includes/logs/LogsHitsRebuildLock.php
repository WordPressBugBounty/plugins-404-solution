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
 * The cross-request lock that lets only one hits-table rebuild run at a time.
 *
 * Rebuilding wp_abj404_logs_hits reads the whole logs table and swaps the
 * result in. Two of them at once is wasted work at best, and at worst one
 * rebuild's swap lands under the other's read. Cron, the shutdown listener and
 * an admin page view can all reach the rebuild in the same second, so the lock
 * is what keeps that to one.
 *
 * Occupancy is a shared-runtime lease (ABJ404_Solution_SharedLocks::lease()):
 * a row of the options table that the DATABASE clock expires, taken and
 * renewed by compare-and-swap on the row's fingerprint. What lives HERE rather
 * than in the locks job is the policy: how long a holder may hold, when it
 * must renew, and that a rebuild stops the moment it no longer holds the row.
 */
class ABJ404_Solution_LogsHitsRebuildLock {

    /** Logical lease name, shared by the rebuild and the statistics rollup, which must never run together. */
    const LEASE_NAME = 'logs-hits-rebuild';

    /** @var Lease|null The lease this instance holds, if any. */
    private $lease;

    /** @var int Request clock time of the last take or renewal, to pace renewals. */
    private $renewedAt = 0;

    /**
     * Takes and ignores the database core: a request that began on 4.4.x holds the
     * released class, whose constructor requires it, so every caller still passes it.
     *
     * @param object|null $dbCore
     */
    public function __construct($dbCore = null) { // @phpstan-ignore constructor.unusedParameter (the released class requires it)
    }

    /** How long a holder may hold before a later request may displace it.
     *
     * This is the leak bound, not a budget: a rebuild killed mid-flight (a
     * fatal, a reaped cron worker) would hold the lock forever without it. It
     * must comfortably exceed a healthy rebuild's renewal interval, or a live
     * rebuild gets displaced by the next request and both then run, which is
     * the thing the lock exists to prevent.
     *
     * @var int
     */
    const TTL_SECONDS = 180;
    /** Refresh comfortably before expiry without writing on every SQL boundary. */
    const RENEW_AFTER_SECONDS = 30;

    /** Take the lock, so exactly one rebuild runs.
     *
     * @return bool true only if this request holds the lock.
     */
    public function acquire(): bool {
        $lease = ABJ404_Solution_SharedLocks::lease(self::LEASE_NAME, self::TTL_SECONDS, self::releasedRecord());
        if ($lease === null) {
            return false;
        }
        $this->lease = $lease;
        $this->renewedAt = ABJ404_Solution_ServiceLocator::clock()->now();
        return true;
    }

    /** @return void */
    public function release(): void {
        if ($this->lease === null) {
            return;
        }
        ABJ404_Solution_SharedLocks::release($this->lease);
        $this->lease = null;
    }

    /** Refresh the lease only while this instance still owns the row. */
    public function renew(): bool {
        if ($this->lease === null || !ABJ404_Solution_SharedLocks::renew($this->lease, self::TTL_SECONDS)) {
            return false;
        }
        $this->renewedAt = ABJ404_Solution_ServiceLocator::clock()->now();
        return true;
    }

    /**
     * Fence the next unit with a fresh owner read, renewing only when due.
     *
     * A short request can check dozens of SQL boundaries. Rewriting the same
     * lease at every boundary forces repeated durable commits without adding
     * ownership protection: both a read and a renewal can be superseded after
     * they return. Every boundary still checks that the row is this holder's
     * and unexpired, and renewal itself remains conditional on that holder.
     * The interval leaves five sixths of the TTL available for an in-flight
     * bounded statement.
     */
    public function checkAndRenew(): bool {
        if ($this->lease === null || !ABJ404_Solution_SharedLocks::stillHolds($this->lease)) {
            return false;
        }
        if (ABJ404_Solution_ServiceLocator::clock()->now() - $this->renewedAt < self::RENEW_AFTER_SECONDS) {
            return true;
        }
        return $this->renew();
    }

    /** Whether a live (non-expired) holder currently has the lock. Side-effect free.
     *
     * @return bool
     */
    public function isHeld(): bool {
        return ABJ404_Solution_SharedLocks::isLeaseLive(self::LEASE_NAME, self::releasedRecord());
    }

    /** What 4.4.3 takes for a rebuild. Delete with 4.4.3 update support. */
    private static function releasedRecord(): ABJ404_Solution_ReleasedLockRecord {
        return ABJ404_Solution_ReleasedLockRecord::acquiredAt(
            ABJ404_Solution_ReleasedLockRecord::siteName('abj404_logs_hits_rebuild_lock'), self::TTL_SECONDS);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsHitsRebuildLock::class);
}
