<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 uninstall-preferences AJAX handler, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and its uninstall modal handler calls this class when the saving request arrives.
 * Without this class that request ended on `Class "ABJ404_Solution_Ajax_UninstallPrefs" not found`. It answers every call the
 * released code makes the way a request that must simply finish needs: the request ends with no preference saved, and the next request runs on the current uninstall preferences saver. Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
final class ABJ404_Solution_Ajax_UninstallPrefs {

    /** @return void */
    public static function handle(): void {
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_UninstallPrefs::class);
}
