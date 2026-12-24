<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The request text a regex rule is matched against, and the captures its destination may use.
 *
 * The regex matcher (ABJ404_Solution_SpellURLMatcher) asks it which request strings a rule is tried against, in order, and
 * which of the groups the pattern captured may fill the destination's `$N` tokens. It is a class of its own, not a part of
 * ABJ404_Solution_QueryStringHelper, because a request that is running while the plugin updates may already hold the previous
 * release's helper, which has neither member (PluginUpdateReleasedQueryStringHelperTest). This class did not exist in that
 * release, so the classmap the released autoloader re-reads on a miss resolves it from the files the update left; the helper's
 * own redirectSourceKey(), which the released helper does have with this signature, supplies the source key. Delete with 4.4.2
 * update support: move both members back onto ABJ404_Solution_QueryStringHelper.
 */
final class ABJ404_Solution_RegexRuleSubjects {

    /**
     * The request strings a regex rule is tried against, in the order they are tried; the first
     * one the pattern matches is the one its `$N` captures are read from.
     *
     * Under the default policy ("Routing parameters, pass query") the rule matches the path plus
     * WordPress routing parameters, and the visitor's remaining query is appended to the
     * destination once, when the redirect is sent. A pattern such as `^/events/(.+)$` therefore
     * must not capture that query, or the destination would carry it twice. Matching the full
     * URL stays as a second subject for patterns written to name a query parameter themselves.
     * An explicit policy has the one subject its source key defines. A routing parameter is part
     * of the first subject, so a capture that runs to its end takes the query along: see
     * {@see captures()}, which gives that text back to the redirect step.
     *
     * @param ABJ404_Solution_QueryStringHelper $helper The helper that owns the source key of a URL under a query mode.
     * @param string $url The request path with its sorted query string.
     * @param string|null $mode The rule's stored query mode.
     * @return non-empty-list<string>
     */
    public static function forRequest(ABJ404_Solution_QueryStringHelper $helper, string $url, ?string $mode): array {
        $subject = $helper->redirectSourceKey($url, $mode, true);
        if ($mode === null && $subject !== $url) {
            return array($subject, $url);
        }
        return array($subject);
    }

    /**
     * The groups a regex rule captured, as its `$N` destination may use them. The visitor's query
     * is the redirect step's to pass on (or, for "discard query", to drop), so a capture that ran
     * to the end of the matched subject and so swallowed that subject's query string, as
     * `^/find/(.+)$` does on `/find/shoes?s=red`, keeps only the text before the "?". Otherwise
     * the destination would carry the parameter twice, and a page-id parameter that no destination
     * carries (REMOVED_QUERY_ARG_KEYS) would reach it. A group that holds only part of the query
     * (a pattern that names `?s=` and captures its value) is the rule author's own choice and is kept.
     *
     * @param array<int|string, string> $captures The groups of a match against $matchedSubject, by group number.
     * @param string $matchedSubject The one of {@see forRequest()} the pattern matched.
     * @return array<int|string, string>
     */
    public static function captures(array $captures, string $matchedSubject): array {
        $queryStart = strpos($matchedSubject, '?');
        if ($queryStart === false) {
            return $captures;
        }
        $queryLength = strlen($matchedSubject) - $queryStart;
        $query = substr($matchedSubject, $queryStart);
        foreach ($captures as $group => $text) {
            $keep = strlen($text) - $queryLength;
            if ($keep >= 0 && substr($text, $keep) === $query) {
                $captures[$group] = substr($text, 0, $keep);
            }
        }
        return $captures;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RegexRuleSubjects::class);
}
