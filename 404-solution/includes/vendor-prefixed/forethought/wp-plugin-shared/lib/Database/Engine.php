<?php
/** The one place that decides which database engine answers, so no job spells the test its own way. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** @internal */
final class Engine
{
    /** The server banner the SQLite integration for WordPress answers, for example 8.0.38-mysql-on-sqlite-3.2.1. */
    private const SQLITE_BANNER = '-mysql-on-sqlite-';

    /** Whether the WordPress connection is the SQLite translator. A wpdb that cannot name its server is not one. */
    public static function isSqlite(object $wpdb): bool
    {
        if (!method_exists($wpdb, 'db_server_info')) {
            return false;
        }
        $info = $wpdb->db_server_info();
        return is_string($info) && stripos($info, self::SQLITE_BANNER) !== false;
    }

    /**
     * The server's lower_case_table_names mode as '0', '1' or '2'.
     *
     * SQLite compares ASCII table names case-insensitively, which is mode 1, and its translator lists no such variable.
     * Any other server must answer: a missing row there is an anomaly, never a known engine.
     *
     * @throws PackageError DATABASE_TABLE_NAME_CASE_UNKNOWN when a server that is not SQLite names no valid mode.
     */
    public static function tableNameCase(Runner $database): string
    {
        if (self::isSqlite(WpdbConnection::current('database.engine'))) {
            return '1';
        }
        // MySQL 5.0 lists this setting in SHOW VARIABLES and rejects SELECT @@lower_case_table_names.
        $row = $database->row('tables.name_case', "SHOW VARIABLES LIKE 'lower\\_case\\_table\\_names'", ['primary' => true]);
        $mode = ServerInteger::exact($row['Value'] ?? null);
        if (!in_array($mode, ['0', '1', '2'], true)) {
            throw new PackageError('DATABASE_TABLE_NAME_CASE_UNKNOWN', 'tables.name_case', 'The database did not name its table-name case rule.',
                'Check the lower_case_table_names variable of the primary database connection.');
        }
        return $mode;
    }
}
