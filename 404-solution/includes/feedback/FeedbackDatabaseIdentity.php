<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/FeedbackTransportLog.php';

/**
 * Detects the database family/version used in outbound feedback payloads.
 *
 * FeedbackTransport only needs the normalized wire value, but the detection
 * requires several engine-specific probes. Keeping those probes here prevents
 * the transport from growing a second database-detection responsibility.
 */
class ABJ404_Solution_FeedbackDatabaseIdentity {

    /**
     * Detect the active database family and printable version without letting
     * one engine-specific probe abort report creation. MySQL-compatible wpdb
     * installs usually answer SELECT VERSION(); SQLite-backed drop-ins may not
     * and report a MySQL-looking db_version(), so the connection's class names
     * and the schema text are checked separately and failures degrade to the
     * base db_version() value.
     *
     * @param mixed $wpdb
     * @return array{type: string, version: string}
     */
    public static function detect($wpdb): array {
        $dbVersion = '';
        if (is_object($wpdb) && method_exists($wpdb, 'db_version')) {
            try {
                $raw = $wpdb->db_version();
                $dbVersion = is_scalar($raw) ? (string)$raw : '';
            } catch (\Throwable $e) {
                ABJ404_Solution_FeedbackTransportLog::log('warn', 'FeedbackTransport db_version probe failed: ' . $e->getMessage());
            }
        }

        // db_version() typically returns the numeric portion only; for
        // mariadb detection we also probe the full VERSION() string.
        $fullVersion = $dbVersion;
        if (is_object($wpdb) && method_exists($wpdb, 'get_var')) {
            try {
                // DAO-bypass-approved: SELECT VERSION() is a parameterless server-introspection probe with no plugin tables involved; routing through queryAndGetResults() would force a missing-table-repair detour for a query that cannot fail with that error class
                $probed = ABJ404_Solution_DatabaseDriverCall::getVar($wpdb, 'SELECT VERSION()');
                if (is_scalar($probed) && trim((string)$probed) !== '') {
                    $fullVersion = (string)$probed;
                }
            } catch (\Throwable $e) {
                ABJ404_Solution_FeedbackTransportLog::log('warn', 'FeedbackTransport SELECT VERSION() probe failed: ' . $e->getMessage());
            }
        }

        $driver = self::connectionDriverSignal($wpdb);
        $schemaSignal = $driver === '' ? self::databaseSchemaSignal() : '';

        return array(
            'type'    => self::classifyDbType($driver, $fullVersion, $schemaSignal, $wpdb),
            'version' => $fullVersion,
        );
    }

    /**
     * The database driver named by the connection's own class names.
     *
     * Database drop-ins replace wpdb with a subclass and keep their handle in
     * dbh, and both class names say which driver is behind them: the SQLite
     * Database Integration plugin is WP_SQLite_DB with a WP_SQLite_Translator
     * handle, wp-sqlite-db is WP_SQLite_DB\wpsqlitedb, PostgreSQL handles are
     * PgSql\Connection, and core's MySQL handle is mysqli. The handle is only
     * named here, never called: what a driver handle answers is the driver's
     * business, and wpdb is the plugin's only way to the database.
     *
     * @param mixed $wpdb
     * @return string 'sqlite', 'pgsql', 'mysqli', or empty when no class names a driver.
     */
    private static function connectionDriverSignal($wpdb): string {
        if (!is_object($wpdb)) {
            return '';
        }
        $handle = isset($wpdb->dbh) && is_object($wpdb->dbh) ? get_class($wpdb->dbh) : '';
        $names = strtolower(get_class($wpdb) . ' ' . $handle);
        if (strpos($names, 'sqlite') !== false) {
            return 'sqlite';
        }
        if (strpos($names, 'pgsql') !== false || strpos($names, 'postgres') !== false) {
            return 'pgsql';
        }
        return strtolower($handle) === 'mysqli' ? 'mysqli' : '';
    }

    /**
     * @return string Best-effort CREATE TABLE schema text. Empty when the
     *                WordPress schema helper is unavailable or fails.
     */
    private static function databaseSchemaSignal(): string {
        if (!function_exists('wp_get_db_schema')) {
            return '';
        }

        try {
            $schema = wp_get_db_schema();
            return is_string($schema) ? $schema : '';
        } catch (\Throwable $e) {
            ABJ404_Solution_FeedbackTransportLog::log('warn', 'FeedbackTransport wp_get_db_schema probe failed: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * @param mixed $wpdb
     */
    private static function classifyDbType(string $driverSignal, string $fullVersion, string $schemaSignal, $wpdb): string {
        $driver = strtolower(trim($driverSignal));
        $version = strtolower(trim($fullVersion));
        $serverInfo = strtolower(self::wpdbServerInfo($wpdb));
        $schema = strtolower($schemaSignal);

        if ($driver === 'sqlite' || strpos($version, 'sqlite') !== false || strpos($serverInfo, 'sqlite') !== false
                || self::schemaLooksSqlite($schema)) {
            return 'sqlite';
        }
        if (strpos($version, 'mariadb') !== false || strpos($serverInfo, 'mariadb') !== false) {
            return 'mariadb';
        }
        if ($driver === 'mysql' || $driver === 'mysqli') {
            return 'mysql';
        }
        if ($driver !== '') {
            return 'other';
        }
        if (is_object($wpdb) && isset($wpdb->is_mysql)) {
            return $wpdb->is_mysql === true ? 'mysql' : 'other';
        }
        if (strpos($version, 'mysql') !== false) {
            return 'mysql';
        }
        if (preg_match('/^\d+(?:\.\d+){1,3}(?:[-+].*)?$/', $version) === 1) {
            return 'mysql';
        }

        return 'other';
    }

    private static function schemaLooksSqlite(string $schema): bool {
        if ($schema === '') {
            return false;
        }
        if (strpos($schema, 'sqlite') !== false) {
            return true;
        }
        return preg_match('/integer\s+primary\s+key\s+autoincrement/i', $schema) === 1;
    }

    /**
     * @param mixed $wpdb
     */
    private static function wpdbServerInfo($wpdb): string {
        if (!is_object($wpdb)) {
            return '';
        }
        if (isset($wpdb->db_server_info) && is_scalar($wpdb->db_server_info)) {
            return (string)$wpdb->db_server_info;
        }
        if (!method_exists($wpdb, 'db_server_info')) {
            return '';
        }

        try {
            $info = $wpdb->db_server_info();
            return is_scalar($info) ? (string)$info : '';
        } catch (\Throwable $e) {
            ABJ404_Solution_FeedbackTransportLog::log('warn', 'FeedbackTransport db_server_info probe failed: ' . $e->getMessage());
            return '';
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FeedbackDatabaseIdentity::class);
}
