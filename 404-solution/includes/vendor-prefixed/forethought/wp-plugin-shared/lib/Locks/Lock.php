<?php
/** Ownership fence for a held lock, whether it is a session lock or a lease row. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Database;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\ServerInteger;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

final class Lock
{
    private Database $database;
    private string $name;
    private ?string $sqlName;
    private ?Lease $lease;
    private bool $borrowed;
    /** SQL expression of a second session lock this hold also owns: the name a published release takes. */
    private ?string $previous = null;

    private function __construct(Database $database, string $name, ?string $sqlName, ?Lease $lease, bool $borrowed)
    {
        $this->database = $database;
        $this->name = $name;
        $this->sqlName = $sqlName;
        $this->lease = $lease;
        $this->borrowed = $borrowed;
    }

    /**
     * The runner supplies the SQL expression naming a session lock: sqlName() of its own, or `previous`.
     *
     * A runner that a request loaded before an update passes the bare physical name instead. That is `namespace:hash`,
     * which is never an SQL expression, so it is quoted here.
     *
     * @internal
     */
    public static function session(Database $database, string $name, string $sqlName, bool $borrowed = false): self
    {
        if (preg_match('/^[a-z0-9_]{1,15}:[0-9a-f]{48}$/D', $sqlName) === 1) {
            $sqlName = self::sqlName($sqlName);
        }
        return new self($database, $name, $sqlName, null, $borrowed);
    }

    /** @internal The runner supplies the lease row that excludes on a cluster, where named locks are refused or node-local. */
    public static function leased(Database $database, string $name, Lease $lease, bool $borrowed = false): self
    {
        return new self($database, $name, null, $lease, $borrowed);
    }

    /** @internal This hold, which also owns the session lock named by $sqlName: both are then required. */
    public function alsoHolding(string $sqlName): self
    {
        $both = clone $this;
        $both->previous = $sqlName;
        return $both;
    }

    /** @internal The logical name. */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * The SQL expression that names a session lock, the same text for acquiring, checking and releasing it.
     *
     * A bare string literal takes the character set of the statement's context: the connection's for a statement sent
     * directly, another for one a transaction runs through PREPARE from a binary variable. MariaDB keys a lock by the
     * name's character set as well as its text, so a lock taken in one context was invisible to IS_USED_LOCK in the
     * other, and every write guarded by predicate() inside such a transaction stored nothing (MariaDB 11.8). The name
     * is ASCII by construction, so pinning it to ascii loses nothing and makes every context key the lock alike.
     *
     * @internal
     */
    public static function sqlName(string $physical): string
    {
        return "CONVERT('{$physical}' USING ascii)";
    }

    /** Whether the hold reused live exclusion from an active scope of the same logical name when its callback began. */
    public function isBorrowed(): bool
    {
        return $this->borrowed;
    }

    /**
     * SQL condition for a write that requires ownership.
     *
     * On a session lock it holds on the connection executing the write. Under a lease it holds while the lease row is
     * still this holder's and unexpired, read by the write's own statement. A hold that also owns a previous release's
     * name requires both.
     */
    public function predicate(): string
    {
        $own = $this->lease !== null ? $this->lease->condition() : self::owned((string) $this->sqlName);
        return $this->previous === null ? $own : '(' . $own . ' AND ' . self::owned($this->previous) . ')';
    }

    /** Throw LOCK_LOST when the lock is no longer held: the session ended, or the lease expired or was taken over. */
    public function assertHeld(): void
    {
        if ($this->lease !== null) {
            // The lease is read as a row, so only a previous release's name is left to ask the session for.
            $held = $this->lease->isLive() && ($this->previous === null || $this->confirms(self::owned($this->previous)));
        } else {
            $held = $this->confirms($this->predicate());
        }
        if (!$held) {
            throw new PackageError('LOCK_LOST', \esc_html($this->name), 'The current session no longer holds the lock.',
                'Stop the protected work and check whether the database reconnected, the lock was released, or the lease expired.');
        }
    }

    /** Held only on MySQL's own 1: a cast would read a float 1.0 or a boolean true as held. */
    private function confirms(string $condition): bool
    {
        $row = $this->database->row('lock.fence', 'SELECT ' . $condition . ' AS held', ['primary' => true]);
        return ServerInteger::exact($row['held'] ?? null) === '1';
    }

    private static function owned(string $sqlName): string
    {
        return "IS_USED_LOCK({$sqlName}) = CONNECTION_ID()";
    }
}
