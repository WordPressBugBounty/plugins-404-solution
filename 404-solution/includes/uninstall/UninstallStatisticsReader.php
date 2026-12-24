<?php
// allow-no-test-found: covered by tests/UninstallDiagnosticsEntryPointTest.php the uninstall modal entry point

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Read the active redirect count for the uninstall modal.
 */
class ABJ404_Solution_UninstallStatisticsReader {

    /**
     * @return int Number of active non-trashed redirects, or 0 if unavailable.
     */
    public function getRedirectCount(): int {
        $runtime = ABJ404_Solution_SharedRuntime::get();
        if ($runtime === null) {
            return 0;
        }

        $database = $runtime->database();
        $tableName = $this->redirectsTableName();
        try {
            $probe = "SHOW TABLES LIKE '" . esc_sql($tableName) . "'";
            if ($database->value('uninstall.redirectsTable', $probe) !== $tableName) {
                return 0;
            }
            $count = $database->value('uninstall.redirectCount',
                "SELECT COUNT(*) FROM `$tableName` WHERE status != " . ABJ404_STATUS_TRASH);
            return (int) $count;
        } catch (DatabaseError $error) {
            abj404_logPhpFallback('uninstall-redirect-count', $error->getMessage());
            return 0;
        }
    }

    /**
     * @return string
     */
    private function redirectsTableName(): string {
        global $wpdb;

        if (class_exists('ABJ404_Solution_ServiceContainer', false)) {
            $container = ABJ404_Solution_ServiceContainer::getInstance();
            if ($container->has('db_core')) {
                $dbCore = $container->get('db_core');
                if ($dbCore instanceof ABJ404_Solution_DatabaseCoreInterface) {
                    return $dbCore->tableNameResolver()->getPrefixedTableName('abj404_redirects');
                }
            }
        }

        // Plugin tables are created lowercased; normalize $wpdb->prefix to
        // lowercase so MySQL hosts with a mixed-case prefix still find the
        // physical table (CentralizedTableNameTest invariant).
        $prefix = isset($wpdb->prefix) && is_string($wpdb->prefix) ? strtolower($wpdb->prefix) : '';
        return $prefix . 'abj404_redirects';
    }

    /**
     * Upgrade-only: 4.4.2's uninstall feedback code, still in memory during an update, asks for these. The counts are
     * reported as unavailable. Delete with 4.4.2 update support.
     *
     * @return array<string, mixed>
     */
    public function getPluginStatistics(): array {
        return array(
            'redirects' => array('all' => 0, 'manual' => 0, 'auto' => 0, 'regex' => 0, 'trash' => 0),
            'captured' => array('all' => 0, 'captured' => 0, 'ignored' => 0, 'later' => 0, 'trash' => 0),
            'log_count' => null,
            'log_table_size_mb' => null,
            'debug_file_size_mb' => 0,
            '_errors' => array('Statistics unavailable: the plugin was updated while this report was being built.'),
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_UninstallStatisticsReader::class);
}
