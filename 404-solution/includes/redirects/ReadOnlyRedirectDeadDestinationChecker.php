<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The dead-destination checker for a caller that asks what a visit would get without being one
 * ({@see ABJ404_Solution_RedirectForecast}): it answers from the same rollup, and when the rollup is
 * missing it fails open as the real checker does but does not ask for it to be rebuilt.
 */
class ABJ404_Solution_ReadOnlyRedirectDeadDestinationChecker extends ABJ404_Solution_RedirectDeadDestinationChecker {

    /** @inheritDoc */
    protected function scheduleRollupRebuild(): void {
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ReadOnlyRedirectDeadDestinationChecker::class);
}
