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
 * Handles captured-row status link actions such as ignore and organize later.
 */
class ABJ404_Solution_StatusLinkActionHandler {

    /** @var ABJ404_Solution_PluginLogicAdminActions */
    private $parent;

    public function __construct(ABJ404_Solution_PluginLogicAdminActions $parent) {
        $this->parent = $parent;
    }

    /** @return string */
    public function handleIgnoreAction(): string {
        return $this->handleStatusUpdate('ignore', 'abj404_ignore404', ABJ404_STATUS_IGNORED, 'ignore', 'ignored');
    }

    /** @return string */
    public function handleLaterAction(): string {
        return $this->handleStatusUpdate('later', 'abj404_organizeLater', ABJ404_STATUS_LATER, 'organize later', 'organize later');
    }

    /**
     * @param string $paramName The query-string parameter name.
     * @param string $nonceAction The nonce action name.
     * @param int $activeStatus The status constant to use when action=1.
     * @param string $errorActionName Action name for error messages.
     * @param string $successActionName Action name for success messages.
     * @return string
     */
    private function handleStatusUpdate($paramName, $nonceAction, $activeStatus, $errorActionName, $successActionName): string {
        $query = RequestInput::query();
        if (!$query->has($paramName)) {
            return '';
        }

        if (!is_admin() || !$this->parent->verifyLinkNonce($nonceAction)) {
            return '';
        }

        $operation = trim($query->line($paramName) ?? '');
        if ($operation !== '0' && $operation !== '1') {
            $this->parent->getLogger()->debugMessage("Unexpected {$errorActionName} operation: " .
                    esc_html($operation));
            /* translators: %s: the kind of status action (ignore or later). */
            return sprintf(__('Error: Bad %s operation specified.', '404-solution'), $errorActionName);
        }

        $id = ABJ404_Solution_ExactInteger::readOr($query->line('id'), 1, 0);
        if ($id === 0) {
            return '';
        }

        $newstatus = $operation === '1' ? $activeStatus : ABJ404_STATUS_CAPTURED;
        try {
            $message = $this->parent->getRedirectsRepo()->updateRedirectTypeStatus($id, (string)$newstatus);
        } catch (ABJ404_Solution_RedirectCycleException $e) {
            return __('Error:', '404-solution') . ' ' . esc_html($e->getMessage());
        }
        if ($message == '') {
            if ($newstatus == ABJ404_STATUS_CAPTURED) {
                /* translators: %s: the name of the list the URL was removed from. */
                return sprintf(__('Removed 404 URL from %s list successfully!', '404-solution'), $successActionName);
            }
            /* translators: %s: the status the URL was marked as. */
            return sprintf(__('404 URL marked as %s successfully!', '404-solution'), $successActionName);
        }

        // The repository's message is the cause (a refused graph lock, a refused UPDATE):
        // keep it next to the translated summary rather than replacing it.
        if ($newstatus == ABJ404_STATUS_CAPTURED) {
            /* translators: %s: the name of the list the URL could not be removed from. */
            return sprintf(__('Error: unable to remove URL from %s list', '404-solution'), $successActionName)
                . ': ' . esc_html($message);
        }
        /* translators: %s: the status the URL could not be marked as. */
        return sprintf(__('Error: unable to mark URL as %s', '404-solution'), $successActionName)
            . ': ' . esc_html($message);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_StatusLinkActionHandler::class);
}
