<?php
/** Apply read execution, diagnostic write, and metadata lock time-outs. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use mysqli;
use Throwable;
use WeakReference;

/** @internal */
final class StatementLimits
{
    /** @internal The exact transient suffix for the remembered engine capability. */
    public const UNSUPPORTED = 'mariadb_timeout_unsupported';

    /** Admission control: a pending exclusive or write request takes priority over later ordinary reads. */
    private const EXCLUSIVE_WAIT = 5;
    /** A waiting shared request stalls no other reader. Bound MySQL's one-year default with the read safety net. */
    private const SHARED_WAIT = DatabaseSection::DEFAULT_SAFETY_NET_SECONDS;
    private const METADATA_LOCK_WAIT = [
        'ALTER' => self::EXCLUSIVE_WAIT,
        'CREATE' => self::EXCLUSIVE_WAIT,
        'DROP' => self::EXCLUSIVE_WAIT,
        'RENAME' => self::EXCLUSIVE_WAIT,
        'TRUNCATE' => self::EXCLUSIVE_WAIT,
        'REPAIR' => self::EXCLUSIVE_WAIT,
        'OPTIMIZE' => self::EXCLUSIVE_WAIT,
        'ANALYZE' => self::EXCLUSIVE_WAIT,
        'LOCK' => self::EXCLUSIVE_WAIT,
        'FLUSH' => self::EXCLUSIVE_WAIT,
        'SHOW' => self::SHARED_WAIT,
        'DESCRIBE' => self::SHARED_WAIT,
        'DESC' => self::SHARED_WAIT,
        'EXPLAIN' => self::SHARED_WAIT,
        'CHECK' => self::SHARED_WAIT,
        'CHECKSUM' => self::SHARED_WAIT,
    ];
    /** The only verbs that can renumber a stored 0 id. DROP, RENAME, TRUNCATE, REPAIR, OPTIMIZE and ANALYZE never do. */
    private const ZERO_ID_VERBS = ['ALTER', 'CREATE'];
    private const METADATA_LIMIT = [
        'variable' => 'lock_wait_timeout',
        'alias' => 'wait_seconds',
        'operation' => 'database.ddl',
        'restoreCode' => 'DATABASE_DDL_RESTORE_FAILED',
        'restoreMessage' => 'Could not restore the previous metadata lock timeout.',
    ];
    private const STATEMENT_LIMIT = [
        'variable' => 'max_statement_time',
        'alias' => 'limit_seconds',
        'operation' => 'database.statement_time',
        'restoreCode' => 'DATABASE_STATEMENT_TIME_RESTORE_FAILED',
        'restoreMessage' => 'Could not restore the previous statement time limit.',
    ];
    private const SQL_MODE_LIMIT = [
        'variable' => 'sql_mode',
        'alias' => 'sql_mode',
        'operation' => 'database.sql_mode',
        'restoreCode' => 'DATABASE_SQL_MODE_RESTORE_FAILED',
        'restoreMessage' => 'Could not restore the previous SQL mode.',
    ];

    private ?TransientState $state;
    private ?WeakReference $versionDb = null;
    private string $serverVersion = '';

    /** Share the configured transient namespace. */
    public function __construct(?TransientState $state = null)
    {
        $this->state = $state;
    }

    /** @return array{0: string, 1: bool} SQL and whether the MariaDB wrapper was used. */
    public function readSql(object $db, string $sql, ?int $seconds, ?NativeSession $transaction): array
    {
        if ($seconds === null) {
            return [$sql, false];
        }
        $release = self::mariaDbRelease($this->version($db, $transaction));
        if ($release !== null) {
            $supported = version_compare($release, '10.1.2', '>=')
                && ($transaction !== null || $this->state === null || $this->state->read(self::UNSUPPORTED) === false);
            return $supported ? ['SET STATEMENT ' . self::STATEMENT_LIMIT['variable'] . '=' . $seconds . ' FOR ' . $sql, true] : [$sql, false];
        }
        return [(string) preg_replace_callback(
            '~^(\s*SELECT\b)(\s*/\*\+\s*(.*?)\s*\*/)?~is',
            static function (array $match) use ($seconds): string {
                $existing = (string) preg_replace('/\bMAX_EXECUTION_TIME\s*\(\s*\d+\s*\)/i', '', $match[3] ?? '');
                $hint = trim('MAX_EXECUTION_TIME(' . ($seconds * 1000) . ') ' . $existing);
                return $match[1] . ' /*+ ' . $hint . ' */';
            },
            $sql
        ), false];
    }

