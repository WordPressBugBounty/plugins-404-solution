<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 database metadata reader, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and the released uninstall diagnostics build it when the deactivation survey is shown.
 * Without this class that request ended on `Class "ABJ404_Solution_UninstallDatabaseMetadataReader" not found`. It answers every call the
 * released code makes the way a request that must simply finish needs: every lookup reports "no metadata" (null or an empty list), which the released code already reads as an unavailable source. Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
class ABJ404_Solution_UninstallDatabaseMetadataReader {

    /**
     * @param string $tableName
     * @return array<string, mixed>
     */
    public function getTableInfo(string $tableName): array {
        return array();
    }

    /**
     * @param string $tableName
     * @return array<string, mixed>|null
     */
    public function tryInformationSchema(string $tableName) {
        return null;
    }

    /**
     * @param string $tableName
     * @return array<string, mixed>|null
     */
    public function tryShowTableStatus(string $tableName) {
        return null;
    }

    /**
     * @param string $tableName
     * @return array<string, mixed>|null
     */
    public function tryShowCreateTable(string $tableName) {
        return null;
    }

    /** @return array<string, mixed> */
    public function getWpdbDefaults(): array {
        return array();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_UninstallDatabaseMetadataReader::class);
}
