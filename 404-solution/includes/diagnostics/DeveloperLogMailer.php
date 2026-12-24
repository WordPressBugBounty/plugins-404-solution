<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 developer log mailer, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and the released logging class builds it for the first developer log email.
 * Without this class that request ended on `Class "ABJ404_Solution_DeveloperLogMailer" not found`. It answers every call the
 * released code makes the way a request that must simply finish needs: send() reports that no mail was sent, so the released caller treats the email as failed and a later request sends it on the current code. Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
class ABJ404_Solution_DeveloperLogMailer {

    // No constructor: the 4.4.2 code builds this with a formatter, an archive builder and two loggers, and PHP ignores
    // an argument a constructor does not declare.

    /**
     * @param array<string, mixed> $payload
     * @param string $debugFilePath
     * @param string $oldDebugFilePath
     * @param string $zipFilePath
     * @param string $debugFilename
     * @return bool Never: nothing was mailed.
     */
    public function send(
        array $payload,
        string $debugFilePath,
        string $oldDebugFilePath,
        string $zipFilePath,
        string $debugFilename
    ): bool {
        return false;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DeveloperLogMailer::class);
}
