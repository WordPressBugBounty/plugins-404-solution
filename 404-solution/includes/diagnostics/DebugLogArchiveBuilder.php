<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 debug log zip builder, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and the released logging class builds it on the first developer log email.
 * Without this class that request ended on `Class "ABJ404_Solution_DebugLogArchiveBuilder" not found`. It answers every call the
 * released code makes the way a request that must simply finish needs: build() reports "no archive", which is what the released code reads when ZipArchive is unavailable. Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
class ABJ404_Solution_DebugLogArchiveBuilder {

    /** The name of the manifest file inside the released archive. */
    const MANIFEST_ENTRY = 'abj404-archive-manifest.txt';

    /**
     * @param string $zipPath
     * @param string $debugFilePath
     * @param string $oldDebugFilePath
     * @param array<int, string> $additionalPaths
     * @return string The empty string: no archive was built.
     */
    public function build(string $zipPath, string $debugFilePath, string $oldDebugFilePath,
            array $additionalPaths = array()): string {
        return '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DebugLogArchiveBuilder::class);
}
