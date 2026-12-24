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
 * Handles action 'saveGscSettings': persists Google Search Console OAuth
 * credentials submitted from the GSC settings form. Returns the validation
 * error string from GoogleSearchConsole::saveSettings() (empty on success).
 *
 * Uses a custom nonce arg '_wpnonce_gsc' to scope the GSC form's nonce
 * separately from other admin actions on the same page.
 */
class ABJ404_Solution_SaveGscSettingsHandler implements ABJ404_Solution_AdminActionHandlerInterface {

    public function nonceAction(): string {
        return 'abj404_gsc_save';
    }

    public function nonceArg(): string {
        return '_wpnonce_gsc';
    }

    public function useCheckAdminReferer(): bool {
        return true;
    }

    // KD-549: $post is optional so the 4.4.2 dispatcher, still in memory while an update replaces the files, can call
    // with the two arguments that release passed. That call carries no verified request, so the handler takes the
    // POST source from its own nonce check and reads nothing before it passes. Delete with 4.4.2 update support.
    public function handle(string $action, string &$sub, ?RequestSource $post = null): string {
        $post = $post ?? ABJ404_Solution_AdminActionNonce::verifiedHandlerPost($this);
        if ($post === null) {
            return '';
        }
        $logger = ABJ404_Solution_ServiceLocator::get('logging');
        $gsc = new ABJ404_Solution_GoogleSearchConsole($logger);
        $error = $gsc->oauthStore()->saveSettings($post);
        return ($error === '')
            ? __('Google Search Console credentials saved.', '404-solution')
            : $error;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SaveGscSettingsHandler::class);
}
