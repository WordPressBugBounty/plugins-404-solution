<?php

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles action 'updateOptions': either deletes the debug file (if
 * deleteDebugFile flag is set) or rewrites $sub to 'abj404_options' so the
 * settings page submission proceeds through the normal options pipeline.
 *
 * This is the one handler that uses wp_verify_nonce() against the POST field 'nonce'
 * (not check_admin_referer), preserving the pre-refactor behavior exactly.
 */
class ABJ_404_Solution_UpdateOptionsHandler implements ABJ_404_Solution_AdminActionHandlerInterface {

    /** @var ABJ_404_Solution_PluginLogicAdminActions */
    private $parent;

    public function __construct(ABJ_404_Solution_PluginLogicAdminActions $parent) {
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
        $post = $post ?? ABJ_404_Solution_AdminActionNonce::verifiedHandlerPost($this);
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
     * Delete the debug file and describe the outcome. Called directly by the settings save for its
     * deleteDebugFile request, whose nonce and capability the AJAX gate already verified.
     */
    public function deleteDebugFile(): string {
        $logger = $this->parent->getLogger();
        $filepath = $logger->getDebugFilePath();
        // A logger that booted on 4.4.2 and is still in memory while an update replaces the files has no buffer to
        // ask; it has nothing buffered. Delete with 4.4.2 update support.
        $bufferedLines = is_callable(array($logger, 'getBufferedDebugLines')) ? $logger->getBufferedDebugLines() : array();
        if (!file_exists($filepath) && $bufferedLines === array()) {
            /* translators: %s: the path of the debug file. */
            return sprintf(__("Debug file not found. (%s)", '404-solution'), $filepath);
        } else if ($logger->deleteDebugFile()) {
            /* translators: %s: the path of the debug file. */
            return sprintf(__("Debug file(s) deleted. (%s)", '404-solution'), $filepath);
        } else {
            /* translators: %s: the path of the debug file. */
            return sprintf(__("Issue deleting debug file. (%s)", '404-solution'), $filepath);
        }
    }
}
