<?php

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles action 'undoRegexAutoPromote': reverts the last regex auto-promotion
 * (manual redirect that was silently converted to a regex match) back to a
 * manual redirect with the original URL. Surfaced as a one-click undo on the
 * admin notice that announces the auto-promotion.
 */
class ABJ_404_Solution_UndoRegexAutoPromoteHandler implements ABJ_404_Solution_AdminActionHandlerInterface {

    /** @var ABJ_404_Solution_PluginLogicAdminActions */
    private $parent;

    public function __construct(ABJ_404_Solution_PluginLogicAdminActions $parent) {
        $this->parent = $parent;
    }

    public function nonceAction(): string {
        return 'abj404undoRegexAutoPromote';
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
        return $this->parent->handleActionUndoRegexAutoPromote();
    }
}
