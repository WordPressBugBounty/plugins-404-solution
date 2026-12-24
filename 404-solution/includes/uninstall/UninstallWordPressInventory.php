<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 WordPress inventory reader, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and the released uninstall diagnostics build it when the deactivation survey is shown.
 * Without this class that request ended on `Class "ABJ404_Solution_UninstallWordPressInventory" not found`. The released feedback email
 * reads four content counts by key, so the counts default to zero and the plugin list is blank. Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
class ABJ404_Solution_UninstallWordPressInventory {

    /** @return array{categories:int,tags:int,pages:int,posts:int} */
    public function getContentCounts(): array {
        return array('categories' => 0, 'tags' => 0, 'pages' => 0, 'posts' => 0);
    }

    /** @return string */
    public function getActivePluginsList(): string {
        return '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_UninstallWordPressInventory::class);
}
