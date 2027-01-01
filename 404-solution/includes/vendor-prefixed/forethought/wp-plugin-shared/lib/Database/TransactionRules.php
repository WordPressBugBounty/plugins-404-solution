<?php
/** Which statements may run inside a transaction scope, and the refusal for the ones that may not. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** @internal */
final class TransactionRules
{
    /**
     * Schema and table maintenance verbs. They commit an open transaction and use the exclusive metadata wait policy.
     *
     * Declared here and not in StatementLimits, which a request that began before the update can hold without this list.
     */
    public const DDL = ['ALTER', 'CREATE', 'DROP', 'RENAME', 'TRUNCATE', 'REPAIR', 'OPTIMIZE', 'ANALYZE'];
    private const IMPLICIT_COMMIT = ['CHECK', 'FLUSH', 'GRANT', 'INSTALL', 'LOCK', 'RESET', 'REVOKE', 'UNINSTALL', 'UNLOCK', 'XA'];

    /**
     * Whether a statement that raised no failure changed the schema. The `ddl` option declares it for a verb the package
     * cannot place, never for a row change. A maintenance statement reports its own failure in a result row instead.
     *
     * @param list<array<string, mixed>> $rows The statement's result rows.
     */
    public static function changedSchema(string $sql, bool $ddl, array $rows): bool
    {
        foreach ($rows as $row) {
            if (strcasecmp((string) ($row['Msg_type'] ?? ''), 'error') === 0) {
                return false;
            }
        }
        $verb = Reporting::verb($sql);
        return in_array($verb, self::DDL, true) || ($ddl && !in_array($verb, ['INSERT', 'REPLACE', 'UPDATE', 'DELETE'], true));
    }

    /** Classify a statement as transaction control: 'begin', 'commit', 'rollback' or null. */
    public static function control(string $verb, string $sql): ?string
    {
        if ($verb === 'BEGIN' || ($verb === 'START' && preg_match('/\bSTART\s+TRANSACTION\b/i', $sql) === 1)) {
            return 'begin';
        }
        if ($verb === 'COMMIT') {
            return 'commit';
        }
        return $verb === 'ROLLBACK' && preg_match('/\bROLLBACK\s+(?:WORK\s+)?TO\b/i', $sql) !== 1 ? 'rollback' : null;
    }

    /** Whether the server would commit the open transaction implicitly, or control it, when this statement runs. */
    public static function endsTransaction(string $sql, bool $ddl): bool
    {
        $verb = Reporting::verb($sql);
        return $ddl || in_array($verb, self::DDL, true) || in_array($verb, self::IMPLICIT_COMMIT, true)
            || ($verb === 'SET' && stripos($sql, 'autocommit') !== false)
            || self::control($verb, $sql) !== null;
    }

    /** Whether a commit or rollback asks to chain a new transaction or release the connection. */
    public static function chainsOrReleases(string $sql): bool
    {
        return preg_match('/\b(?:AND\s+CHAIN|(?<!NO )RELEASE)\b/i', $sql) === 1;
    }

    /** The refusal of an operation that cannot run in this scope. */
    public static function refused(string $code, string $name, string $hint): PackageError
    {
        return new PackageError($code, $name, 'The database transaction cannot use this operation.', $hint);
    }
}
