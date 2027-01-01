<?php
/** Apply a session limit around one operation and give the session its own value back afterwards. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class SessionLimits
{
    private ServerVersion $version;
    private ?TransientState $state;

    /** Share the server version reads and the configured transient namespace. */
    public function __construct(ServerVersion $version, ?TransientState $state = null)
    {
        $this->version = $version;
        $this->state = $state;
    }

    /** @return array{0: string, 1: bool} SQL and whether the MariaDB wrapper was used. */
    public function readSql(
        object $db, string $sql, ?int $seconds, ?NativeSession $transaction, bool $loadCapability = true
    ): array {
        if ($seconds === null || StatementLimits::readsOnlyVariables($sql)) {
            return [$sql, false];
        }
        $release = ServerVersion::mariaDbRelease($this->version->read($db, $transaction));
        if ($release === null) {
            return [StatementLimits::mysqlHinted($sql, $seconds), false];
        }
        // Budgeted option reads cannot query the same options table for capability state before the lock bracket.
        $supported = version_compare($release, '10.1.2', '>=')
            && ($transaction !== null || $this->state === null || $this->state->read(StatementLimits::UNSUPPORTED, $loadCapability) === false);
        return $supported ? [StatementLimits::mariaDbLimited($sql, $seconds), true] : [$sql, false];
    }

    /** Cache a wrapper rejection for an hour. */
    public function rejectMariaDbWrapper(): void
    {
        if ($this->state !== null) {
            $this->state->write(StatementLimits::UNSUPPORTED, true, 3600);
        }
    }

    /**
     * Lower the session metadata wait using the verb's cap and any remaining replay budget.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function capMetadataWait(object $db, ?NativeSession $session, string $verb, callable $operation, ?int $remaining = null)
    {
        $seconds = StatementLimits::metadataWaitSeconds($verb) ?? $remaining;
        if ($seconds === null) {
            // Reporting::verb() returns only letters.
            $unclassified = new PackageError('DATABASE_OPTION_INVALID', 'database.ddl',
                'No metadata lock wait policy for ' . $verb . '.', 'Classify the statement verb in StatementLimits.');
            throw $unclassified;
        }
        return $this->capIntegerWait($db, $session, StatementLimits::METADATA_LIMIT,
            $remaining === null ? $seconds : min($seconds, $remaining), $operation);
    }

    /**
     * Bound individual lock acquisitions on an option statement using its pinned session.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function capOptionWait(object $db, ?NativeSession $session, int $seconds, bool $write, callable $operation)
    {
        if ($write) {
            $operation = fn () => $this->capIntegerWait($db, $session, StatementLimits::INNODB_WAIT_LIMIT, $seconds, $operation);
        }
        return $this->capIntegerWait($db, $session, StatementLimits::METADATA_LIMIT, $seconds, $operation);
    }

    /**
     * @template T
     * @param array{variable: string, alias: string, operation: string, restoreCode: string, restoreMessage: string} $limit
     * @param callable(): T $operation
     * @return T
     */
    private function capIntegerWait(object $db, ?NativeSession $session, array $limit, int $seconds, callable $operation)
    {
        return $this->withSessionLimit($db, $session, $limit, $operation,
            static function ($old) use ($seconds): ?array {
                if (is_string($old)) {
                    $old = filter_var($old, FILTER_VALIDATE_INT);
                }
                return is_int($old) && $old > $seconds ? ['set' => (string) $seconds, 'restore' => (string) $old] : null;
            }
        );
    }

    /**
     * Apply a MariaDB diagnostic execution cap without rewriting the write SQL.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function capStatementTime(object $db, ?NativeSession $session, int $seconds, callable $operation)
    {
        $release = ServerVersion::mariaDbRelease($this->version->read($db, $session));
        if ($release === null || version_compare($release, '10.1.1', '<')) {
            return $operation();
        }
        return $this->withSessionLimit($db, $session, StatementLimits::STATEMENT_LIMIT, $operation,
            static function ($old) use ($seconds): ?array {
                if (!is_numeric($old)) {
                    return null;
                }
                $value = (float) $old;
                return is_finite($value) && ($value === 0.0 || $value > $seconds)
                    ? ['set' => (string) $seconds, 'restore' => sprintf('%.6F', $value)] : null;
            }
        );
    }

    /**
     * Run a schema statement with NO_AUTO_VALUE_ON_ZERO added to the session SQL mode.
     *
     * A stored 0 in a column that becomes AUTO_INCREMENT is renumbered under the default mode (section 6.12). The mode
     * applies to this one statement and is restored, so plugin inserts keep the default behavior.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function keepZeroIds(object $db, ?NativeSession $session, callable $operation)
    {
        return $this->withSessionLimit($db, $session, StatementLimits::SQL_MODE_LIMIT, $operation,
            static function ($old): ?array {
                // A value that is not a plain list of mode names cannot be restored as a safe literal.
                if (!is_string($old) || preg_match('/\A[A-Z0-9_,]*\z/', $old) !== 1) {
                    throw new PackageError('DATABASE_SQL_MODE_UNREADABLE', 'database.sql_mode',
                        'The session SQL mode cannot be restored safely.', 'Check the SQL mode set for this connection.');
                }
                if (in_array('NO_AUTO_VALUE_ON_ZERO', explode(',', $old), true)) {
                    return null;
                }
                return [
                    'set' => "'" . ($old === '' ? 'NO_AUTO_VALUE_ON_ZERO' : $old . ',NO_AUTO_VALUE_ON_ZERO') . "'",
                    'restore' => "'" . $old . "'",
                ];
            }
        );
    }

    /**
     * @template T
     * @param array{variable: string, alias: string, operation: string, restoreCode: string, restoreMessage: string} $limit
     * @param callable(): T $operation
     * @param callable(mixed): ?array{set: string, restore: string} $plan Formatted SQL literals for the session variable, or null to run the operation unchanged.
     * @return T
     */
    private function withSessionLimit(object $db, ?NativeSession $session, array $limit, callable $operation, callable $plan)
    {
        $query = static fn (string $step, string $sql): array => $session === null
            ? WpdbConnection::query($db, $limit['operation'] . $step, $sql) : $session->query($limit['operation'] . $step, $sql);
        $variable = $limit['variable'];
        $alias = $limit['alias'];
        try {
            $rows = $query('.read_limit', 'SELECT @@SESSION.' . $variable . ' AS ' . $alias)['rows'];
        } catch (DatabaseError $error) {
            if ($error->driverCode === 1193 || stripos($error->summary, 'Unknown system variable') === 0) {
                return $operation();
            }
            throw $error;
        }
        $literals = $plan($rows[0][$alias] ?? null);
        if ($literals === null) {
            return $operation();
        }
        // MySQL 26.10.0 rejects a lock wait expression such as LEAST(...) with error 1232. Use the integer literal.
        $set = 'SET SESSION ' . $variable . ' = ';
        $query('.set_limit', $set . $literals['set']);
        $handle = $session === null ? ($db->dbh ?? $db->pdo ?? null) : null;
        $completed = false;
        try {
            $result = $operation();
            $completed = true;
            return $result;
        } finally {
            // A native restore uses the original handle even if a drop-in has routed elsewhere.
            if ($session !== null || ($db->dbh ?? $db->pdo ?? null) === $handle) {
                try {
                    $query('.restore_limit', $set . $literals['restore']);
                } catch (Throwable $error) {
                    if ($session !== null && $completed && $error instanceof DatabaseError
                        && $error->kind === DatabaseError::CONNECTION_LOST) {
                        throw $error;
                    }
                    Diagnostic::write(new PackageError($limit['restoreCode'], $limit['operation'], $limit['restoreMessage'],
                        'Check the current database session.', $error));
                }
            }
        }
    }
}
