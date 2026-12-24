<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only signal for a WordPressMainQuery already loaded by 4.4.3.
 *
 * The old status listener can first load this class after a plugin update. Keep its original type so the
 * old query builder can catch it and restore its scoped hooks. Delete with 4.4.3 update support.
 */
// allow-no-test-found: data-less exception type for the already loaded 4.4.3 WordPressMainQuery status listener.
class ABJ404_Solution_ForecastStatusLineHeld extends RuntimeException {
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ForecastStatusLineHeld::class);
}
