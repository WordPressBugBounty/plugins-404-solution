<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Redirect count for the deactivation preview. */
class ABJ404_Solution_UninstallDiagnostics {

    /**
     * Get the count of redirects for display in the modal preview.
     *
     * @return int Number of active non-trashed redirects, or 0 if the table is missing.
     */
    public static function getRedirectCount(): int {
        return (new ABJ404_Solution_UninstallStatisticsReader())->getRedirectCount();
    }

    /*
     * Upgrade-only: what 4.4.2's uninstall feedback email, still in memory during an update, reads from this class.
     * The report says the values are unavailable. Delete with 4.4.2 update support.
     */

    /** @return array<string, mixed> */
    public static function getPluginStatistics(): array {
        return (new ABJ404_Solution_UninstallStatisticsReader())->getPluginStatistics();
    }

    /** @return array{categories: int, tags: int, pages: int, posts: int} */
    public static function getContentCounts(): array {
        return array('categories' => 0, 'tags' => 0, 'pages' => 0, 'posts' => 0);
    }

    public static function getActivePluginsList(): string {
        return 'unavailable (plugin updated during this request)';
    }

    /** @return array{version: string, charset: string, collation: string} */
    public static function getDatabaseInfo(): array {
        return array('version' => 'unavailable', 'charset' => 'unavailable', 'collation' => 'unavailable');
    }

    public static function getDatabaseCollationSnapshot(): string {
        return 'Collation snapshot unavailable (plugin updated during this request).';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_UninstallDiagnostics::class);
}
