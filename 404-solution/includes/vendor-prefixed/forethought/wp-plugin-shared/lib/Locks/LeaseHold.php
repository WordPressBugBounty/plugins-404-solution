<?php
/** Exclusion for hold() on a Galera or Percona XtraDB Cluster server, through a lease row instead of a named lock. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner as DatabaseRunner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\WpdbConnection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/**
 * GET_LOCK cannot exclude on a multi-primary cluster: Percona XtraDB Cluster refuses it in its default ENFORCING mode,
 * and on MariaDB Galera the lock lives on one node, so two requests on two nodes both hold it. A row write is
 * replicated, and the cluster certifies concurrent writes of one row so exactly one wins on every node, which is the
 * compare-and-swap lease() already uses. SQLite has no named locks either (its GET_LOCK is a stub). This class holds the
 * named scope on such a lease for the length of the body.
 *
 * The cost against a session lock is the lease's lifetime: a request killed without running shutdown leaves the name
 * busy until its ttl, and a body that outlives its ttl loses exclusion (reported at release, refused by the fence).
 *
 * @internal
 */
final class LeaseHold
{
    private LocksSection $config;
    private DatabaseRunner $database;
    private Log $log;
    private Capture $capture;
    /** @var callable(string, string, string): void Write an event once per name and request. */
    private $logOnce;
    /** @var callable(): void Make sure releaseLeaks() runs at shutdown. */
    private $armShutdown;
    /** @var array<string, Lease> Scopes of this request by site table and logical name, for re-entry and borrowing. */
    private array $active = [];
    /** @var array<int, array{Lease, string}> Leases whose release has not been confirmed, with their logical names, for shutdown. */
    private array $unreleased = [];

    /**
     * @param callable(string, string, string): void $logOnce
     * @param callable(): void $armShutdown
     */
    public function __construct(LocksSection $config, DatabaseRunner $database, Log $log, Capture $capture, callable $logOnce, callable $armShutdown)
    {
        $this->armShutdown = $armShutdown;
        $this->config = $config;
        $this->database = $database;
        $this->log = $log;
        $this->capture = $capture;
        $this->logOnce = $logOnce;
    }

    /**
     * Run $body while this request holds the name's lease row, or return busy after waiting.
     *
     * @param callable(Lock): mixed $body
     */
    public function hold(string $name, callable $body, int $wait, bool $reentrant, int $ttl): Held
    {
        $db = WpdbConnection::current('lock.lease');
        $scope = $db->prefix . "\0" . $name;
        $nested = $this->active[$scope] ?? null;
        if ($nested !== null && !$reentrant) {
            $this->capture->report('LOCK_REENTERED', ['name' => $name]);
            throw new PackageError('LOCK_REENTERED', \esc_html($name), 'The lock scope refuses re-entry.',
                'Reuse the outer scope instead of holding the same name again.');
        }
        // A borrow is decided on the server at this moment, as a session lock's is: a lost outer lease acquires anew.
        if ($nested !== null && $nested->isLive()) {
            return new Held($name, [$body(Lock::leased($this->database, $name, $nested, true))]);
        }
        $lease = $this->acquire($name, $wait, $ttl);
        if ($lease === null) {
            ($this->logOnce)('info', 'lock.busy', $name);
            return new Held($name, []);
        }
        ($this->logOnce)('info', 'lock.lease_backed', $name);
        $this->active[$scope] = $lease;
        $owner = $this->track($lease, $name);
        try {
            return new Held($name, [$body(Lock::leased($this->database, $name, $lease))]);
        } finally {
            if (($this->active[$scope] ?? null) === $lease) {
                unset($this->active[$scope]);
            }
            $this->release($owner);
        }
    }

    /** Release every lease whose release was never confirmed: a fatal error skipped `finally`, or the release failed. */
    public function releaseLeaks(): void
    {
        foreach ($this->unreleased as $owner => [, $name]) {
            $this->release($owner);
            $this->log->write('warning', 'lock.leaked', ['name' => $name]);
        }
    }

    private function acquire(string $name, int $wait, int $ttl): ?Lease
    {
        $optionName = $this->config->namespace . '~hold~' . $name;
        // Quarter-second polls: the wait is whole seconds, and each poll is two cheap statements.
        for ($poll = 0; ; $poll++) {
            $lease = Lease::take($this->database, $this->capture, $name, $optionName, $ttl, null,
                fn () => ($this->logOnce)('warning', 'lease.unreadable', $name));
            if ($lease !== null || $poll >= $wait * 4) {
                return $lease;
            }
            usleep(250000);
        }
    }

    private function track(Lease $lease, string $name): int
    {
        ($this->armShutdown)();
        $this->unreleased[] = [$lease, $name];
        return array_key_last($this->unreleased);
    }

    /** Release, never replacing the body's value or throwable; a lost lease is reported by the lease itself. */
    private function release(int $owner): void
    {
        [$lease, $name] = $this->unreleased[$owner];
        try {
            $lease->release();
            unset($this->unreleased[$owner]);
        } catch (Throwable $cause) {
            // Kept for shutdown, which tries again.
            Diagnostic::write(new PackageError('LOCK_RELEASE_FAILED', \esc_html($name), 'Could not complete lock cleanup.',
                'Check the release statement and database session.', $cause));
        }
    }
}
