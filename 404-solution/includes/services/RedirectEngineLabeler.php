<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Converts stored redirect matching engine class names into admin-facing labels.
 */
class ABJ404_Solution_RedirectEngineLabeler {

    /**
     * Convert a raw engine class name to a human-readable label.
     *
     * @param string $rawName
     * @return string
     */
    public function humanize(string $rawName): string {
        $name = preg_replace('/^ABJ404_Solution_/', '', $rawName);
        if (!is_string($name)) {
            $name = $rawName;
        }

        $name = (string)preg_replace('/MatchingEngine$/', ' Matching', $name);
        $name = (string)preg_replace('/Engine$/', '', $name);
        $name = (string)preg_replace('/(?<=[a-z])([A-Z])/', ' $1', $name);
        $name = trim($name);
        $name = str_replace(array('Url ', 'Url'), array('URL ', 'URL'), $name);
        $name = str_replace('Category Tag', 'Category/Tag', $name);

        return $name !== '' ? $name : $rawName;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectEngineLabeler::class);
}
