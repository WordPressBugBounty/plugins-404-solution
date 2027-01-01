<?php
/** Execute bracketed and transaction SQL on the original physical MySQL session. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use mysqli;
use PDO;

/** @internal WordPress can reconnect and replay on a different session. */
final class NativeSession
{
    private object $wpdb;
    /** @var mysqli|PDO */
    private object $handle;
    private ?DatabaseError $rollbackOnly = null;
    private bool $wrote = false;

    /** Capture the existing connection. No second connection is opened. */
    public function __construct(object $wpdb, string $name)
    {
        $handle = $wpdb->dbh ?? $wpdb->pdo ?? null;
        if (!$handle instanceof mysqli && !($handle instanceof PDO && $handle->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql')) {
            $unsupported = DatabaseError::unclassified(
                $name,
                'DATABASE_TRANSACTION_UNSUPPORTED',
                'The database adapter does not expose a native MySQL session.',
                'Use a MySQL mysqli or PDO connection for this transaction.'
            );
            throw $unsupported;
        }
        $this->wpdb = $wpdb;
        $this->handle = $handle;
    }

    /** The checked wpdb read revives an idle connection and selects the primary on read-splitting drop-ins. */
    public static function pin(object $db, string $name): self
    {
        WpdbConnection::preferPrimary($db);
        WpdbConnection::query($db, $name, 'SELECT 1');
        return new self($db, $name);
    }

    /** The physical handle used by the scoped driver guard and routing checks. */
    public function handle(): object
    {
        return $this->handle;
    }

    /** Refuse further statements if a server abort may have ended the transaction. */
    public function assertUsable(object $wpdb, string $name): void
    {
        if ($this->rollbackOnly !== null) {
            throw $this->rollbackOnly;
        }
        if ($wpdb !== $this->wpdb || ($wpdb->dbh ?? $wpdb->pdo ?? null) !== $this->handle) {
            $this->rollbackOnly = ErrorClassifier::classify($name, 'Lost connection to the original database session.');
            throw $this->rollbackOnly;
        }
    }

    /** The server may already have rolled back this scope. Never write in autocommit after that. */
    public function observeFailure(DatabaseError $error): void
    {
        if (in_array($error->kind, [
            DatabaseError::DEADLOCK, DatabaseError::LOCK_WAIT_TIMEOUT, DatabaseError::CONNECTION_LOST, DatabaseError::OUT_OF_SYNC,
        ], true)) {
            $this->rollbackOnly = $this->rollbackOnly ?? $error;
        }
    }

    /** Refuse further statements after a failure that leaves the transaction in an unknown state. */
    public function poison(string $name): void
    {
        $this->rollbackOnly = $this->rollbackOnly ?? ErrorClassifier::classify($name, 'Lost connection to the original database session.');
    }

    /**
     * Prove the original server session still answers before WordPress runs a statement on it.
     * wpdb replays a statement on a NEW autocommit session after "server has gone away".
     * A SELECT, not DO: the SQLite translator refuses DO, and every driver reads the one result row.
     */
    public function probe(object $wpdb, string $name): void
    {
        $this->assertUsable($wpdb, $name);
        try {
            $this->query($name, 'SELECT 0');
        } catch (DatabaseError $error) {
            $this->observeFailure($error);
            $this->poison($name);
            throw $error;
        }
    }

    /** Open a savepoint so a joined scope can undo only its own writes. */
    public function savepoint(string $name): string
    {
        $savepoint = 'forethought_scope_' . bin2hex(random_bytes(8));
        $this->query($name, 'SAVEPOINT ' . $savepoint);
        return $savepoint;
    }

    /** Undo the writes made since $savepoint and drop it. A failure here leaves the whole transaction unusable. */
    public function rollbackTo(string $name, string $savepoint, bool $borrowed = false): void
    {
        if ($this->rollbackOnly !== null && (!$borrowed || $this->rollbackOnly->kind === DatabaseError::CONNECTION_LOST)) {
            // Owned transactions roll back the whole scope. A borrowed scope can still undo writes after a lock wait.
            return;
        }
        $rolledBack = false;
        try {
            $this->query($name, 'ROLLBACK TO SAVEPOINT ' . $savepoint);
            $rolledBack = true;
            $this->release($name, $savepoint);
        } catch (DatabaseError $error) {
            if ($borrowed && !$rolledBack && $error->driverCode === 1305) {
                // The server can discard the transaction and its savepoints on deadlock.
                return;
            }
            $this->observeFailure($error);
            $this->poison($name);
            throw $error;
        }
    }

    public function release(string $name, string $savepoint): void
    {
        $this->query($name, 'RELEASE SAVEPOINT ' . $savepoint);
    }

    /** Remember a checked write so the commit can clear stale write-blocking notices. */
    public function markWrite(): void
    {
        $this->wrote = true;
    }

    public function wrote(): bool
    {
        return $this->wrote;
    }

    /** START would commit an existing transaction on this session. Probe without ending it. */
    public function begin(string $name, string $sql, ?string $isolation = null): WriteResult
    {
        $savepoint = $this->probeSavepoint($name);
        if ($savepoint === null) {
            return $this->start($name, $sql, $isolation);
        }
        $this->release($name, $savepoint);
        $nested = DatabaseError::unclassified(
            $name,
            'DATABASE_TRANSACTION_NESTED',
            'A transaction is already active on this database session.',
            'Use the existing transaction instead of starting another one.'
        );
        throw $nested;
    }

    /** Leave a marker open in an active transaction so a caller can use it for a joined body. */
    public function probeSavepoint(string $name): ?string
    {
        $savepoint = $this->savepoint($name);
        try {
            $this->query($name, 'ROLLBACK TO SAVEPOINT ' . $savepoint);
        } catch (DatabaseError $error) {
            if ($error->driverCode === 1305) {
                return null;
            }
            throw $error;
        }
        return $savepoint;
    }

    /** Start on the probed session with the requested isolation for this transaction only. */
    public function start(string $name, string $sql, ?string $isolation): WriteResult
    {
        if ($isolation !== null) {
            $this->query($name, 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        }
        return $this->query($name, $sql)['write'];
    }

    /** @return array{rows: list<array<string, mixed>>, write: WriteResult, confirmed: bool} */
    public function query(string $name, string $sql): array
    {
        // prepare() can encode literal percent characters for the WordPress query filter.
        $sql = $this->wpdb->remove_placeholder_escape($sql);
        $this->checkText($name, $sql);
        return NativeDriver::run($this->handle, $name, $sql);
    }

    /** Use core's text check, including its table and connection charset rules. */
    private function checkText(string $name, string $sql): void
    {
        if (!$this->wpdb instanceof \wpdb) {
            return;
        }
        $valid = false;
        if (method_exists($this->wpdb, 'check_ascii') && method_exists($this->wpdb, 'strip_invalid_text_from_query')) {
            $check = \Closure::bind(function () use ($name, $sql): ?bool {
                if ($this->check_ascii($sql)) {
                    return null;
                }
                try {
                    return WpdbConnection::scope($this, $name, fn () => $this->strip_invalid_text_from_query($sql)) === $sql;
                } finally {
                    // The checked scope snapshots the metadata diagnostics before flush clears them.
                    $this->flush();
                }
            }, $this->wpdb, get_class($this->wpdb));
            $valid = $check();
        }
        if ($valid === false) {
            $refused = ErrorClassifier::classify($name, 'Could not perform query because it contains invalid data.');
            throw $refused;
        }
        if ($valid === true) {
            // Metadata queries can reconnect. ASCII rollback and restore never go through this path.
            $this->assertUsable($this->wpdb, $name);
        }
    }
}
