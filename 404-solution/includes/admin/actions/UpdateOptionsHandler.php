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
 * Handles action 'updateOptions': either deletes the debug file (if
 * deleteDebugFile flag is set) or rewrites $sub to 'abj404_options' so the
 * settings page submission proceeds through the normal options pipeline.
 *
 * This is the one handler that uses wp_verify_nonce() against the POST field 'nonce'
 * (not check_admin_referer), preserving the pre-refactor behavior exactly.
 */
class ABJ404_Solution_UpdateOptionsHandler implements ABJ404_Solution_AdminActionHandlerInterface {

    /** @var ABJ404_Solution_PluginLogicAdminActions */
    private $parent;

    public function __construct(ABJ404_Solution_PluginLogicAdminActions $parent) {
        $this->parent = $parent;
    }

    public function nonceAction(): string {
        return 'abj404UpdateOptions';
    }

    public function nonceArg(): string {
        return 'nonce';
    }

    public function useCheckAdminReferer(): bool {
        return false;
    }

    // KD-549: $post is optional so the 4.4.2 dispatcher, still in memory while an update replaces the files, can call
    // with the two arguments that release passed. That call carries no verified request, so the handler takes the
    // POST source from its own nonce check and reads nothing before it passes. Delete with 4.4.2 update support.
    public function handle(string $action, string &$sub, ?RequestSource $post = null): string {
        $post = $post ?? ABJ404_Solution_AdminActionNonce::verifiedHandlerPost($this);
        if ($post === null) {
            return '';
        }
        if ($post->flag('deleteDebugFile') === true) {
            return $this->deleteDebugFile();
        }

        $sub = 'abj404_options';
        return '';
    }

    /**
     * Delete the debug file and describe the outcome. Called by the 4.4.3 settings save, which this release's
     * settings save replaced with ABJ404_Solution_DebugFileDeletion. Delete with 4.4.3 update support.
     */
    public function deleteDebugFile(): string {
        return ABJ404_Solution_DebugFileDeletion::run($this->parent->getLogger());
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_UpdateOptionsHandler::class);
}
