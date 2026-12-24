<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 error email formatter, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and the released logging class builds it together with the developer log mailer.
 * Without this class that request ended on `Class "ABJ404_Solution_ErrorEmailBodyFormatter" not found`. It answers every call the
 * released code makes the way a request that must simply finish needs: it builds an empty subject and body, and its mailer sends nothing. Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
class ABJ404_Solution_ErrorEmailBodyFormatter {

    /**
     * @param array<string, mixed> $payload
     * @return string
     */
    public function buildSubject(array $payload): string {
        return '';
    }

    /**
     * @param array<string, mixed> $payload
     * @param string $subject
     * @param string $debugFilename
     * @return string
     */
    public function buildBody(array $payload, string $subject, string $debugFilename): string {
        return '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ErrorEmailBodyFormatter::class);
}
