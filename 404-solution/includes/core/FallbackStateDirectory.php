<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Resolves the legacy fallback path for callers already loaded before a plugin update. */
final class ABJ404_Solution_FallbackStateDirectory {

    /** Return a prefix that makes legacy file operations fail through their normal error handling. */
    public static function path(): string {
        // A regular file cannot contain the child path that legacy callers append.
        return __FILE__ . DIRECTORY_SEPARATOR;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FallbackStateDirectory::class);
}
