<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Turns the text of a "one pattern per line" setting into the anchored regular expressions the
 * request and suggestion code match against.
 *
 * Only the text the admin typed is stored (folders_files_ignore, suggest_regex_exclusions). The
 * expressions are derived here, by the code that matches, so a list written by anything other than
 * the settings form (a version migration, restore defaults, an import, the shipped defaults) is
 * applied exactly as the settings page shows it. A stored copy of the compiled list could only go
 * stale beside its text.
 *
 * A line is matched literally except that `*` stands for any run of characters.
 */
class ABJ_404_Solution_WildcardLineRegexes {

    /**
     * @param ABJ_404_Solution_Functions $functions Splits the text into trimmed-empty-free lowercase lines.
     * @param mixed $text The stored setting text; anything that is not a string means "no patterns".
     * @return array<int, string> One anchored regular expression per non-blank line.
     */
    public static function fromText(ABJ_404_Solution_Functions $functions, $text): array {
        if (!is_string($text)) {
            return array();
        }

        $regexes = array();
        foreach ($functions->explodeNewline($text) as $line) {
            $regex = '^' . preg_quote(trim($line), '/') . '$';
            $regexes[] = str_replace('\*', '.*', $regex);
        }
        return $regexes;
    }
}
