<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Whether WordPress is handling one of its own list screens (posts, media, users, plugins, themes and the like).
 *
 * The plugin keeps its work off those screens. It is a class of its own, not a method on PluginAdminAccessPolicy,
 * because that class shipped before this question existed: a request that began on a release without it keeps that
 * release's copy in memory after an update and would be asked for a method it does not declare. This class is always
 * the new one. Delete with 4.4.3 update support.
 */
final class ABJ404_Solution_CoreAdminListRequest {

    /** The admin entry points that show a core list, including custom post types. */
    private const PAGES = array(
        'edit.php', 'upload.php', 'users.php', 'edit-comments.php', 'edit-tags.php',
        'link-manager.php', 'plugins.php', 'plugin-install.php', 'themes.php', 'theme-install.php',
        'sites.php', 'site-users.php', 'site-themes.php', 'export-personal-data.php', 'erase-personal-data.php',
    );

    /** Whether this request is for a core list entry point. */
    public static function isRequested(): bool {
        return is_admin() && in_array($GLOBALS['pagenow'] ?? '', self::PAGES, true);
    }
}
