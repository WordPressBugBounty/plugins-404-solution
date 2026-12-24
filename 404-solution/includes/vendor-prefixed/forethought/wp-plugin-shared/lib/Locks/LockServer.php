<?php
/** What the primary database server tells the lock job: its version limits, whether its holds are leased and its lock names. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Engine;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner as DatabaseRunner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\WpdbConnection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use WeakReference;

/**
 * Reads and caches the facts of the primary connection that decide how a hold is taken, and builds the physical
 * name a hold takes on it.
 *
 * @internal
 */
final class LockServer
{
    /** Read the primary connection only. */
    public const PRIMARY = ['primary' => true];

    private LocksSection $config;
    private DatabaseRunner $database;
    /** @var array<int, array{WeakReference, WeakReference, bool}> Connection, its session handle, leased. */
    private array $connections = [];

    /** Bind the checked database job. No query runs here. */
    public function __construct(LocksSection $config, DatabaseRunner $database)
    {
        $this->config = $config;
        $this->database = $database;
    }

    /** Whether one session can hold two names; before MySQL 5.7.5 and MariaDB 10.0.2 a second drops the first. */
    public function keepsSeveralNames(): bool
    {
        $version = $this->database->version();
        $mariaDb = stripos($version, 'MariaDB') !== false;
        $release = $mariaDb && strpos($version, '5.5.5-') === 0 ? substr($version, 6) : $version;
        return preg_match('/^(\d+\.\d+\.\d+)/', $release, $match) === 1
            && version_compare($match[1], $mariaDb ? '10.0.2' : '5.7.5', '>=');
    }

    public function physicalName(string $name, string $database, bool $multiple): string
    {
        $site = $database . "\0" . WpdbConnection::current('lock.database')->prefix;
        $namespace = $multiple ? $this->config->namespace : 'forethought';
        $key = $multiple ? $site . "\0" . $name : $site;
        return $namespace . ':' . substr(hash('sha256', $key), 0, 48);
    }

    /**
     * The selected database for this hold and whether the connection's holds are leased, cached per connection.
     *
     * A hold is leased (an option-row lease, not a named lock) where a named lock cannot exclude. A cluster reports
     * wsrep_on = ON: Percona refuses GET_LOCK (error 1105) and Galera keeps it on one node. SQLite has no CONNECTION_ID or
     * IS_USED_LOCK, and its GET_LOCK is a stub that answers 1 and never excludes. SHOW VARIABLES answers with no row on a
     * server that has no such variable, where SELECT @@wsrep_on would be an error. The value is the session's: with wsrep_on
     * OFF the node does not replicate this session's writes. SQLite is named by Engine, so its read is skipped.
     *
     * @return array{string, bool}
     */
    public function facts(object $db, string $name): array
    {
        // The selected database can change between holds on the same connection.
        $row = $this->database->row('lock.database', 'SELECT DATABASE() AS database_name', self::PRIMARY);
        // A schema name is text; a cast would scope the lock under '1' for a boolean true.
        $database = $row['database_name'] ?? null;
        if (!is_string($database) || $database === '') {
            throw new PackageError('LOCK_UNAVAILABLE', \esc_html($name), 'The primary session did not name a selected database.',
                'Select the WordPress database before holding a lock.');
        }
        $id = spl_object_id($db);
        $cached = $this->connections[$id] ?? null;
        if ($cached !== null && $cached[0]->get() === $db && $cached[1]->get() === self::sessionIdentity($db)) {
            return [$database, $cached[2]];
        }
        $leased = Engine::isSqlite($db)
            || $this->clusterAnswer($this->database->row('lock.cluster', "SHOW VARIABLES LIKE 'wsrep\\_on'", self::PRIMARY), $name);
        $this->connections[$id] = [WeakReference::create($db), WeakReference::create(self::sessionIdentity($db)), $leased];
        return [$database, $leased];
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
}
