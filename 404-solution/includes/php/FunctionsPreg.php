<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.3 preg subclass of ABJ404_Solution_Functions.
 *
 * A request that booted on 4.4.3 keeps its class map while an update swaps the files, and its database code asks this
 * class, late, for a preg replacer. This lets that one request finish without a "Class not found" fatal. It must stay
 * at this path (the old class map names it) and must never extend another class again: a cached copy of a subclass
 * linked against a parent from another release is the 4.3.6 "must be compatible" fatal. Nothing in the current release
 * uses it. Delete with 4.4.3 update support: delete this file and its classmap entry.
 */
class ABJ404_Solution_FunctionsPreg {

    /** @return ABJ404_Solution_RegexHelperPreg */
    public static function getInstance() {
        return ABJ404_Solution_RegexHelperPreg::getInstance();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FunctionsPreg::class);
}
