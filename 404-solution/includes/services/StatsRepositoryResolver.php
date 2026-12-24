<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolves the stats repository for legacy construction paths.
 */
class ABJ404_Solution_StatsRepositoryResolver {

    /**
     * @return ABJ404_Solution_StatsRepositoryInterface
     */
    public static function resolve(string $context = ''): ABJ404_Solution_StatsRepositoryInterface {
        $service = class_exists('ABJ404_Solution_ServiceContainer')
            ? ABJ404_Solution_ServiceContainer::safeGet('stats_repository')
            : null;
        if ($service instanceof ABJ404_Solution_StatsRepositoryInterface) {
            return $service;
        }

        return new ABJ404_Solution_UnavailableStatsRepository($context);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_StatsRepositoryResolver::class);
}
