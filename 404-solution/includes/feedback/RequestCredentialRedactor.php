<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the field-name list that 4.4.2 and 4.4.3 read from
 * their ClientTransportReport, which can run after an update replaced their
 * files. Nothing in the current release uses it.
 * Delete with 4.4.3 update support: delete this file and its classmap entry.
 */
final class ABJ404_Solution_RequestCredentialRedactor {

    const SENSITIVE_FIELD_NAMES =
        \ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\RequestCredentialRedactor::SENSITIVE_FIELD_NAMES;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RequestCredentialRedactor::class);
}
