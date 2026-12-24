<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Plugin-table storage-engine drift correction.
 *
 * Walks every plugin table and ALTERs anything that is not InnoDB back to InnoDB.
 * Plugin tables are uniformly InnoDB by design: crash-safe, no MyISAM "table is full"
 * (.MYI 4 GiB) failure mode, no table-level locking on high-traffic logsv2 writes.
 * Hosting migrations and manual SQL restores periodically revert tables to MyISAM;
 * this component is the centralised place that reverts them back.
 *
 * Reachable from {@see ABJ404_Solution_DatabaseUpgradeSelfHeal::verifyAndRepairCurrentSite()}
 * and from {@see ABJ404_Solution_DatabaseUpgradeDailyMaintenance::runDatabaseMaintenanceTasks()}
 * via the coordinator delegate map.
 */
class ABJ404_Solution_DatabaseUpgradeEngineNormalization extends ABJ404_Solution_DatabaseUpgradeComponent {

    /** An unreadable inventory cannot establish that storage-engine repair is complete. */
    public function hasPendingWork(): bool {
        return $this->tablesNeedingInnoDB() !== [];
    }

    /**
     * Convert drifted tables, admitting no new table after a detached slice's deadline.
     * @return bool Whether at least one conversion succeeded.
     */
    public function updateTableEngineToInnoDB(?float $deadline = null): bool {
        $progressed = false;
        $indexesDropped = false;
        try {
            foreach ($this->tablesNeedingInnoDB() ?? [] as $tableName) {
                if ($deadline !== null && ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                    break;
                }

                $this->logger->infoMessage("Updating " . $tableName . " to InnoDB.");
                $query = 'alter table `' . $tableName . '` engine = InnoDB;';

                $result = $this->dbCore->queryAndGetResults($query, array("log_errors" => false));
                $lastError = isset($result['last_error']) && is_string($result['last_error']) ? $result['last_error'] : '';

                if (ABJ404_Solution_DatabaseSchemaErrorTaxonomy::isIndexTooLargeToWidenError($lastError)) {

                    // Restore shipped indexes in this call, even if a drop or retry throws.
                    $indexesDropped = true;
                    $this->upgrades()->indexesUpgrade()->deleteIndexes($tableName);

                    $result = $this->dbCore->queryAndGetResults($query,
                      array("ignore_errors" => array("Unknown storage engine")));
                    $this->logger->infoMessage("I tried to change an engine again: " . $query);
                }
                if (($result['query_succeeded'] ?? null) === true && ($result['last_error'] ?? null) === ''
                        && !($result['timed_out'] ?? false)) {
                    $this->logger->infoMessage("I changed an engine: " . $query);
                    $progressed = true;
                }
            }
        } finally {
            if ($indexesDropped) {
                $this->upgrades()->indexesUpgrade()->createIndexes();
            }
        }
        return $progressed;
    }

    /** @return list<string>|null Non-InnoDB tables, or null if the inventory read failed. */
    private function tablesNeedingInnoDB(): ?array {
        $result = $this->viewRead->getTableEngines();
        if (($result['query_succeeded'] ?? null) !== true || ($result['last_error'] ?? null) !== ''
                || !empty($result['timed_out']) || !is_array($result['rows'] ?? null)) {
            return null;
        }

        $tables = [];
        foreach ($result['rows'] as $row) {
            if (!is_array($row)) { continue; }
            $row = array_change_key_case($row, CASE_LOWER);
            $table = $row['table_name'] ?? null;
            $engine = $row['engine'] ?? null;
            // Views have no engine. A healthy InnoDB table needs no rebuild.
            if (is_string($table) && $table !== '' && is_string($engine) && strcasecmp($engine, 'InnoDB') !== 0) {
                $tables[] = $table;
            }
        }
        return $tables;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseUpgradeEngineNormalization::class);
}
