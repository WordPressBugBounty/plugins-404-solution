<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The two spellings of one page: the other trailing-slash form of a URL, and the one key both spellings share.
 *
 * It is a class of its own, not a part of ABJ404_Solution_RedirectCanonicalUrl, because a request that is running while the
 * plugin updates may already hold the previous release's canonical URL class, which has neither member
 * (PluginUpdateReleasedPageSpellingTest). This class did not exist in that release, so the classmap the released autoloader
 * re-reads on a miss resolves it from the files the update left. Delete with 4.4.2 update support: move both members back
 * onto ABJ404_Solution_RedirectCanonicalUrl.
 */
final class ABJ404_Solution_RedirectPageSpelling {

    /**
     * The same page spelled with the other trailing-slash form: "/page" for "/page/" and "/page/" for "/page",
     * the query string kept as it is.
     *
     * "Is there a redirect for this URL" is asked of a page, not of a spelling: a visitor who asks for
     * "/page/" reaches the rule stored as "/page" and the other way round. So every lookup that answers that
     * question (the visitor's redirect lookup, the existing-row lookup behind capture, import, REST and
     * WP-CLI, the atomic absence check of a capture, the internal-link scanner) asks about these two
     * spellings, and this is the one place that says what the second one is. Letter case is the other half of
     * "the same page" and is decided by ABJ404_Solution_StoredValueMatch::equalsIgnoringCase().
     *
     * The home page has no other spelling, so it is its own twin.
     *
     * @param string $url A normalized site-relative URL, with or without a query string.
     * @return string
     */
    public static function trailingSlashTwin(string $url): string {
        $parts = explode('?', $url, 2);
        $path = $parts[0];
        $suffix = isset($parts[1]) ? '?' . $parts[1] : '';
        if (rtrim($path, '/') === '') {
            return $url;
        }
        return (substr($path, -1) === '/' ? rtrim($path, '/') : $path . '/') . $suffix;
    }

    /**
     * The one string that both spellings of a page, in any letter case, share: the key for code that has to
     * compare many URLs in memory instead of asking the database (the internal-link scanner's captured set).
     *
     * It is trailingSlashTwin() and StoredValueMatch::equalsIgnoringCase() seen from PHP: the path loses its
     * trailing slash (the home page stays "/"), the query string stays, and letters are lower-cased as UTF-8.
     * Code that can ask the database asks the pair of those two instead; RedirectPageSpellingTest holds both
     * to the same answer.
     *
     * @param string $url A normalized site-relative URL, with or without a query string.
     * @return string
     */
    public static function pageKey(string $url): string {
        $parts = explode('?', $url, 2);
        $path = rtrim($parts[0], '/');
        $key = ($path === '' ? '/' : $path) . (isset($parts[1]) ? '?' . $parts[1] : '');
        return function_exists('mb_strtolower') ? mb_strtolower($key, 'UTF-8') : strtolower($key);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectPageSpelling::class);
}
