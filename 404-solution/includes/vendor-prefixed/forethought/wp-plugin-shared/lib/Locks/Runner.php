<?php
/** Coordinate scoped named locks and admit option-row leases. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner as DatabaseRunner;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\ServerInteger;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\WpdbConnection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;
use WeakReference;

/** @internal */
final class Runner implements Locks
{
    private const PRIMARY = ['primary' => true];
    private const ACQUIRE = ['primary' => true, 'expect' => [DatabaseError::DEADLOCK]];

    private LocksSection $config;
    private DatabaseRunner $database;
    private Log $log;
    private Capture $capture;
    private LeaseHold $leases;
    /** @var array<int, array{WeakReference, WeakReference, string, bool}> Connection, its session handle, database name, cluster. */
    private array $connections = [];
    /** @var array<string, true> Logical scopes, including borrows, for re-entry checks only. */
    private array $active = [];
    /** @var array<int, array{string, string, string}> Name, physical name and acquired session for cleanup. */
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
        $this->leases = new LeaseHold($config, $database, $log, $capture, fn (string $level, string $event, string $name) => $this->logOnce($level, $event, $name),
            fn () => $this->armShutdown());
    }

    public function hold(string $name, callable $body, array $options = []): Held
    {
        self::validateName($name);
        [$wait, $reentrant, $ttl] = self::holdOptions($name, $options);
        [$database, $cluster] = $this->connectionFacts(WpdbConnection::current('lock.database'), $name);
        if ($cluster) {
            return $this->leases->hold($name, $body, $wait, $reentrant, $ttl);
        }
        $physical = $this->physicalName($name, $database);
        $row = $this->acquire($physical, $wait);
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
        $scope = $physical . "\0" . $name;
        $nested = isset($this->active[$scope]);
        if ($state === '2' && $nested && !$reentrant) {
            $this->capture->report('LOCK_REENTERED', ['name' => $name]);
            throw new PackageError('LOCK_REENTERED', \esc_html($name), 'The lock scope refuses re-entry.',
                'Reuse the outer scope instead of holding the same name again.');
        }
        $this->active[$scope] = true;
        $owner = $state === '1' ? $this->track($name, $physical, $session) : null;
        try {
            return new Held($name, [$body(Lock::session($this->database, $name, $physical))]);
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
        self::validateName($name);
        if ($this->config->leasePrefix === null) {
            throw new PackageError('LOCK_OPTION_INVALID', \esc_html($name), 'The locks job has no lease prefix.',
                'Configure locks.leasePrefix before taking a lease.');
        }
        return Lease::take($this->database, $this->capture, $name, $this->config->leasePrefix . $name, $ttlSeconds, $token,
            fn () => $this->logOnce('warning', 'lease.unreadable', $name));
    }

    /** @return array<string, mixed>|null */
    private function acquire(string $physical, int $wait): ?array
    {
        $sql = "SELECT IF(IS_USED_LOCK('$physical') = CONNECTION_ID(), 2, GET_LOCK('$physical', $wait)) AS state,"
            . ' CONNECTION_ID() AS session';
        try {
            return $this->database->row('lock.acquire', $sql, self::ACQUIRE);
        } catch (DatabaseError $error) {
            if ($error->kind === DatabaseError::DEADLOCK) {
                return ['state' => '0'];
            }
            throw $error;
        }
    }

    private function track(string $name, string $physical, string $session): int
    {
        $this->armShutdown();
        $this->unreleased[] = [$name, $physical, $session];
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
        [$name, $physical, $session] = $this->unreleased[$owner];
        try {
            $row = $this->database->row('lock.release',
                "SELECT CONNECTION_ID() AS session, RELEASE_LOCK('$physical') AS released", self::PRIMARY);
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

    private function physicalName(string $name, string $database): string
    {
        $site = $database . "\0" . WpdbConnection::current('lock.database')->prefix;
        $version = $this->database->version();
        $mariaDb = stripos($version, 'MariaDB') !== false;
        $release = $mariaDb && strpos($version, '5.5.5-') === 0 ? substr($version, 6) : $version;
        $multiple = preg_match('/^(\d+\.\d+\.\d+)/', $release, $match) === 1
            && version_compare($match[1], $mariaDb ? '10.0.2' : '5.7.5', '>=');
        $namespace = $multiple ? $this->config->namespace : 'forethought';
        $key = $multiple ? $site . "\0" . $name : $site;
        return $namespace . ':' . substr(hash('sha256', $key), 0, 48);
    }

    /**
     * The selected database and whether the server is a Galera or Percona XtraDB Cluster node, read once per connection.
     *
     * Both report wsrep_on = ON, and there a named lock cannot exclude: Percona refuses it (error 1105) and Galera keeps
     * it on one node. SHOW VARIABLES answers with no row on a server that has no such variable, where SELECT @@wsrep_on
     * would be an error. The value is the session's: with wsrep_on OFF the node does not replicate this session's writes.
     *
     * @return array{string, bool}
     */
    private function connectionFacts(object $db, string $name): array
    {
        $id = spl_object_id($db);
        $cached = $this->connections[$id] ?? null;
        if ($cached !== null && $cached[0]->get() === $db && $cached[1]->get() === self::sessionIdentity($db)) {
            return [$cached[2], $cached[3]];
        }
        $row = $this->database->row('lock.database', 'SELECT DATABASE() AS database_name', self::PRIMARY);
        // A schema name is text; a cast would scope the lock under '1' for a boolean true.
        $database = $row['database_name'] ?? null;
        if (!is_string($database) || $database === '') {
            throw new PackageError('LOCK_UNAVAILABLE', \esc_html($name), 'The primary session did not name a selected database.',
                'Select the WordPress database before holding a lock.');
        }
        $cluster = $this->clusterAnswer($this->database->row('lock.cluster', "SHOW VARIABLES LIKE 'wsrep\\_on'", self::PRIMARY), $name);
        $this->connections[$id] = [WeakReference::create($db), WeakReference::create(self::sessionIdentity($db)), $database, $cluster];
        return [$database, $cluster];
    }

    /** @param array<string, mixed>|null $row */
    private function clusterAnswer(?array $row, string $name): bool
    {
        if ($row === null) {
            return false;
        }
        $value = $row['Value'] ?? null;
        $answer = is_string($value) ? strtoupper($value) : null;
        if ($answer !== 'ON' && $answer !== 'OFF') {
            throw new PackageError('LOCK_UNAVAILABLE', \esc_html($name), 'The database did not say whether it replicates writes to a cluster.',
                'Check the wsrep_on variable of the primary database connection.');
        }
        return $answer === 'ON';
    }

    private static function sessionIdentity(object $db): object
    {
        $handle = $db->dbh ?? $db->pdo ?? null;
        return is_object($handle) ? $handle : $db;
    }

    private function logOnce(string $level, string $event, string $name): void
    {
        if (!isset($this->logged[$event][$name])) {
            $this->logged[$event][$name] = true;
            $this->log->write($level, $event, ['name' => $name]);
        }
    }

    private static function validateName(string $name): void
    {
        if (preg_match('/^[a-z0-9_.:-]{1,64}$/D', $name) !== 1) {
            throw new PackageError('LOCK_NAME_INVALID', \esc_html($name), 'The logical lock name is invalid.',
                'Use 1 to 64 lowercase letters, digits, underscores, dots, colons or hyphens.');
        }
    }

    /** @return array{int, bool, int} Wait seconds, whether re-entry borrows, lease lifetime where a lease excludes. */
    private static function holdOptions(string $name, array $options): array
    {
        $defaults = ['wait' => 2, 'reentrant' => true, 'ttl' => 120];
        if (array_diff_key($options, $defaults) !== []) {
            throw new PackageError('LOCK_OPTION_UNKNOWN', \esc_html($name), 'A named-lock option is unrecognized.',
                'Use only wait, reentrant and ttl.');
        }
        $options += $defaults;
        // The ttl is checked on every server, so a bad value fails where it is written and not only on a cluster.
        if (!is_int($options['wait']) || $options['wait'] < 0 || $options['wait'] > 10 || !is_bool($options['reentrant'])
            || !is_int($options['ttl']) || $options['ttl'] < 1 || $options['ttl'] > 3600) {
            throw new PackageError('LOCK_OPTION_INVALID', \esc_html($name), 'The wait, reentrant or ttl lock option is invalid.',
                'Use 0 to 10 whole seconds for wait, a boolean for reentrant and 1 to 3600 whole seconds for ttl.');
        }
        return [$options['wait'], $options['reentrant'], $options['ttl']];
    }
}
