<?php
/** Erase the data authorized for removal when WordPress deletes 404 Solution. */

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall\OtherCopies;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall\Uninstall;

// Security: Ensure this file is called by WordPress during uninstall
// WordPress core enforces the 'delete_plugins' capability in wp-admin/plugins.php
// before this file is ever reached, so no additional permission checks are needed.
// The WP_UNINSTALL_PLUGIN constant check prevents direct file access and is the
// WordPress-recommended security pattern per the Plugin Handbook.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// WordPress authorizes the admin delete. WP-CLI may run without a current user.
if (!defined('WP_CLI') && !current_user_can('activate_plugins')) {
    exit;
}

// A damaged install cannot say what may be erased. Let WordPress delete the files (the degraded admin page tells the
// owner to delete and reinstall) and keep the data for the next copy.
if (!is_file(__DIR__ . '/includes/vendor-prefixed/autoload.php')
        || !is_file(__DIR__ . '/includes/vendor-prefixed/forethought/wp-plugin-shared/lib/Uninstall/OtherCopies.php')) {
    require_once __DIR__ . '/includes/core/PhpErrorLogFallback.php';
    // The PHP-log boundary ships inside the bundle, so this line is written only when that one file survived.
    abj404_logPhpFallback('early-boot', '[UNINSTALL_RUNTIME_MISSING] includes/vendor-prefixed is incomplete, so the '
        . 'plugin data was kept. Reinstall 404 Solution and delete it again to erase the data.');
    return;
}

// Installed copies share this data and may already have loaded our namespace.
require_once __DIR__ . '/includes/vendor-prefixed/forethought/wp-plugin-shared/lib/Uninstall/OtherCopies.php';
if (OtherCopies::besides(__DIR__, ['404-solution.php'], ['404-solution'], 'either')) {
    return;
}

// Read version from main plugin file header (single source of truth)
if (!defined('ABJ404_VERSION')) {
    $abj404_header = get_file_data(__DIR__ . '/404-solution.php', array('Version' => 'Version'));
    define('ABJ404_VERSION', $abj404_header['Version']);
}

require_once __DIR__ . '/includes/vendor-prefixed/autoload.php';
require_once __DIR__ . '/includes/root-boot/Autoloader.php';
require_once __DIR__ . '/includes/core/PhpErrorLogFallback.php';
spl_autoload_register('abj404_autoloader');
Uninstall::run(require __DIR__ . '/includes/runtime-config.php');
