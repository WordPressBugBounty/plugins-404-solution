<?php
/** What each SQL statement and verb requires of the session: wait classes, limit variables and the rewrites that carry a limit. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

/** @internal */
final class StatementLimits
{
    /** @internal The exact transient suffix for the remembered engine capability. */
    public const UNSUPPORTED = 'mariadb_timeout_unsupported';
    /** @internal DDL also uses the exclusive metadata wait policy. */
    public const DDL = ['ALTER', 'CREATE', 'DROP', 'RENAME', 'TRUNCATE', 'REPAIR', 'OPTIMIZE', 'ANALYZE'];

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
    /** One system variable in a select list, optionally named. */
    private const VARIABLE = '@@(?:(?:GLOBAL|SESSION|LOCAL)\.)?\w+(?:\s+(?:AS\s+)?\w+)?';
    /** The only verbs that can renumber a stored 0 id. DROP, RENAME, TRUNCATE, REPAIR, OPTIMIZE and ANALYZE never do. */
    private const ZERO_ID_VERBS = ['ALTER', 'CREATE'];
    /** @internal The session variable that bounds a metadata lock wait. */
    public const METADATA_LIMIT = [
        'variable' => 'lock_wait_timeout',
        'alias' => 'wait_seconds',
        'operation' => 'database.ddl',
        'restoreCode' => 'DATABASE_DDL_RESTORE_FAILED',
        'restoreMessage' => 'Could not restore the previous metadata lock timeout.',
    ];
    /** @internal The session variable that bounds an InnoDB row lock wait. */
    public const INNODB_WAIT_LIMIT = [
        'variable' => 'innodb_lock_wait_timeout',
        'alias' => 'wait_seconds',
        'operation' => 'optionRow.swap',
        'restoreCode' => 'DATABASE_OPTION_LOCK_RESTORE_FAILED',
        'restoreMessage' => 'Could not restore the previous InnoDB lock timeout.',
    ];
    /** @internal The session variable that bounds a statement run time. */
    public const STATEMENT_LIMIT = [
        'variable' => 'max_statement_time',
        'alias' => 'limit_seconds',
        'operation' => 'database.statement_time',
        'restoreCode' => 'DATABASE_STATEMENT_TIME_RESTORE_FAILED',
        'restoreMessage' => 'Could not restore the previous statement time limit.',
    ];
    /** @internal The session variable that holds the SQL mode. */
    public const SQL_MODE_LIMIT = [
        'variable' => 'sql_mode',
        'alias' => 'sql_mode',
        'operation' => 'database.sql_mode',
        'restoreCode' => 'DATABASE_SQL_MODE_RESTORE_FAILED',
        'restoreMessage' => 'Could not restore the previous SQL mode.',
    ];

    /**
     * Whether a statement only reads system variables, so the runner sends it with no limit of its own (section 6.11).
     *
     * The limits are session variables: a read made under one reports the runner's value instead of the session's. Such
     * a statement reads no table of data, so it cannot run long or wait on a table.
     */
    public static function readsOnlyVariables(string $sql): bool
    {
        return preg_match('~^' . Reporting::LEADING . '(?:'
            . 'SHOW\s+(?:(?:GLOBAL|SESSION|LOCAL)\s+)?VARIABLES\b'
            . '|SELECT\s+' . self::VARIABLE . '(?:\s*,\s*' . self::VARIABLE . ')*\s*;?\s*$'
            . '|SELECT\s+[\w\s,*`]+?\sFROM\s+(?:information_schema|performance_schema)\.session_variables'
            . '(?:\s+WHERE\s[^;]*)?\s*;?\s*$'
            . ')~i', $sql) === 1;
    }

    /** Identify unsupported syntax or a server that refuses this session variable. */
    public static function wrapperRejected(DatabaseError $error): bool
    {
        return $error->kind === DatabaseError::SYNTAX && $error->driverCode !== 1054
            || in_array($error->driverCode, [1193, 1238, 1971], true)
            || stripos($error->summary, 'Unknown system variable') === 0;
    }

    /** The seconds a verb may wait for a metadata lock, or null for a verb with no policy. */
    public static function metadataWaitSeconds(string $verb): ?int
    {
        return self::METADATA_LOCK_WAIT[$verb] ?? null;
    }

    /** Whether the original verb has a metadata wait policy. */
    public static function hasMetadataWait(string $verb): bool
    {
        return isset(self::METADATA_LOCK_WAIT[$verb]);
    }

    /** Whether a verb uses the exclusive admission limit instead of the read safety net. */
    public static function hasExclusiveMetadataWait(string $verb): bool
    {
        return (self::METADATA_LOCK_WAIT[$verb] ?? null) === self::EXCLUSIVE_WAIT;
    }

    /** Whether a statement with this verb runs with NO_AUTO_VALUE_ON_ZERO added to the session SQL mode (section 6.12). */
    public static function keepsZeroIds(string $verb): bool
    {
        return in_array($verb, self::ZERO_ID_VERBS, true);
    }

    /** A read that carries MariaDB's own statement time limit. */
    public static function mariaDbLimited(string $sql, int $seconds): string
    {
        return 'SET STATEMENT ' . self::STATEMENT_LIMIT['variable'] . '=' . $seconds . ' FOR ' . $sql;
    }

    /** A read that carries MySQL's execution time hint, keeping any hints it already has. */
    public static function mysqlHinted(string $sql, int $seconds): string
    {
        return (string) preg_replace_callback(
            '~^(\s*SELECT\b)(\s*/\*\+\s*(.*?)\s*\*/)?~is',
            static function (array $match) use ($seconds): string {
                $existing = (string) preg_replace('/\bMAX_EXECUTION_TIME\s*\(\s*\d+\s*\)/i', '', $match[3] ?? '');
                $hint = trim('MAX_EXECUTION_TIME(' . ($seconds * 1000) . ') ' . $existing);
                return $match[1] . ' /*+ ' . $hint . ' */';
            },
            $sql
        );
    }
}