    /** Cache a wrapper rejection for an hour. */
    public function rejectMariaDbWrapper(): void
    {
        if ($this->state !== null) {
            $this->state->write(self::UNSUPPORTED, true, 3600);
        }
    }

    /** Identify unsupported syntax or a server that refuses this session variable. */
    public static function wrapperRejected(DatabaseError $error): bool
    {
        return $error->kind === DatabaseError::SYNTAX && $error->driverCode !== 1054
            || in_array($error->driverCode, [1193, 1238, 1971], true)
            || stripos($error->summary, 'Unknown system variable') === 0;
    }

    /** Whether the original verb has a metadata wait policy. */
    public static function hasMetadataWait(string $verb): bool
    {
        return isset(self::METADATA_LOCK_WAIT[$verb]);
    }

    /** Whether a statement with this verb runs with NO_AUTO_VALUE_ON_ZERO added to the session SQL mode (section 6.12). */
    public static function keepsZeroIds(string $verb): bool
    {
        return in_array($verb, self::ZERO_ID_VERBS, true);
    }

    /**
     * Lower the session metadata wait using the lock class assigned to the verb.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function capMetadataWait(object $db, ?NativeSession $session, string $verb, callable $operation)
    {
        $seconds = self::METADATA_LOCK_WAIT[$verb] ?? null;
        if ($seconds === null) {
            throw new PackageError('DATABASE_OPTION_INVALID', 'database.ddl',
                'No metadata lock wait policy for ' . \esc_html($verb) . '.', 'Classify the statement verb in StatementLimits.');
        }
        return $this->withSessionLimit($db, $session, self::METADATA_LIMIT, $operation,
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
        $release = self::mariaDbRelease($this->version($db, $session));
        if ($release === null || version_compare($release, '10.1.1', '<')) {
            return $operation();
        }
        return $this->withSessionLimit($db, $session, self::STATEMENT_LIMIT, $operation,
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
        return $this->withSessionLimit($db, $session, self::SQL_MODE_LIMIT, $operation,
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
        $handle = $db->dbh ?? $db->pdo ?? null;
        try {
            return $operation();
        } finally {
            // A reconnect discarded the capped session along with its limit.
            if (($db->dbh ?? $db->pdo ?? null) === $handle) {
                try {
                    $query('.restore_limit', $set . $literals['restore']);
                } catch (Throwable $error) {
                    // The statement may already have committed. Restoration must never cause it to be replayed.
                    Diagnostic::write(new PackageError($limit['restoreCode'], $limit['operation'], $limit['restoreMessage'],
                        'Check the current database session.', $error));
                }
            }
        }
    }

    /** @internal Use native server info first, with one version read per wpdb object as fallback. */
    public function version(object $db, ?NativeSession $transaction = null): string
    {
        $handle = $db->dbh ?? null;
        if ($handle instanceof mysqli) {
            try {
                return mysqli_get_server_info($handle);
            } catch (\Error $error) {
                return $this->versionDb !== null && $this->versionDb->get() === $db ? $this->serverVersion : '';
            }
        }
        if ($this->versionDb !== null && $this->versionDb->get() === $db) {
            return $this->serverVersion;
        }
        $this->versionDb = WeakReference::create($db);
        $this->serverVersion = '';
        try {
            $sql = 'SELECT VERSION() AS server_version';
            $result = $transaction === null ? WpdbConnection::query($db, 'database.version', $sql)
                : $transaction->query('database.version', $sql);
            $this->serverVersion = (string) ($result['rows'][0]['server_version'] ?? '');
        } catch (DatabaseError $error) {
            Diagnostic::write($error);
        }
        return $this->serverVersion;
    }

    private static function mariaDbRelease(string $version): ?string
    {
        if (stripos($version, 'MariaDB') === false) {
            return null;
        }
        preg_match('/^(?:5\.5\.5-)?(\d+\.\d+\.\d+)/', $version, $release);
        return $release[1] ?? '0';
    }
}
