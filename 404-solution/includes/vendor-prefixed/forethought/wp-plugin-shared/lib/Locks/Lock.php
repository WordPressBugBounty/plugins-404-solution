<?php
/** Ownership fence for a held lock, whether it is a session lock or a lease row. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\Database;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\ServerInteger;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

final class Lock
{
    private Database $database;
    private string $name;
    private ?string $physical;
    private ?Lease $lease;

    private function __construct(Database $database, string $name, ?string $physical, ?Lease $lease)
    {
        $this->database = $database;
        $this->name = $name;
        $this->physical = $physical;
        $this->lease = $lease;
    }

    /** @internal The runner supplies a validated, lowercase physical name of a session lock. */
    public static function session(Database $database, string $name, string $physical): self
    {
        return new self($database, $name, $physical, null);
    }

    /** @internal The runner supplies the lease row that excludes on a cluster, where named locks are refused or node-local. */
    public static function leased(Database $database, string $name, Lease $lease): self
    {
        return new self($database, $name, null, $lease);
    }

    /**
     * SQL condition for a write that requires ownership.
     *
     * On a session lock it holds on the connection executing the write. Under a lease it holds while the lease row is
     * still this holder's and unexpired, read by the write's own statement.
     */
    public function predicate(): string
    {
        return $this->lease !== null ? $this->lease->condition() : "IS_USED_LOCK('{$this->physical}') = CONNECTION_ID()";
    }

    /** Throw LOCK_LOST when the lock is no longer held: the session ended, or the lease expired or was taken over. */
    public function assertHeld(): void
    {
        if ($this->lease !== null) {
            $held = $this->lease->isLive();
        } else {
            $row = $this->database->row('lock.fence', 'SELECT ' . $this->predicate() . ' AS held', ['primary' => true]);
            // Held only on MySQL's own 1: a cast would read a float 1.0 or a boolean true as held.
            $held = ServerInteger::exact($row['held'] ?? null) === '1';
        }
        if (!$held) {
            throw new PackageError('LOCK_LOST', \esc_html($this->name), 'The current session no longer holds the lock.',
                'Stop the protected work and check whether the database reconnected, the lock was released, or the lease expired.');
        }
    }
}
