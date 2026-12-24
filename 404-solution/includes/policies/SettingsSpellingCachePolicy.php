<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Knows which settings the cached spelling suggestions (abj404_spelling_cache) are derived from.
 *
 * A cached packet is the candidate list left after the excluded pages, the regex exclusions and the
 * recognized post types and taxonomies were applied, cut to the maximum number of suggestions. Changing
 * any of those settings leaves packets that still show a page the admin just excluded, or still miss a
 * post type the admin just added, until the cache is cleared. The settings save compares these inputs
 * before and after the form is applied and clears the cache once, after the new values are stored, when
 * any of them changed.
 *
 * The category and tag flags are not inputs: a packet is stored under the SpellingMatchScope of the flags
 * it was computed for and read back only for the same scope, so a flag change selects another row instead
 * of reusing this one.
 */
class ABJ404_Solution_SettingsSpellingCachePolicy {

    /**
     * Options the cached packets depend on. auto_redirects is here because the negative-result memo in
     * SpellChecker::getPermalinkUsingSpelling() is only consulted while it is on, so the packets that were
     * built while it was off must not outlive turning it on.
     */
    const CACHE_INPUTS = array(
        'auto_redirects',
        'suggest_max',
        'excludePages[]',
        'suggest_regex_exclusions',
        'recognized_post_types',
        'recognized_categories',
    );

    /**
     * @param array<string, mixed> $before The options before the settings form was applied.
     * @param array<string, mixed> $after The options after the settings form was applied.
     * @return array<int, string> The names of the cache inputs whose value changed (empty when none did).
     */
    public function changedInputs(array $before, array $after): array {
        $changed = array();
        foreach (self::CACHE_INPUTS as $name) {
            if ($this->normalized($before, $name) !== $this->normalized($after, $name)) {
                $changed[] = $name;
            }
        }
        return $changed;
    }

    /**
     * A stored option comes back as a string while a freshly applied one may be an int, and an absent,
     * null or empty value all mean "nothing set", so only the text of the value is compared.
     *
     * @param array<string, mixed> $options
     */
    private function normalized(array $options, string $name): string {
        if (!isset($options[$name])) {
            return '';
        }
        $value = $options[$name];
        if (is_scalar($value)) {
            return (string)$value;
        }
        $encoded = json_encode($value);
        return is_string($encoded) ? $encoded : '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SettingsSpellingCachePolicy::class);
}
