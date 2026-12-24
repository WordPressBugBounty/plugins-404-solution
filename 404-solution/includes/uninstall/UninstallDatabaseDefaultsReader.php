<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 database defaults reader, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and the released uninstall diagnostics build it when the deactivation survey is shown.
 * Without this class that request ended on `Class "ABJ404_Solution_UninstallDatabaseDefaultsReader" not found`. The released feedback email
 * reads version, charset, and collation by key, so getDatabaseInfo() reports each as unknown. Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
class ABJ404_Solution_UninstallDatabaseDefaultsReader {

    /** @return array{version:string,charset:string,collation:string} */
    public function getDatabaseInfo(): array {
        return array('version' => 'Unknown', 'charset' => 'Unknown', 'collation' => 'Unknown');
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_UninstallDatabaseDefaultsReader::class);
}
