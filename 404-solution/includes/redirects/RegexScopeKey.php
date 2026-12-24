<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The candidate key that the redirects table stores in `regex_scope`: the classifier that writes it and the width it is cut at.
 *
 * The classifier (classify()) that writes the key and the view query that looks it up must cut a literal prefix at the same
 * width, so the number and the rule have one owner. They live on a class of their own, not on the auto-promote helper that
 * decides whether a source is a regex, because a request that is running while the plugin updates may already hold the
 * previous release's helper, which has neither (PluginUpdateReleasedClassConstantsTest, PluginUpdateReleasedRegexScopeTest).
 * This class did not exist in that release, so the classmap the released autoloader re-reads on a miss resolves it from the
 * files the update left. Delete with 4.4.2 update support: move both members onto ABJ404_Solution_RegexAutoPromote.
 */
final class ABJ404_Solution_RegexScopeKey {

    /** Byte width of the binary key in createRedirectsTable.sql. */
    public const BYTES = 191;

    /**
     * Classify a stored source URL for the candidate index.
     *
     * A source with no unambiguous regex metacharacter is '' (not a regex candidate); a source of the exact shape
     * `^/segment/(.*)$` is its literal prefix `^/segment`, cut at BYTES; any other regex is the wildcard '*'. NULL in the
     * column is reserved for unclassified rows, so this never answers it.
     *
     * @param string $url The raw source URL as stored.
     * @return string The key to store in `regex_scope`.
     */
    public static function classify(string $url): string {
        // 4.4.2 already had looksLikeUnambiguousRegex() with this signature, so the helper in memory of a straddled request answers it.
        if (!ABJ404_Solution_RegexAutoPromote::looksLikeUnambiguousRegex($url)) {
            return '';
        }
        if (preg_match('~\A\^/([-A-Za-z0-9_]+)/\(\.\*\)\$\z~', $url, $parts) === 1) {
            return substr('^/' . $parts[1], 0, self::BYTES);
        }
        return '*';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RegexScopeKey::class);
}
