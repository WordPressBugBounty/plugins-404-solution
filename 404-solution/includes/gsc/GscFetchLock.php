<?php

// allow-no-test-found: exercised by GscFetchPipelineTest contention and migration scenarios

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Lease;

require_once __DIR__ . '/GscConfig.php';
require_once __DIR__ . '/GscFetchLockStore.php';

/**
 * Coordinates one renewable GSC fetch lease across requests and upgrades.
 *
 * Occupancy is a shared-runtime lease (ABJ404_Solution_SharedLocks::lease()) that lives LOCK_TTL seconds and is renewed
 * between API requests. The migration marker and the pre-atomic transient lock stay here: they keep a site that still has
 * a transient-era holder from starting a second fetch beside it.
 */
final class ABJ404_Solution_GscFetchLock {

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** Logical lease name. */
    private const LEASE_NAME = 'gsc-fetch';

    /** @var Lease|null */
    private $lease;

    /** @var int Request clock time of the last take or renewal, to pace renewals. */
    private $renewedAt = 0;

    /** @var ABJ404_Solution_GscFetchLockStore */
    private $store;

    /** @var int|null */
    private $atomicReadyAt;

    /** @param ABJ404_Solution_Logging $logger */
    public function __construct($logger) {
        $this->logger = $logger;
        $this->store = new ABJ404_Solution_GscFetchLockStore();
    }

    /** Initialize and, when absent, persist the atomic-lock migration deadline. */
    public function initializeAtomicLockMigrationState(): void {
        if ($this->atomicReadyAt === null) {
            $this->atomicReadyAt = $this->initializeAtomicReadyAt();
        }
    }

    public function claim(): bool {
        $this->initializeAtomicLockMigrationState();
        $now = ABJ404_Solution_ServiceLocator::clock()->now();
        $readyAt = $this->atomicReadyAt === null ? PHP_INT_MAX : $this->atomicReadyAt;
        if ($now < $readyAt
            || $this->store->legacyOwner() !== false
        ) {
            return false;
        }
        $lease = ABJ404_Solution_SharedLocks::lease(self::LEASE_NAME, ABJ404_Solution_GscConfig::LOCK_TTL,
            self::releasedRecord());
        if ($lease === null) {
            return false;
        }
        $this->lease = $lease;
        $this->renewedAt = $now;
        return true;
    }

    public function release(): void {
        if ($this->lease === null) {
            return;
        }
        ABJ404_Solution_SharedLocks::release($this->lease);
        $this->lease = null;
    }

    public function isHeld(): bool {
        if ($this->atomicReadyAt === null) {
            return true;
        }
        $now = ABJ404_Solution_ServiceLocator::clock()->now();
        if ($now < $this->atomicReadyAt) {
            return true;
        }
        if ($this->store->legacyOwner() !== false) {
            return true;
        }
        return ABJ404_Solution_SharedLocks::isLeaseLive(self::LEASE_NAME, self::releasedRecord());
    }

    /** What 4.4.3 takes for a fetch. Delete with 4.4.3 update support. */
    private static function releasedRecord(): ABJ404_Solution_ReleasedLockRecord {
        return ABJ404_Solution_ReleasedLockRecord::acquiredAt(
            ABJ404_Solution_GscConfig::LOCK_TRANSIENT_KEY, ABJ404_Solution_GscConfig::LOCK_TTL);
    }

    public function renewIfDue(): bool {
        if ($this->lease === null) {
            return true;
        }
        $now = ABJ404_Solution_ServiceLocator::clock()->now();
        if (($now - $this->renewedAt) < intdiv(ABJ404_Solution_GscConfig::LOCK_TTL, 3)) {
            return true;
        }
        if (!ABJ404_Solution_SharedLocks::renew($this->lease, ABJ404_Solution_GscConfig::LOCK_TTL)) {
            $this->logger->warn('Lost the GSC fetch lock while renewing it; stopping before another API request.');
            return false;
        }
        $this->renewedAt = $now;
        return true;
    }

    private function initializeAtomicReadyAt(): int {
        $rawReadyAt = $this->store->atomicReadyAt();
        $storedReadyAt = ABJ404_Solution_ExactInteger::read($rawReadyAt, 0);
        if ($storedReadyAt !== null) {
            return $storedReadyAt;
        }

        $readyAt = ABJ404_Solution_ServiceLocator::clock()->now() + ABJ404_Solution_GscConfig::ATOMIC_LOCK_MIGRATION_DELAY;
        if ($this->store->persistAtomicReadyAt($readyAt)) {
            return $readyAt;
        }

        // A refused write is not a failed one. `update_option()` answers whether
        // the stored bytes CHANGED, and it falls through to `add_option()`,
        // whose upsert affects no rows when the row already holds those bytes.
        // Two requests reaching here on a site that has never stored the
        // deadline read it absent in the same second and compute the same
        // `now + MIGRATION_DELAY`, so the loser of that add/add race is told
        // false about a deadline that IS stored, with its own value. Believing
        // it costs a warning about nothing plus a paused fetch, which is the
        // shape report 395 reported against the suggestion cache; the durable
        // end state is what actually answers the question.
        //
        // Whatever deadline is in the row wins, not this request's: every racer
        // has to migrate on one date, and the request that got there first
        // already published it.
        $persistedReadyAt = ABJ404_Solution_ExactInteger::read(
            $this->store->freshAtomicReadyAt(), 0);
        if ($persistedReadyAt !== null) {
            return $persistedReadyAt;
        }

        // Nothing readable is stored, so the write really did fail: a full
        // options table, a read-only replica, a downed object cache. Those are
        // real and the caller's pause is real work.
        $this->logger->warn('Could not persist the GSC atomic-lock migration deadline; GSC fetches remain paused.');
        return PHP_INT_MAX;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_GscFetchLock::class);
}
