<?php
/** Classify driver diagnostics and expose fixed text and structured metadata. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError as Kind;

/** @internal Keep driver numbers, English fallbacks and developer hints together. */
final class ErrorClassifier
{
    private const RULES = [
        Kind::CONNECTION_LOST => [[2006, 2013, 2055, 4031, 1053], 'server has gone away|server shutdown in progress|lost connection|error reconnecting|unable to reconnect', true, 'Check connectivity to the database server.'],
        Kind::OUT_OF_SYNC => [[2014], 'commands out of sync', true, 'Consume pending results on the connection.'],
        // A cluster can also name the losing side of a conflict at the commit: MySQL as 3101, a storage engine as its error 149.
        Kind::DEADLOCK => [[1213, 3058, 3101], 'deadlock found|deadlock detected|plugin instructed the server to rollback|\bgot error 149\b', true, 'Retry the full transaction and check the lock acquisition order.'],
        Kind::LOCK_WAIT_TIMEOUT => [[1205], 'lock wait timeout exceeded', true, 'Check for long-running transactions holding locks.'],
        // A pre-update DatabaseError already in memory may lack the RECORD_CHANGED constant.
        'record_changed' => [[1020], '\brecord has changed since last read in table\b', true, 'Check for concurrent updates to the record.'],
        Kind::TIMEOUT => [[3024, 1969, 1317], 'query (?:execution|was) (?:was )?interrupted|execution time limit exceeded|max_(?:statement|execution)_time exceeded', true, 'Reduce the work per query or use a fallback for the read.'],
        Kind::READ_ONLY => [[1792, 1836], '\bread[ -]only\b|super_read_only', true, 'Use a database connection that accepts writes.'],
        Kind::DISK_FULL => [[1021, 1114], 'disk (?:is )?full|table .+ is full|\b(?:errno:|errcode:|got error)\s*28\b|no space left on device', true, 'Free storage on the database host.'],
        Kind::QUOTA => [[1226], 'has exceeded the .* resource|quota exceeded', true, 'Check the account limits on the database host.'],
        Kind::ACCESS_DENIED => [[1044, 1045, 1142, 1143], 'access denied|command denied to user', true, 'Check the database user and its grants.'],
        Kind::OUT_OF_MEMORY => [[1037, 1038, 1041], 'out of (?:sort )?memory|out of resources', true, 'Check memory and query limits on the database host.'],
        Kind::PACKET_TOO_LARGE => [[1153], 'packet .*(?:too large|max_allowed_packet)|max_allowed_packet.*bytes', true, 'Reduce the payload or check max_allowed_packet on the host.'],
        // Only wording that no statement can cause. MySQL's 3100 and Galera's 1105 also refuse a transaction that is too large.
        Kind::CLUSTER_NOT_READY => [[3796, 3797, 3798, 3799], 'wsrep has not yet prepared|wsrep_local_state|not synced with a primary component|galera.*(?:not ready|not synced)'
            . '|provider status: (?:not connected to primary component|provider in bad state)'
            . '|group_replication_consistency cannot be used on|error while waiting for (?:group )?transactions .*group_replication_consistency|group replication plugin is stopping', true, 'Check that the cluster node is ready for queries.'],
        Kind::TABLE_DAMAGED => [[1194, 1195, 1034, 1035], 'marked as crashed|incorrect key file|index for table .* is corrupt|old key file', true, 'Check the named table for damage.'],
        Kind::MISSING_TABLE => [[1146, 1932], 'table .+ (?:doesn.t exist|does not exist)|no such table', true, 'Check that the named table exists.'],
        Kind::COLLATION_MISMATCH => [[1267, 1270, 1271], 'illegal mix of collations|collation mismatch', false, 'Reconcile collations in the plugin schema.'],
        Kind::DUPLICATE_KEY => [[1062, 1586], 'duplicate entry|unique constraint failed', false, 'Check whether this insert is expected to contend with another write.'],
        Kind::REDUNDANT_SCHEMA_CHANGE => [[1060, 1061, 1091], 'duplicate column name|duplicate key name|can.t drop.*check that column/key exists', false, 'Check whether a migration already applied this change.'],
        // A literal key: a request that loaded DatabaseError before an update has no constant for this kind.
        'table_already_exists' => [[1050], '\A\s*table \[value\] already exists\s*\z', false, 'Check whether the target table name is already taken, or expect this kind.'],
        Kind::INVALID_DATA => [[1366, 1406, 1264, 1292], 'incorrect .* value|data too long|out of range value|truncated incorrect|contains invalid data', false, 'Check the stored value and the target column type.'],
        Kind::SYNTAX => [[1064, 1054], 'sql syntax|syntax error|unknown column', false, 'Check the query and its column names.'],
        Kind::UNKNOWN => [[], '', false, 'Check this named operation and the database diagnostics.'],
    ];

