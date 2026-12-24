<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Recovery copy for refused admin forms, shared by live handlers and compatibility callers.
 *
 * A request that started on 4.4.3 can already hold its AdminActionNonce class when these callers load.
 */
final class ABJ404_Solution_AdminFormVerificationNotice {

    public static function message(): string {
        return __('The form could not be verified. Reload the page and submit the form again.', '404-solution');
    }

    public static function queue(): void {
        ABJ404_Solution_WPNotices::registerAdminMessage(ABJ404_Solution_WPNotice::ERROR, self::message());
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AdminFormVerificationNotice::class);
}
