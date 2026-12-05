<?php
// allow-no-test-found: covered by tests/UninstallDiagnosticsEntryPointTest.php the uninstall modal entry point

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read the active redirect count for the uninstall modal.
 */
class ABJ_404_Solution_UninstallStatisticsReader {

    /**
     * @return int Number of active non-trashed redirects, or 0 if unavailable.
     */
    public function getRedirectCount(): int {
        $runtime = ABJ_404_Solution_SharedRuntime::get();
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

        if (class_exists('ABJ_404_Solution_ServiceContainer', false)) {
            $container = ABJ_404_Solution_ServiceContainer::getInstance();
            if ($container->has('db_core')) {
                $dbCore = $container->get('db_core');
                if ($dbCore instanceof ABJ_404_Solution_DatabaseCoreInterface) {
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
}
