<?php

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles action 'emptyCapturedTrash': permanently deletes all trashed rows
 * from the captured-URL queue (status in $abj404_captured_types) via
 * PluginLogicAdminActions::doEmptyTrash(), then invalidates the view cache.
 */
class ABJ_404_Solution_EmptyCapturedTrashHandler implements ABJ_404_Solution_AdminActionHandlerInterface {

    /** @var ABJ_404_Solution_PluginLogicAdminActions */
    private $parent;

    public function __construct(ABJ_404_Solution_PluginLogicAdminActions $parent) {
        $this->parent = $parent;
    }

    public function nonceAction(): string {
        return 'abj404_bulkProcess';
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
        return ABJ_404_Solution_EmptyTrashMessage::describe($this->parent->doEmptyTrash('abj404_captured'));
    }
}
