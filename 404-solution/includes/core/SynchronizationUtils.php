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
 * Request-scoped mutual exclusion for the plugin's critical sections: take a key, do the work, give it back.
 *
 * Every key is one lease of the shared locks job (ABJ404_Solution_SharedLocks::lease()): a row in the options table
 * that expires on the DATABASE clock, so a holder that dies without releasing (E_ERROR, OOM, a host request timeout all
 * unwind straight past `finally`) frees the key by itself when its lifetime ends, and no later request has to guess
 * from a timestamp in a value whether the holder is gone. The row is read and compare-and-swapped with direct SQL,
 * never through get_option(), so a request cannot read back its own cached write (production error report 270: two
 * requests holding the same "exclusive" upgrade lock in the same second).
 *
 * This class only adapts the callers' two-method protocol to that job and releases what this request still holds when
 * it ends. Network-wide keys are placed on the main site by ABJ404_Solution_NetworkLockScope.
 */
class ABJ404_Solution_SynchronizationUtils {

	/** Absolute ceiling, in seconds, on how long a key may stay held.
	 *
	 * The lifetime is derived from max_execution_time (a request cannot legitimately outlive it), but that value is
	 * host-controlled and unbounded. westcoat.kinsta.cloud reported max_execution_time=43200, which the old "* 2"
	 * heuristic turned into a 24-hour window: a lock leaked by a fatal on 2026-07-11 04:36 was not broken until
	 * 2026-07-12 04:40, and the site served a 4.2.0 schema to 4.3.1 code the whole time. No critical section here
	 * legitimately runs for minutes, so the derived value is capped regardless of what the host allows.
	 * @var int */
	const LOCK_STALE_CEILING_SECONDS = 300;

	/** Lifetime used when max_execution_time reports no limit (0 / empty, as under CLI, WP-CLI and many cron contexts).
	 * @var int */
	const LOCK_STALE_FALLBACK_SECONDS = 60;

	/** Leases held by THIS request that have not been released yet, indexed by token.
	 *
	 * Static because the service registry and getInstance() hand out separate instances, and a key taken through one
	 * must be releasable through the other. Tracking them lets the shutdown pass give them back after a fatal, which
	 * skips every `finally`; without it the key would stay held until its lifetime ends (production report 411).
	 * @var array<string, array{key: string, lease: Lease, site: int|null}> */
	private static $heldThisRequest = array();

	/** Whether the shutdown hooks that release leaked leases are registered (register_shutdown_function cannot be undone).
	 * @var bool */
	private static $shutdownReleaseRegistered = false;

	/** @var self|null */
	private static $instance = null;

	/**
	 * Install or clear the cached singleton instance. Pass null to reset between tests.
	 *
	 * @param self|null $instance
	 * @return void
	 */
	public static function setInstance($instance) {
	    self::$instance = $instance;
	}

	/**
	 * Clear all cached static state (the singleton instance and the set of leases this request holds).
	 *
	 * @return void
	 */
	public static function resetForTests() {
	    self::$instance = null;
	    self::$heldThisRequest = array();
	}

	/** @return self */
	public static function getInstance() {
		if (self::$instance == null) {
			self::$instance = new ABJ404_Solution_SynchronizationUtils();
		}

		return self::$instance;
	}

    /** Returns an empty string if the lock is not acquired.
     * @param string $synchronizedKeyFromUser
     * @return string the unique ID that was used. This is needed to release the lock. Or an empty string if
     * the lock wasn't acquired.
     */
    function synchronizerAcquireLockTry($synchronizedKeyFromUser) {
        $name = self::leaseName($synchronizedKeyFromUser);
        $lifetime = $this->staleThresholdSeconds();
        // What 4.4.3 takes for the key. It chose between a file and a row on the site serving the request, except for
        // network maintenance, which it did wholly on the main site. Delete with 4.4.3 update support.
        $released = $synchronizedKeyFromUser === ABJ404_Solution_NetworkLockScope::NETWORK_MAINTENANCE_KEY ? null
            : ABJ404_Solution_ReleasedLockRecord::forSynchronizerKey($synchronizedKeyFromUser, $lifetime);
        $held = ABJ404_Solution_NetworkLockScope::run($synchronizedKeyFromUser,
            static function () use ($name, $lifetime, $released, $synchronizedKeyFromUser): ?array {
                $lease = ABJ404_Solution_SharedLocks::lease($name, $lifetime, $released
                    ?? ABJ404_Solution_ReleasedLockRecord::forSynchronizerKey($synchronizedKeyFromUser, $lifetime));
                return $lease === null ? null : array('key' => $synchronizedKeyFromUser, 'lease' => $lease,
                    'site' => ABJ404_Solution_NetworkLockScope::currentSiteId());
            }, null);
        if ($held === null) {
        	// Somebody else holds it, or the locks job could not answer (it logs that itself). This request wrote
        	// nothing, so it has nothing to clean up.
        	return '';
        }

        // Arm the crash-safe release as the very next thing after the row exists. A fatal in the one statement between
        // the two still leaves the row, but it then expires on its own at the end of its lifetime.
        self::rememberHeldLease($held);

        return $held['lease']->token();
    }

