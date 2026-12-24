<?php
/** The one place 404 Solution calls the shared runtime's locks job. */

declare(strict_types=1);

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Lease;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Lock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Adapter over the bundled locks job (`forethought/wp-plugin-shared`, section `locks` of includes/runtime-config.php).
 *
 * Every named lock and lease of the plugin goes through here, so a request whose runtime is missing, disabled or refuses
 * the lock answers with one typed failure instead of each caller inventing its own, and the body of a hold never runs
 * without exclusion. A failure of the body itself is never converted: only a failure before the body began is a refusal.
 */
final class ABJ404_Solution_SharedLocks {

    /** Option-name prefix of every lease row; includes/runtime-config.php hands the same value to the locks job. */
    public const LEASE_PREFIX = 'abj404_lease_';

    /** @var array<string, ABJ404_Solution_ReleasedLockRecord> Lease token to the released record held beside it. */
    private static $releasedRecords = array();

    /**
     * Run the body while this session holds the named lock for the current site.
     *
     * @template T
     * @param string $name Logical name, 1 to 64 of a-z, 0-9, underscore, dot, colon and hyphen.
     * @param callable(Lock): T $body Receives the ownership fence of the held lock.
     * @param array{wait?: int, reentrant?: bool, ttl?: int, previous?: string} $options The shared locks job's hold options.
     *        `previous` is the prepared SQL expression that yields the published release's lock name.
     * @return array{ran: true, value: T, failure: ''}|array{ran: false, value: null, failure: non-empty-string} `ran` is false when the body did not run; then `failure`
     *         says why ("lock wait timed out." when another session holds the name, otherwise the typed cause).
     */
    public static function hold(string $name, callable $body, array $options = array()): array {
        $entered = false;
        try {
            $held = self::locks()->hold($name, static function (Lock $lock) use ($body, &$entered) {
                $entered = true;
                return $body($lock);
            }, $options);
            return $held->acquired()
                ? array('ran' => true, 'value' => $held->value(), 'failure' => '')
                : array('ran' => false, 'value' => null, 'failure' => 'lock wait timed out.');
        } catch (PackageError $failure) {
            if ($entered) {
                throw $failure;
            }
            return array('ran' => false, 'value' => null, 'failure' => self::describe($failure));
        }
    }

    /**
     * Take or renew a cross-request lease on the database clock.
     *
     * @param string $name Logical lease name.
     * @param int $ttlSeconds Lifetime, 1 to 3600.
     * @param ABJ404_Solution_ReleasedLockRecord|null $released What 4.4.3 took for the same work. The lease is then
     *        held only together with it, and renew() and release() carry it along.
     * @return Lease|null Null when another holder is live, or the locks job cannot answer.
     */
    public static function lease(string $name, int $ttlSeconds,
            ?ABJ404_Solution_ReleasedLockRecord $released = null): ?Lease {
        try {
            $lease = self::locks()->lease($name, $ttlSeconds);
        } catch (PackageError $failure) {
            abj404_logPhpFallback('early-boot', 'Lease ' . $name . ' unavailable: ' . self::describe($failure));
            return null;
        }
        if ($lease === null || $released === null) {
            return $lease;
        }
        if (!$released->claim()) {
            self::release($lease);
            return null;
        }
        self::$releasedRecords[$lease->token()] = $released;
        return $lease;
    }

    /**
     * Extend a held lease, answering false (never throwing) when it was lost or the database cannot say.
     *
     * @param Lease $lease The lease this request holds.
     * @param int $ttlSeconds New lifetime from now, 1 to 3600.
     * @return bool True only when the row is still this holder's and was extended.
     */
    public static function renew(Lease $lease, int $ttlSeconds): bool {
        try {
            if (!$lease->renew($ttlSeconds)) {
                return false;
            }
        } catch (PackageError $failure) {
            abj404_logPhpFallback('early-boot', 'Lease renewal failed: ' . self::describe($failure));
            return false;
        }
        $released = self::$releasedRecords[$lease->token()] ?? null;
        return $released === null || $released->renew();
    }

