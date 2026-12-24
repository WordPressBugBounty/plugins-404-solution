<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Handles action 'runMaintenance': triggers the redirects retention cron
 * (delete redirects older than the configured age) on demand from the admin UI.
 */
class ABJ404_Solution_RunMaintenanceHandler implements ABJ404_Solution_AdminActionHandlerInterface {

    public function nonceAction(): string {
        return 'abj404_runMaintenance';
    }

    public function nonceArg(): string {
        return '_wpnonce';
    }

    public function useCheckAdminReferer(): bool {
        return true;
    }

    // KD-549: $post is optional so the 4.4.2 dispatcher, still in memory while an update replaces the files, can call
    // with the two arguments that release passed. This handler does not read it. Delete with 4.4.2 update support.
    public function handle(string $action, string &$sub, ?RequestSource $post = null): string {
        $message = ABJ404_Solution_ServiceLocator::get('redirects_retention_service')->deleteOldRedirectsCron(null, true);
        return is_string($message) ? $message : '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RunMaintenanceHandler::class);
}
