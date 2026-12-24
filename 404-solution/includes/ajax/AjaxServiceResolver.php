<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolves optional and required services for AJAX endpoint adapters.
 */
class ABJ404_Solution_Ajax_ServiceResolver {

    /**
     * @param string $serviceName
     * @return mixed
     */
    public static function optional($serviceName) {
        if (!class_exists('ABJ404_Solution_ServiceContainer')) {
            return null;
        }
        return ABJ404_Solution_ServiceContainer::safeGet($serviceName);
    }

    /**
     * @param string $serviceName
     * @return mixed
     */
    public static function required($serviceName) {
        $service = self::optional($serviceName);
        return ($service !== null) ? $service : ABJ404_Solution_ServiceLocator::get($serviceName);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_ServiceResolver::class);
}
