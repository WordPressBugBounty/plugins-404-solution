<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Adds the visitor's request suffix (a comment-page path segment and a query string) to a redirect destination or a suggestion
 * link, the way a web server's query-append rewrite does.
 *
 * It is a class of its own, not a part of ABJ404_Solution_QueryStringHelper, because a request that is running while the plugin
 * updates may already hold the previous release's helper, which has neither member (PluginUpdateReleasedQueryStringHelperTest).
 * This class did not exist in that release, so the classmap the released autoloader re-reads on a miss resolves it from the
 * files the update left. Delete with 4.4.2 update support: move both members back onto ABJ404_Solution_QueryStringHelper.
 */
final class ABJ404_Solution_DestinationUrlSuffix {

    /**
     * Add a query string to a URL the way a web server's query-append rewrite does: the
     * parameters join the URL's own query with "&" (or open one with "?" when it has none)
     * and always land before the "#fragment", because everything after "#" never reaches the
     * server. The single owner of this rule: a destination that already carries "?ref=old"
     * or "#pricing" must stay a valid URL when a visitor's "?utm_source=email" is added.
     *
     * @param string $url Absolute or site-relative URL, with or without a query and fragment.
     * @param string $query Query string without its leading "?". Empty returns the URL unchanged.
     * @return string
     */
    public static function appendQuery(string $url, string $query): string {
        if ($query === '') {
            return $url;
        }
        $fragment = '';
        $fragmentStart = strpos($url, '#');
        if ($fragmentStart !== false) {
            $fragment = substr($url, $fragmentStart);
            $url = substr($url, 0, $fragmentStart);
        }
        if (strpos($url, '?') === false) {
            $separator = '?';
        } else {
            $separator = in_array(substr($url, -1), array('?', '&'), true) ? '' : '&';
        }
        return $url . $separator . $query . $fragment;
    }

    /**
     * Add the current request's comment-page and query parts to a redirect destination or
     * suggestion link. The comment-page part is a path segment of its own, so it goes onto the
     * path ahead of the destination's own query and fragment, with exactly one "/" between the
     * path and the segment whether the destination ends in a slash or not and whether the part
     * arrives as "comment-page-2/" or "/comment-page-2/" (KD-504); the query joins through
     * {@see appendQuery()}.
     *
     * @param string $url The destination or link.
     * @param string $suffix {@see ABJ404_Solution_NotFoundResponseService::getCommentPartAndQueryPartOfRequest()}:
     *        an optional comment-page path suffix followed by an optional "?query".
     * @param string|null $queryMode A redirect's stored query mode; "ignore" drops the visitor's query.
     * @return string
     */
    public static function appendRequestSuffix(string $url, string $suffix, ?string $queryMode = null): string {
        $queryStart = strpos($suffix, '?');
        $pathSuffix = $queryStart === false ? $suffix : substr($suffix, 0, $queryStart);
        $query = ($queryStart === false || $queryMode === 'ignore') ? '' : substr($suffix, $queryStart + 1);
        if ($pathSuffix !== '') {
            $pathEnd = strcspn($url, '?#');
            $path = substr($url, 0, $pathEnd);
            $separator = substr($path, -1) === '/' ? '' : '/';
            $url = $path . $separator . ltrim($pathSuffix, '/') . substr($url, $pathEnd);
        }
        return self::appendQuery($url, $query);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DestinationUrlSuffix::class);
}