    /**
     * Whether this request's lease is still the live holder, read fresh on the database clock.
     *
     * @param Lease $lease The lease this request holds.
     * @return bool False when it expired, was taken over, or the database cannot say.
     */
    public static function stillHolds(Lease $lease): bool {
        try {
            return $lease->isLive();
        } catch (PackageError $failure) {
            abj404_logPhpFallback('early-boot', 'Lease check failed: ' . self::describe($failure));
            return false;
        }
    }

    /**
     * Give a lease back, distinguishing an actual deletion from loss or a refused write.
     *
     * @param Lease $lease The lease this request holds.
     * @return bool|null True when this call removed the row, null when live ownership is gone,
     *         false when the lease may still be held and release can be retried.
     */
    public static function release(Lease $lease): ?bool {
        $token = $lease->token();
        if (isset(self::$releasedRecords[$token])) {
            self::$releasedRecords[$token]->release();
        }
        $removed = self::releaseLeaseRow($lease);
        if ($removed !== false) {
            unset(self::$releasedRecords[$token]);
        }
        return $removed;
    }

    private static function releaseLeaseRow(Lease $lease): ?bool {
        try {
            if ($lease->release()) {
                return true;
            }
            // A deadlock and a successor taking the lease both yield a zero-row release.
            // Keep the retry only while this request may still hold the lease.
            return $lease->isLive() ? false : null;
        } catch (PackageError $failure) {
            abj404_logPhpFallback('early-boot', 'Lease release failed: ' . self::describe($failure));
            return false;
        }
    }

    /**
     * Whether a live lease on the name, or the released record beside it, is held right now, without taking or changing
     * either.
     *
     * The locks job answers only "take it or not". Scheduling code that merely wants to skip work another request is
     * already doing needs the read, and a take-and-release probe would make a real acquirer in that instant see busy.
     * The read decodes the job's own record (`{"v":1,"token":...,"expires":<unix>}`) against the database clock.
     *
     * @param string $name The logical lease name.
     * @param ABJ404_Solution_ReleasedLockRecord|null $released What 4.4.3 took for the same work.
     * @return bool False when nobody holds it, the lease row is unreadable or expired, or the database cannot answer.
     */
    public static function isLeaseLive(string $name, ?ABJ404_Solution_ReleasedLockRecord $released = null): bool {
        return self::leaseRowIsLive($name) || ($released !== null && $released->heldByReleasedRequest());
    }

    private static function leaseRowIsLive(string $name): bool {
        global $wpdb;
        // DAO-bypass-approved: format the lease lookup for the primary-only read without DAO retries.
        $record = ABJ404_Solution_DatabaseDriverCallFallback::readPrimaryVar($wpdb, $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::LEASE_PREFIX . $name));
        $decoded = is_string($record) ? json_decode($record, true) : null;
        $expires = is_array($decoded) ? ($decoded['expires'] ?? null) : null;
        if (!is_int($expires)) {
            return false;
        }
        $clock = ABJ404_Solution_ExactInteger::read(
            ABJ404_Solution_DatabaseDriverCallFallback::readPrimaryVar($wpdb, 'SELECT UNIX_TIMESTAMP()'), 1);
        return $clock !== null && $expires > $clock;
    }

    /** Whether a typed failure of the locks job says the lock was lost, as opposed to never acquired. */
    public static function wasLost(Throwable $failure): bool {
        return $failure instanceof PackageError && $failure->getCode() === 'LOCK_LOST';
    }

    /** @return \ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks */
    private static function locks() {
        $runtime = ABJ404_Solution_SharedRuntime::get();
        if ($runtime === null) {
            throw new PackageError('LOCK_UNAVAILABLE', 'runtime', 'The shared runtime is not loaded.',
                'Restore includes/vendor-prefixed from the release ZIP.');
        }
        return $runtime->locks();
    }

    /** @return non-empty-string */
    private static function describe(PackageError $failure): string {
        return '[' . $failure->getCode() . '] ' . $failure->getMessage();
    }
}
