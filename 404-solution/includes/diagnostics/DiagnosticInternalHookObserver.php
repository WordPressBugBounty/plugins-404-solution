<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Marks plugin-owned diagnostic observers that foreign-callback tracers must
 * leave intact. Implementations observe a hook boundary; they are not part of
 * the application or third-party callback work those tracers attribute.
 */
interface ABJ404_Solution_DiagnosticInternalHookObserver {
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DiagnosticInternalHookObserver::class);
}
