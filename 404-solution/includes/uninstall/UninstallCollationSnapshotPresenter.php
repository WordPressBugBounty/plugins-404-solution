<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 collation snapshot presenter, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and the released uninstall diagnostics build it when the deactivation survey is shown.
 * Without this class that request ended on `Class "ABJ404_Solution_UninstallCollationSnapshotPresenter" not found`. It answers every call the
 * released code makes the way a request that must simply finish needs: present() returns an empty snapshot. Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
class ABJ404_Solution_UninstallCollationSnapshotPresenter {

    // No constructor: the 4.4.2 code builds this with its metadata reader, and PHP ignores an argument a constructor
    // does not declare.

    /** @return string */
    public function present(): string {
        return '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_UninstallCollationSnapshotPresenter::class);
}
