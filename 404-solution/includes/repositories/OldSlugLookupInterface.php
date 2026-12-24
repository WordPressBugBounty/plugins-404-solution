<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolve a post's previous slug (WordPress writes `_wp_old_slug` postmeta
 * when a slug changes). Used by the redirect-matching pipeline so a URL that
 * matched a now-renamed post still resolves.
 */
interface ABJ404_Solution_OldSlugLookupInterface {

    /**
     * @param int|string $post_id
     * @return string|null
     */
    public function getOldSlug($post_id);
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_OldSlugLookupInterface::class);
}