    /** Run the operation under the same lease as the existing work owner. */
    public function withLease(string $key, callable $operation): bool {
        $token = $this->synchronizerAcquireLockTry($key);
        if ($token === '') {
            return false;
        }
        try {
            $operation();
        } finally {
            $this->synchronizerReleaseLock($token, $key);
        }
        return true;
    }

    // There is deliberately no blocking acquire here. synchronizerAcquireLockWithWait()
    // used to sit at this spot: a `while (!claimOwner(...))` that slept half a second
    // between attempts, with no ceiling, no deadline and no give-up. Whether it ever
    // returned was entirely the storage layer's decision, and every reason a claim can
    // fail permanently -- a read-only replica refusing the write, a full disk, an
    // unwritable uploads directory, a leaked owner record younger than the stale-lock
    // threshold -- turned it into a request that ran until max_execution_time killed it.
    // It had no callers in the plugin's whole recorded history.
    //
    // Waiting is therefore the CALLER's decision, not this class's: take the lock with
    // synchronizerAcquireLockTry(), and on '' either skip the work (what every caller
    // here does, because a concurrent request is already doing it) or retry under a
    // deadline the caller owns and can report on. A bounded waiter may be added back if
    // something genuinely needs one, but it has to carry a wall-clock deadline read from
    // ABJ404_Solution_ServiceLocator::clock() -- time_nanosleep() is not a clock under load -- and a return contract
    // that can express "the deadline passed" with the reason the claims were failing.
    // LockAcquireApiSurfaceTest holds that line for every acquire method on this class.

    /** Release the lock for a synchronized block. Should be done in a finally block.
     *
     * The key leaves the outstanding set only once the row is confirmed gone: removed here, or no longer this
     * request's. A release the database REFUSES leaves it outstanding on purpose, so the shutdown pass retries it:
     * this method returns void and every call site is a finally block with nothing to branch on, so a refused release
     * is the one failure the caller cannot see (production report 411: an InnoDB deadlock on the release DELETE left a
     * record for 307155 seconds).
     *
     * @param string $uniqueID The value synchronizerAcquireLockTry() returned.
     * @param string $synchronizedKeyFromUser
     * @return void
     */
    function synchronizerReleaseLock($uniqueID, $synchronizedKeyFromUser) {
        $held = is_string($uniqueID) ? (self::$heldThisRequest[$uniqueID] ?? null) : null;
        if ($held === null || $held['key'] !== $synchronizedKeyFromUser) {
            // Not ours to give back: already released here (a double release), or this id was never this request's.
            // Fail silently instead of throwing a fatal exception.
            $logger = ABJ404_Solution_ServiceLocator::get('logging');
            $logger->debugMessage("Synchronization lock release mismatch. " .
                "Synchronized key: $synchronizedKeyFromUser, attempted release by: $uniqueID");
            return;
        }

        self::releaseHeldLease($held);
    }

    /** The lease name of a caller's key: a-z, 0-9, underscore, dot, colon and hyphen, at most 64 characters.
     *
     * Keys that are already valid keep their text; any other (upper case, a URL hash separator, a long composite) is
     * reduced to valid characters and gets a digest of the exact key, so two different keys never share a name.
     *
     * @param string $key The caller's lock key.
     * @return string
     */
    public static function leaseName(string $key): string {
        $name = 'sync-' . $key;
        if (strlen($name) <= 64 && preg_match('/^[a-z0-9_.:-]+$/D', $name) === 1) {
            return $name;
        }
        $reduced = preg_replace('/[^a-z0-9_.:-]+/', '_', strtolower($key));
        $readable = substr(is_string($reduced) ? $reduced : '', 0, 44);
        return 'sync-' . $readable . '-' . substr(hash('sha256', $key), 0, 12);
    }

    /** How long, in seconds, a key may stay held before it is treated as leaked.
     *
     * Derived from max_execution_time because a live request cannot outlive it, capped at
     * LOCK_STALE_CEILING_SECONDS because that ini value is host-controlled and unbounded.
     *
     * @return int
     */
    function staleThresholdSeconds() {
        $maxExecutionTime = ini_get('max_execution_time');
        $executionTime = ABJ404_Solution_ExactInteger::read($maxExecutionTime, 1);

        if (empty($maxExecutionTime) || $executionTime === null) {
            return self::LOCK_STALE_FALLBACK_SECONDS;
        }

        return min($executionTime * 2, self::LOCK_STALE_CEILING_SECONDS);
    }

