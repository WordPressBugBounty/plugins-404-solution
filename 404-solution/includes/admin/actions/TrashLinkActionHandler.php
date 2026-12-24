<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Handles the $_GET['trash'] link action: move a single redirect to trash
 * (trash=1) or restore it from trash (trash=0). Triggered by the trash/restore
 * link in the View_Redirects row controls and verified with the
 * abj404_trashRedirect link nonce.
 *
 * Not registered in PluginLogicAdminActions::actionHandlerMap() because it is
 * a link-style GET action, not a POST form action through the central
 * dispatcher. View.php calls handle() directly during admin-page render.
 *
 * Extracted from PluginLogicAdminActions::hanldeTrashAction() (M201,
 * design-audit-2026-06-02). The original misspelled name is preserved as a
 * thin delegator on the parent class so existing callers and test mocks keep
 * working.
 */
class ABJ404_Solution_TrashLinkActionHandler {

    /** @var ABJ404_Solution_PluginLogicAdminActions */
    private $parent;

    public function __construct(ABJ404_Solution_PluginLogicAdminActions $parent) {
        $this->parent = $parent;
    }

    /**
     * Move a redirect to trash or restore it from trash, depending on
     * $_GET['trash']. Returns the message to display back to the admin
     * (or '' when no trash request is present in this hit).
     *
     * @return string
     */
    public function handle(): string {
        $message = "";
        $query = RequestInput::query();
        if (!$query->has('trash')) {
            return $message;
        }
        if (!is_admin() || !$this->parent->verifyLinkNonce('abj404_trashRedirect')) {
            return $message;
        }

        $trashRaw = $query->line('trash');
        $trash = "";
        if ($trashRaw === '0') {
            $trash = 0;
        } else if ($trashRaw === '1') {
            $trash = 1;
        } else {
            $this->parent->getLogger()->errorMessage('Unexpected trash operation. Expected 0 or 1.');
            return __('Error: Bad trash operation specified.', '404-solution');
        }

        $id = ABJ404_Solution_ExactInteger::read($query->line('id'), 1);
        if ($id === null) { return __('Error:', '404-solution') . ' Invalid redirect ID.'; }
        $subpage = $query->line('subpage') ?? '';
        $filter = $query->int('filter') ?? 0;
        $capturedRestore = $trash == 0 && $subpage === 'abj404_captured' && $filter === ABJ404_TRASH_FILTER;
        try {
            $message = $capturedRestore
                ? $this->restoreCapturedRedirect($id)
                : $this->parent->getRedirectsRepo()->moveRedirectsToTrash($id, $trash);
        } catch (ABJ404_Solution_RedirectCycleException $e) {
            return __('Error:', '404-solution') . ' ' . esc_html($e->getMessage());
        }
        if ($message == "") {
            if ($trash == 1) {
                return __('Redirect moved to trash successfully!', '404-solution');
            }
            return __('Redirect restored from trash successfully!', '404-solution');
        }

        if ($trash == 1) {
            // The row is still live, so say why the database did not move it.
            return __('Error: Unable to move redirect to trash.', '404-solution') . ' ' . esc_html($message);
        }
        return __('Error:', '404-solution') . ' ' . esc_html($message);
    }

    /** Restore both captured fields only when the repository exposes the atomic capability. */
    private function restoreCapturedRedirect(int $id): string {
        $repository = $this->parent->getRedirectsRepo();
        if (!method_exists($repository, 'restoreRedirect') || !is_callable(array($repository, 'restoreRedirect'))) {
            return 'Atomic redirect restore is unavailable for this repository.';
        }
        $message = $repository->restoreRedirect(array('id' => $id, 'status' => ABJ404_STATUS_CAPTURED));
        return is_string($message) ? $message : 'Atomic redirect restore returned an invalid response (' . gettype($message) . ').';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_TrashLinkActionHandler::class);
}
