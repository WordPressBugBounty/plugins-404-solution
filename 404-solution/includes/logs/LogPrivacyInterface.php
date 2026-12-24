<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Privacy operations over logsv2 rows keyed by username. Provides paged
 * ID and row reads for export and bulk anonymization.
 */
interface ABJ404_Solution_LogPrivacyInterface {

    /**
     * @param string $lkupValue
     * @param int $page
     * @param int $perPage
     * @return int[]
     * @throws RuntimeException If the log IDs cannot be read.
     */
    public function getLogsv2IdsForLookupValue($lkupValue, $page = 1, $perPage = 100);

    /**
     * @param string $lkupValue
     * @param int $page
     * @param int $perPage
     * @return array<int, array<string, mixed>>
     * @throws RuntimeException If the log rows cannot be read.
     */
    public function getLogsv2RowsForLookupValue($lkupValue, $page = 1, $perPage = 50);

    /**
     * @param int[] $ids
     * @return bool
     */
    public function anonymizeLogsv2RowsByIds($ids);
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogPrivacyInterface::class);
}
