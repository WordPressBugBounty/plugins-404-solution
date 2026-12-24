<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: released-caller stand-in, driven from the 4.4.2 surface fixtures by tests/PluginUpdateReleasedRetiredClassesTest.php.
/**
 * Upgrade-only stand-in for the 4.4.2 deactivation survey modal, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and the released hook registrar registers it on admin_init and its email fallback calls it.
 * Without this class that request ended on `Class "ABJ404_Solution_UninstallModal" not found`. It answers every call the
 * released code makes the way a request that must simply finish needs: the modal registers no hook, prints no markup and saves nothing, so the plugins screen of that one request is shown without the survey. Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
class ABJ404_Solution_UninstallModal {

    /** @return void */
    public static function init(): void {
    }

    /**
     * @param string $hook
     * @return void
     */
    public static function enqueueAssets(string $hook): void {
    }

    /** @return void */
    public static function outputModalHTML(): void {
    }

    /** @return void */
    public static function handleAjaxSavePreferences(): void {
    }

    /**
     * @param array<string, mixed> $payload
     * @return bool Never: nothing was mailed.
     */
    public static function sendFeedbackEmail(array $payload): bool {
        return false;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_UninstallModal::class);
}
