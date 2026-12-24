<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Narrow contract published by the Core layer so the Data layer (DatabaseUpgrade*,
 * PermalinkCache) can call back into business logic without statically depending
 * on the concrete ABJ404_Solution_PluginLogic class. Lives in the Shared layer
 * for deptrac purposes so Data -> Shared remains the only direction crossed.
 */
interface ABJ404_Solution_PluginLogicInterface {

    /**
     * Re-register all WP cron hooks owned by the plugin. Used by upgrade flows
     * that complete schema work and need to ensure schedulers are wired.
     *
     * @return void
     */
    public function registerCrons(): void;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PluginLogicInterface::class);
}
