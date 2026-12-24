<?php
/** Coordinate scoped named locks and admit option-row leases. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Engine;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner as DatabaseRunner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\ServerInteger;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\WpdbConnection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class Runner implements Locks
{
    private const ACQUIRE = ['primary' => true, 'expect' => [DatabaseError::DEADLOCK]];
    /** A refusal of the call itself has no kind of its own, so it must reach acquire() without being reported. */
    private const ACQUIRE_OR_REFUSED = ['primary' => true, 'expect' => [DatabaseError::DEADLOCK, DatabaseError::UNKNOWN]];
    /** Percona XtraDB Cluster's answer to GET_LOCK under pxc_strict_mode ENFORCING or MASTER. */
    private const REFUSED_BY_CLUSTER = 1105;

    private LocksSection $config;
    private DatabaseRunner $database;
    private Log $log;
    private Capture $capture;
    private LeaseHold $leases;
    private LockServer $server;
    /** @var array<string, true> Active logical scopes for re-entry checks and borrow status. */
    private array $active = [];
    /** @var array<int, array{string, string, string}> Name, SQL lock name and acquired session for cleanup. */
    private array $unreleased = [];
    /** @var array<string, array<string, true>> */
    private array $logged = [];
    private bool $shutdownRegistered = false;

    /** Bind the current runtime's checked database job and diagnostic sinks. */
    public function __construct(LocksSection $config, DatabaseRunner $database, Log $log, Capture $capture)
    {
        $this->config = $config;
        $this->database = $database;
        $this->log = $log;
        $this->capture = $capture;
        $this->server = new LockServer($config, $database);
        $this->leases = new LeaseHold($config, $database, $log, $capture, fn (string $level, string $event, string $name) => $this->logOnce($level, $event, $name),
            fn () => $this->armShutdown());
    }

    public function hold(string $name, callable $body, array $options = []): Held
    {
        LockArguments::validateName($name);
        [$wait, $reentrant, $ttl, $previous] = LockArguments::holdOptions($name, $options);
        $db = WpdbConnection::current('lock.database');
        [$database, $leased] = $this->server->facts($db, $name);
        if ($previous !== null && Engine::isSqlite($db)) {
            // SQLite has no named locks, so no published release can hold its name there: the lease alone excludes.
            $previous = null;
        }
        $severalNames = !$leased && $this->server->keepsSeveralNames();
        if ($previous !== null && !$leased && !$severalNames) {
            // One name per session: the previous release's alone excludes both releases, and a second would drop it.
            return $this->sessionHold($name, $previous, $wait, $reentrant,
                fn (bool $borrowed) => $body(Lock::session($this->database, $name, $previous, $borrowed)));
        }
        // Where both can be held, the package's own exclusion is outer and the previous release's name is inner.
        $inside = $previous === null ? $body
            : fn (Lock $lock): Held => $this->besidePrevious($lock, $previous, $wait, $body, $leased);
        if ($leased) {
            $held = $this->leases->hold($name, $inside, $wait, $reentrant, $ttl);
        } else {
            $sqlName = Lock::sqlName($this->server->physicalName($name, $database, $severalNames));
            $held = $this->sessionHold($name, $sqlName, $wait, $reentrant,
                fn (bool $borrowed) => $inside(Lock::session($this->database, $name, $sqlName, $borrowed)));
        }
        // The inner hold's own outcome says whether the body ran: the previous name may have been busy.
        return $previous !== null && $held->acquired() ? $held->value() : $held;
    }

    /**
     * Run $body while this session also holds the name a published release takes, or return busy.
     *
     * A cluster node that refuses GET_LOCK refuses the published release's call too, so nothing of that release's can
     * be running under its name, and the lease alone excludes. A timeout is busy there as anywhere.
     *
     * @param callable(Lock): mixed $body
     */
    private function besidePrevious(Lock $lock, string $previous, int $wait, callable $body, bool $leased): Held
    {
        return $this->sessionHold($lock->name(), $previous, $wait, true,
            fn () => $body($lock->alsoHolding($previous)),
            $leased ? fn () => $body($lock) : null);
    }

    /**
     * Run $body while this session holds the lock that $sqlName names, or return busy.
     *
     * @param callable(bool): mixed $body Told whether the hold was borrowed from an active scope.
     * @param (callable(): mixed)|null $refused Runs instead where a cluster node refuses the call itself.
     */
    private function sessionHold(
        string $name, string $sqlName, int $wait, bool $reentrant, callable $body, ?callable $refused = null
    ): Held {
        $row = $this->acquire($name, $sqlName, $wait, $refused !== null);
        if ($refused !== null && $row === null) {
            return new Held($name, [$refused()]);
        }
        // Only MySQL's own answers decide: a cast would read a float 1.0 or a boolean true as held and 0.0 as busy.
        $state = ServerInteger::exact($row['state'] ?? null);
        if ($state === '0') {
            $this->logOnce('info', 'lock.busy', $name);
            return new Held($name, []);
        }

        $session = ServerInteger::exact($row['session'] ?? null);
        if (($state !== '1' && $state !== '2') || $session === null) {
            throw new PackageError('LOCK_UNAVAILABLE', \esc_html($name), 'The database did not confirm ownership in lock.acquire.',
                'Check the primary database connection and its named-lock support.');
        }
        $scope = $sqlName . "\0" . $name;
        $nested = isset($this->active[$scope]);
        $borrowed = $state === '2' && $nested;
        if ($borrowed && !$reentrant) {
            $this->capture->report('LOCK_REENTERED', ['name' => $name]);
            throw new PackageError('LOCK_REENTERED', \esc_html($name), 'The lock scope refuses re-entry.',
                'Reuse the outer scope instead of holding the same name again.');
        }
        $this->active[$scope] = true;
        $owner = $state === '1' ? $this->track($name, $sqlName, $session) : null;
        try {
            return new Held($name, [$body($borrowed)]);
        } finally {
            if (!$nested) {
                unset($this->active[$scope]);
            }
            if ($owner !== null) {
                $this->release($owner);
            }
        }
    }

    public function lease(string $name, int $ttlSeconds, ?string $token = null): ?Lease
    {
        LockArguments::validateName($name);
        if ($this->config->leasePrefix === null) {
            throw new PackageError('LOCK_OPTION_INVALID', \esc_html($name), 'The locks job has no lease prefix.',
                'Configure locks.leasePrefix before taking a lease.');
        }
        return Lease::take($this->database, $this->capture, $name, $this->config->leasePrefix . $name, $ttlSeconds, $token,
            fn () => $this->logOnce('warning', 'lease.unreadable', $name));
    }

    /**
     * One statement that borrows a lock this session already holds or waits for it.
     *
     * @return array<string, mixed>|null With $mayBeRefused, null when the cluster node refused the call.
     */
    private function acquire(string $name, string $sqlName, int $wait, bool $mayBeRefused): ?array
    {
        $sql = "SELECT IF(IS_USED_LOCK($sqlName) = CONNECTION_ID(), 2, GET_LOCK($sqlName, $wait)) AS state,"
            . ' CONNECTION_ID() AS session';
        try {
            // A statement that answers without a row is no refusal; it is left for the caller to reject.
            return $this->database->row('lock.acquire', $sql, $mayBeRefused ? self::ACQUIRE_OR_REFUSED : self::ACQUIRE)
                ?? [];
        } catch (DatabaseError $error) {
            if ($error->kind === DatabaseError::DEADLOCK) {
                return ['state' => '0'];
            }
            if ($mayBeRefused && $error->driverCode === self::REFUSED_BY_CLUSTER) {
                $this->logOnce('info', 'lock.previous_refused', $name);
                return null;
            }
            if ($mayBeRefused && $error->kind === DatabaseError::UNKNOWN) {
                // Expecting a kind skips the database job's own record of it, so record what is not a refusal here.
                $this->log->write('error', 'lock.previous_failed', ['name' => $name, 'code' => $error->driverCode]);
            }
            throw $error;
        }
    }

    private function track(string $name, string $sqlName, string $session): int
    {
        $this->armShutdown();
        $this->unreleased[] = [$name, $sqlName, $session];
        return array_key_last($this->unreleased);
    }

    /** Release the locks of a request that ended without running its `finally` blocks, once, at shutdown. */
    private function armShutdown(): void
    {
        if (!$this->shutdownRegistered) {
            register_shutdown_function(fn () => $this->releaseLeaks());
            $this->shutdownRegistered = true;
        }
    }

    private function release(int $owner): void
    {
        [$name, $sqlName, $session] = $this->unreleased[$owner];
        try {
            $row = $this->database->row('lock.release',
                "SELECT CONNECTION_ID() AS session, RELEASE_LOCK({$sqlName}) AS released", LockServer::PRIMARY);
            unset($this->unreleased[$owner]);
            $releasedOn = ServerInteger::exact($row['session'] ?? null);
            if ($releasedOn !== null && $releasedOn !== $session) {
                $this->log->write('warning', 'lock.lost', ['name' => $name]);
            } elseif ($releasedOn === null || ServerInteger::exact($row['released'] ?? null) !== '1') {
                $this->capture->report('LOCK_LOST', ['name' => $name]);
            }
        } catch (Throwable $cause) {
            // Keep an unconfirmed release for shutdown without replacing the body's throwable or value.
            Diagnostic::write(new PackageError('LOCK_RELEASE_FAILED', \esc_html($name), 'Could not complete lock cleanup.',
                'Check the release statement and database session.', $cause));
        }
    }

    /** @internal Release every session lock and lease whose release was never confirmed; called at shutdown. */
    public function releaseLeaks(): void
    {
        $this->leases->releaseLeaks();
        foreach ($this->unreleased as $owner => [$name]) {
            $this->release($owner);
            $this->log->write('warning', 'lock.leaked', ['name' => $name]);
        }
    }

    private function logOnce(string $level, string $event, string $name): void
    {
        if (!isset($this->logged[$event][$name])) {
            $this->logged[$event][$name] = true;
            $this->log->write($level, $event, ['name' => $name]);
        }
    }
}
