<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only signal for a RedirectForecast already loaded by 4.4.3.
 *
 * That caller stops the walk by catching this type and reading the response service's recorded answer.
 * A response service first loaded after the update still signals that caller. Delete with 4.4.3 update support.
 */
// allow-no-test-found: data-less exception type for the already loaded 4.4.3 forecast caller.
class ABJ404_Solution_ForecastRequestEnded extends RuntimeException {
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ForecastRequestEnded::class);
}