    /** Record the lease and its storage site for release during this request or at shutdown.
     *
     * @param array{key: string, lease: Lease, site: int|null} $held
     * @return void
     */
    private static function rememberHeldLease(array $held) {
        self::$heldThisRequest[$held['lease']->token()] = $held;

        if (self::$shutdownReleaseRegistered) {
            return;
        }
        self::$shutdownReleaseRegistered = true;

        // Two hooks, same idempotent handler, because they run at different points and only one is always available.
        // WordPress registers shutdown_action_hook() (the 'shutdown' action, then wp_cache_close()) from
        // wp-settings.php, long before plugins load, so the action runs while the object cache is still open. The raw
        // shutdown function is the backstop for a fatal before WordPress's action system is usable, or a site where
        // something unhooked shutdown_action_hook().
        if (function_exists('add_action')) {
            ABJ404_Solution_GuardedHooks::addAction('shutdown', array(self::class, 'releaseLocksLeakedByThisRequest'));
        }
        ABJ404_Solution_GuardedHooks::registerShutdownFunction(array(self::class, 'releaseLocksLeakedByThisRequest'));
    }

    /** Give one lease back and forget it once live ownership ends.
     *
     * @param array{key: string, lease: Lease, site: int|null} $held
     * @return bool Whether this call actually removed the row.
     */
    private static function releaseHeldLease(array $held): bool {
        $lease = $held['lease'];
        $released = ABJ404_Solution_NetworkLockScope::runAtSite($held['key'], $held['site'],
            static fn() => ABJ404_Solution_SharedLocks::release($lease), false);
        if ($released !== false) {
            unset(self::$heldThisRequest[$lease->token()]);
        }
        return $released === true;
    }

    /** Shutdown hook: release any lease this request took but never gave back.
     *
     * A fatal error, memory exhaustion or a request timeout ends the request without unwinding, so `finally` never
     * runs; PHP does still run shutdown functions, which makes this the one place the process that leaked a key can
     * return it before its lifetime ends.
     *
     * Public because register_shutdown_function() has to call it. It is idempotent, and RESUMABLE: each key leaves the
     * outstanding map individually, after its own row is gone, because PHP's LiteSpeed SAPI calls
     * php_request_shutdown() from inside its SIGTERM handler (lsapi_main.c:714-728), which fires the hooks again while
     * a pass may still be suspended mid-loop. A map emptied up front would leave that last pass with nothing to do.
     *
     * @return void
     */
    public static function releaseLocksLeakedByThisRequest() {
        // Snapshot the keys so a re-entrant pass that releases some of them cannot make this foreach skip one.
        foreach (array_keys(self::$heldThisRequest) as $token) {
            $held = self::$heldThisRequest[$token] ?? null;
            if ($held === null) {
                continue;
            }
            $key = $held['key'];
            try {
                if (self::releaseHeldLease($held)) {
                    $message = "Released a synchronization lock that this request acquired but had not given back (the "
                        . "request ended without reaching the release call: a fatal error, memory exhaustion or a timeout "
                        . "inside the critical section). Key: " . $key;
                    // The logging service may be gone at shutdown; the lock is already released, so only the report moves.
                    $logger = ABJ404_Solution_ServiceLocator::optional('logging');
                    if (is_object($logger) && method_exists($logger, 'warn')) {
                        $logger->warn($message);
                    } else {
                        abj404_logPhpFallback('fatal-handler-fallback', $message);
                    }
                }
            } catch (Throwable $e) {
                // Shutdown context: the logging service (or whatever fataled) may no longer be usable, so fall back to
                // the raw PHP error-log sink rather than losing the failure. The key stays outstanding on purpose, so
                // the second hook (or a re-entrant pass) can retry it.
                if (function_exists('abj404_logPhpFallback')) {
                    abj404_logPhpFallback('fatal-handler-fallback',
                        'Failed to release leaked synchronization lock ' . $key . ': ' . $e->getMessage());
                }
            }
        }
    }

    /**
     * @return string a random string of characters.
     * @throws Exception
     */
    function uniqidReal() {
        $bytes = null;
    	if (function_exists("random_bytes")) {
    	    try {
    		  $bytes = random_bytes(max(1, (int)ceil(13 / 2)));
    	    } catch (Exception $e) { // allow-silent-catch: random_bytes unavailable; fall through to openssl then uniqid
    	        $bytes = null;
    	    }
    	}

    	if ($bytes == null && function_exists("openssl_random_pseudo_bytes")) {
    	    try {
    		  $bytes = openssl_random_pseudo_bytes((int)ceil(13 / 2));
    	    } catch (Exception $e) { // allow-silent-catch: openssl fallback unavailable; fall through to uniqid
    	      $bytes = null;
    	    }
    	}

    	if ($bytes != null) {
    	    return bin2hex($bytes);
    	}
    	return uniqid("", true);
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SynchronizationUtils::class);
}
