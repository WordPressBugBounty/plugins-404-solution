<?php
/** Execute transaction SQL on the original physical MySQL session. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database;

use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use PDO;
use PDOException;
use PDOStatement;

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
            throw DatabaseError::unclassified(
                \esc_html($name),
                'DATABASE_TRANSACTION_UNSUPPORTED',
                'The database adapter does not expose a native MySQL session.',
                'Use a MySQL mysqli or PDO connection for this transaction.'
            );
        }
        $this->wpdb = $wpdb;
        $this->handle = $handle;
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
        $this->rollbackOnly = $this->rollbackOnly ?? ErrorClassifier::classify(\esc_html($name), 'Lost connection to the original database session.');
    }

    /**
     * Prove the original server session still answers before WordPress runs a statement on it.
     * wpdb replays a statement on a NEW autocommit session after "server has gone away".
     */
    public function probe(object $wpdb, string $name): void
    {
        $this->assertUsable($wpdb, $name);
        try {
            $this->query($name, 'DO 0');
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
        throw DatabaseError::unclassified(
            \esc_html($name),
            'DATABASE_TRANSACTION_NESTED',
            'A transaction is already active on this database session.',
            'Use the existing transaction instead of starting another one.'
        );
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

    /** @return array{rows: list<array<string, mixed>>, write: WriteResult} */
    public function query(string $name, string $sql): array
    {
        // prepare() can encode literal percent characters for the WordPress query filter.
        $sql = $this->wpdb->remove_placeholder_escape($sql);
        try {
            return $this->handle instanceof mysqli ? $this->mysqliQuery($name, $sql) : $this->pdoQuery($name, $sql);
        } catch (mysqli_sql_exception $error) {
            $state = $this->handle instanceof mysqli ? mysqli_sqlstate($this->handle) : null;
            // The classifier reads the driver text and emits a fixed summary.
            $classified = ErrorClassifier::classify(\esc_html($name), $error->getMessage(), (int) $error->getCode(), $state);
            throw $classified;
        } catch (PDOException $error) {
            $classified = self::pdoError(\esc_html($name), $error->errorInfo ?? [], $error->getMessage());
            throw $classified;
        } catch (\Error $error) {
            // A closed mysqli object throws an Error instead of providing diagnostics.
            throw ErrorClassifier::classify(\esc_html($name), 'Lost connection to the native database session.');
        }
    }

    /** @return array{rows: list<array<string, mixed>>, write: WriteResult} */
    private function mysqliQuery(string $name, string $sql): array
    {
        /** @var mysqli $handle */
        $handle = $this->handle;
        $result = WpdbConnection::withoutMysqliErrorWarnings(static fn () => @$handle->query($sql));
        if ($result === false) {
            // The classifier reads the driver text and emits a fixed summary.
            $classified = ErrorClassifier::classify(\esc_html($name), $handle->error, $handle->errno ?: null, $handle->sqlstate);
            throw $classified;
        }
        $rows = [];
        if ($result instanceof mysqli_result) {
            while ($row = $result->fetch_assoc()) {
                $rows[] = $row;
            }
            $result->free();
        }
        return ['rows' => $rows, 'write' => new WriteResult(
            $result instanceof mysqli_result ? 0 : $handle->affected_rows,
            self::inserts($sql) ? (int) $handle->insert_id : 0
        )];
    }

    /** @return array{rows: list<array<string, mixed>>, write: WriteResult} */
    private function pdoQuery(string $name, string $sql): array
    {
        /** @var PDO $handle */
        $handle = $this->handle;
        $warns = $handle->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_WARNING;
        if ($warns) {
            $handle->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        }
        try {
            $result = @$handle->query($sql);
            if (!$result instanceof PDOStatement) {
                $classified = self::pdoError(\esc_html($name), $handle->errorInfo());
                throw $classified;
            }
            if ($result->columnCount() > 0) {
                $rows = $result->fetchAll(PDO::FETCH_ASSOC);
                if (!is_array($rows)) {
                    $classified = self::pdoError(\esc_html($name), $result->errorInfo());
                    throw $classified;
                }
                return ['rows' => $rows, 'write' => new WriteResult(0, 0)];
            }
            return ['rows' => [], 'write' => new WriteResult(
                $result->rowCount(), self::inserts($sql) ? (int) $handle->lastInsertId() : 0
            )];
        } finally {
            if ($warns) {
                $handle->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING);
            }
        }
    }

    private static function inserts(string $sql): bool
    {
        return preg_match('/^\s*(?:INSERT|REPLACE)\b/i', $sql) === 1;
    }

    private static function pdoError(string $name, array $info, string $message = 'PDO refused the statement.'): DatabaseError
    {
        $text = $info[2] ?? $message;
        $number = isset($info[1]) ? (int) $info[1] : null;
        $state = $info[0] ?? null;
        // Drop raw arguments before the classifier allocates the throwable and captures its trace.
        $info = [];
        $message = '';
        return ErrorClassifier::classify($name, $text, $number, $state);
    }
}
