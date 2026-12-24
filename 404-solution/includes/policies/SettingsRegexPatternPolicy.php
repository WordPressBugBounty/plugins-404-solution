<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Applies the two pattern-list settings from the settings form payload.
 *
 * Only the sanitized textarea value is stored. The anchored, wildcard-aware regular expressions the
 * request and suggestion code match against are derived from that text where they are used
 * (ABJ404_Solution_WildcardLineRegexes), so they cannot disagree with it.
 */
class ABJ404_Solution_SettingsRegexPatternPolicy {

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $postData
     * @return string Empty string; kept for the section-updater message contract.
     */
    public function apply(array &$options, array $postData): string {
        foreach (array('folders_files_ignore', 'suggest_regex_exclusions') as $optionName) {
            if (isset($postData[$optionName])) {
                $options[$optionName] = is_string($postData[$optionName]) ? $postData[$optionName] : '';
            }
        }

        return "";
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SettingsRegexPatternPolicy::class);
}
