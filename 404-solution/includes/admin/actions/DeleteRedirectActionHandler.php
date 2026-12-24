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
 * Handles the legacy remove-link action for redirect rows.
 */
class ABJ404_Solution_DeleteRedirectActionHandler {

    /** @var ABJ404_Solution_PluginLogicAdminActions */
    private $parent;

    public function __construct(ABJ404_Solution_PluginLogicAdminActions $parent) {
        $this->parent = $parent;
    }

    /** @return string */
    public function handle(): string {
        $query = RequestInput::query();
        if ($query->int('remove') !== 1) {
            return '';
        }

        if (!is_admin() || !$this->parent->verifyLinkNonce('abj404_removeRedirect')) {
            return '';
        }

        $id = ABJ404_Solution_ExactInteger::readOr($query->line('id'), 1, 0);
        if ($id > 0) {
            // The row is still there when the database refused the delete, so say why instead of claiming it is gone.
            $error = $this->parent->getRedirectsRepo()->deleteRedirect($id);
            if ($error !== '') {
                return __('Error:', '404-solution') . ' ' . esc_html($error);
            }
            return __('Redirect Removed Successfully!', '404-solution');
        }

        return '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DeleteRedirectActionHandler::class);
}