    private const TABLE_FORMATS = [
        Kind::MISSING_TABLE => '~\A(?:table \[table\] (?:doesn\x27t|does not) exist(?: in engine)?|no such table:?\s+\[table\])\z~i',
        Kind::TABLE_DAMAGED => '~\A(?:table \[table\] is marked as crashed\b|(?:incorrect|old) key file for table \[table\](?=[;,.]|\z)|index for table \[table\] is corrupt\b)~i',
        Kind::DISK_FULL => '~\A(?:the )?table \[table\] is full\z~i',
    ];

    /** Check a kind name supplied by plugin configuration. */
    public static function hasKind(string $kind): bool
    {
        return isset(self::RULES[$kind]);
    }

    /** Build a typed error without retaining the raw server message, SQL or native exception. */
    public static function classify(string $name, string $text, ?int $number = null, ?string $state = null): DatabaseError
    {
        $kind = self::kind($number, $state, $text);
        [$table, $schema] = self::table($kind, $text, $number, $state);
        [, , $infrastructure, $hint] = self::RULES[$kind];
        // StatementLimits uses this canonical phrase when a drop-in exposes no driver number.
        $summary = $kind === Kind::UNKNOWN ? self::numbered($number, $state) : 'Database error (' . str_replace('_', ' ', $kind) . ').';
        if ($number === 1193 || ($number === null && stripos(ltrim($text), 'Unknown system variable') === 0)) {
            $summary = 'Unknown system variable';
        }
        // PHP can include argument values in the newly constructed throwable's trace.
        $text = '';
        return new DatabaseError($name, $kind, [
            'driverCode' => $number, 'sqlState' => $state, 'table' => $table, 'schema' => $schema,
            'summary' => $summary, 'infrastructure' => $infrastructure, 'hint' => $hint,
        ]);
    }

    /** Name an error of no known kind by its number and state, the only facts of the server that hold no stored data. */
    private static function numbered(?int $number, ?string $state): string
    {
        $known = $state !== null && $state !== '00000' && preg_match('/\A[0-9A-Z]{5}\z/', $state) === 1;
        return 'Database error' . ((int) $number > 0 ? ' ' . $number : '') . ($known ? ' (SQL state ' . $state . ')' : '') . '.';
    }

    private static function kind(?int $number, ?string $state, string $text): string
    {
        foreach (self::RULES as $kind => [$numbers]) {
            if (in_array($number, $numbers, true)) {
                return $kind;
            }
        }
        if ($state === '40001') {
            return Kind::DEADLOCK;
        }
        // Classify the server's wording, excluding values that could mimic an error marker.
        $text = (string) preg_replace('~(?<![a-z0-9])([\x27"`])(?:\\\\.|(?!\1).)*\1~is', '[value]', $text);
        // 1290 and 1047 are overloaded. Only the matching English condition is actionable.
        $restricted = [1290 => Kind::READ_ONLY, 1047 => Kind::CLUSTER_NOT_READY];
        if ($number !== null && isset($restricted[$number])) {
            $kind = $restricted[$number];
            return preg_match('~' . self::RULES[$kind][1] . '~i', $text) === 1 ? $kind : Kind::UNKNOWN;
        }
        foreach (self::RULES as $kind => [, $pattern]) {
            if ($pattern !== '' && preg_match('~' . $pattern . '~i', $text) === 1) {
                return $kind;
            }
        }
        return Kind::UNKNOWN;
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function table(string $kind, string $text, ?int $number, ?string $state): array
    {
        // MyISAM and Aria send their own number for a damaged table; its wording then identifies the table.
        $number = $kind === Kind::TABLE_DAMAGED && in_array($number, [126, 144, 145], true) ? null : $number;
        if (!isset(self::TABLE_FORMATS[$kind]) || substr($state ?? '', 0, 2) === '45'
            || ($number !== null && !in_array($number, self::RULES[$kind][0], true))) {
            return [null, null];
        }
        if (preg_match('~\A([^\x27"`]*)([\x27"`])([^\x27"`]+)\2(.*)\z~s', trim($text), $match) !== 1) {
            return [null, null];
        }
        // Without a driver number, require an English table diagnostic before using its quoted field.
        if ($number === null && preg_match(self::TABLE_FORMATS[$kind], $match[1] . '[table]' . $match[4]) !== 1) {
            return [null, null];
        }
        $name = str_replace('\\', '/', $match[3]);
        if ($name[0] === '/' || strpos($name, '../') === 0 || preg_match('~^[a-z]:/~i', $name) === 1) {
            return ['#sql', null];
        }
        if (strpos($name, './') === 0) {
            // A file path writes the ASCII punctuation of a name as @ and its code: my-site is my@002dsite.
            $name = (string) preg_replace_callback('~@00([2-7][0-9a-f])~', static fn (array $code): string => (string) hex2bin($code[1]), substr($name, 2));
        }
        $name = preg_replace('~\.(?:MYI|MAI)$~i', '', $name);
        $parts = preg_split('~[./]~', $name);
        $table = array_pop($parts);
        $schema = $parts === [] ? null : implode('.', $parts);
        if (preg_match('/^[A-Za-z0-9_$#]+$/D', $table) !== 1
            || ($schema !== null && preg_match('/^[A-Za-z0-9_$#-]+$/D', $schema) !== 1)) {
            return [null, null];
        }
        return [$table, $schema];
    }
}
