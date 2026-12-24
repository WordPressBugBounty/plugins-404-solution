<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 debug log entry grammar, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and the released debug log reader and support excerpt call it for every log line they read.
 * Without this class that request ended on `Class "ABJ404_Solution_DebugLogEntryFormat" not found`. It answers every call the
 * released code makes the way a request that must simply finish needs: a line is cut at the same byte budget and every chunk starts its own entry, so the request reads the log without growing an entry without bound. Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
final class ABJ404_Solution_DebugLogEntryFormat {

    /** @var int */
    const REPORT_EVIDENCE_MAX_BYTES = 262144;

    /** @var int */
    const ERROR_EXCERPT_MAX_BYTES = 65536;

    /** @var string */
    const TRUNCATION_MARKER = "\n[404 Solution] debug-log entry truncated.";

    /**
     * @param string $line
     * @param bool $truncated Set to true when the line had to be cut.
     * @return string
     */
    public static function boundedLine(string $line, bool &$truncated): string {
        if (strlen($line) <= self::ERROR_EXCERPT_MAX_BYTES) {
            return $line;
        }
        $truncated = true;
        return substr($line, 0, self::ERROR_EXCERPT_MAX_BYTES - strlen(self::TRUNCATION_MARKER)) . self::TRUNCATION_MARKER;
    }

    /**
     * @param string $line
     * @param bool $isFirstChunkOfPhysicalLine
     * @return bool Never: every chunk starts its own entry, so no entry grows.
     */
    public static function isContinuation(string $line, bool $isFirstChunkOfPhysicalLine): bool {
        return false;
    }

    /**
     * @param string $entry
     * @param string $line
     * @param bool $truncated
     * @return void
     */
    public static function appendToText(string &$entry, string $line, bool &$truncated): void {
    }

    /**
     * @param array<int, string> $entry
     * @param int $entryBytes
     * @param bool $truncated
     * @param string $line
     * @return void
     */
    public static function appendToLines(array &$entry, int &$entryBytes, bool &$truncated, string $line): void {
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DebugLogEntryFormat::class);
}
