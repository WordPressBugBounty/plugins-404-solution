<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Applies the two pattern-list settings from the settings form payload.
 *
 * Only the sanitized textarea value is stored. The anchored, wildcard-aware regular expressions the
 * request and suggestion code match against are derived from that text where they are used
 * (ABJ_404_Solution_WildcardLineRegexes), so they cannot disagree with it.
 */
class ABJ_404_Solution_SettingsRegexPatternPolicy {

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $postData
     * @return string Empty string; kept for the section-updater message contract.
     */
    public function apply(array &$options, array $postData): string {
        if (isset($postData['folders_files_ignore'])) {
            $foldersFilesVal = is_string($postData['folders_files_ignore']) ? $postData['folders_files_ignore'] : '';
            $options['folders_files_ignore'] = wp_kses_post($foldersFilesVal);
        }

        if (isset($postData['suggest_regex_exclusions'])) {
            $suggestRegexRaw = is_string($postData['suggest_regex_exclusions']) ? $postData['suggest_regex_exclusions'] : '';
            $options['suggest_regex_exclusions'] = sanitize_textarea_field($suggestRegexRaw);
        }

        return "";
    }
}
