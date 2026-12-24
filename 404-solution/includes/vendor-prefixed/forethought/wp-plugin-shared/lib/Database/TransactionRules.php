<?php
/** Which statements may run inside a transaction scope, and the refusal for the ones that may not. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** @internal */
final class TransactionRules
{
    private const IMPLICIT_COMMIT = ['CHECK', 'FLUSH', 'GRANT', 'INSTALL', 'LOCK', 'RESET', 'REVOKE', 'UNINSTALL', 'UNLOCK', 'XA'];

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
        return $ddl || in_array($verb, StatementLimits::DDL, true) || in_array($verb, self::IMPLICIT_COMMIT, true)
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
