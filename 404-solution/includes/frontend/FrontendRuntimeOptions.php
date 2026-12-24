<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Reads frontend runtime options and normalizes malformed provider responses.
 */
class ABJ404_Solution_FrontendRuntimeOptions {

    /**
     * @param bool $skipDbCheck
     * @return array<string, mixed>
     */
    function get(bool $skipDbCheck = false): array {
        $options = ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions($skipDbCheck);
        return is_array($options) ? $options : array();
    }

    /**
     * Whether the "redirect all requests" setting sends requests WordPress answers (not only 404s) through the
     * regex rules. This is the boot flag the front end's listener reads to decide that, so a caller that
     * decides the way the listener does reads the same answer, not the option again.
     *
     * @return bool
     */
    function redirectsEveryRequest(): bool {
        $flags = $GLOBALS['abj404_frontend_runtime_flags'] ?? null;
        return is_array($flags) && !empty($flags['redirect_all_requests']);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FrontendRuntimeOptions::class);
}
