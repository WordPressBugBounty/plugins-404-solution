<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Write-side operations on the log subsystem: redirect-hit logging, queued
 * batch flush, lookup-table population, and the static pipeline-trace
 * decoder paired with the writer.
 */
interface ABJ404_Solution_LogWriteInterface {

    /**
     * Record what a visitor's request got. One request is one row: a hit logged after another in the
     * same request replaces it, so the row left is the last outcome the pipeline decided (the earlier
     * row's pipeline trace is kept when the later hit carries none).
     *
     * @param ABJ404_Solution_RedirectHitLogEntry $entry
     * @return void
     */
    public function logRedirectHit(ABJ404_Solution_RedirectHitLogEntry $entry): void;

    /**
     * @param array<string, mixed> $entry
     * @return void
     */
    public function queueLogEntry(array $entry): void;

    /** @return void */
    public function flushLogQueue(): void;

    /**
     * @param string $valueToInsert
     * @return int
     */
    public function insertLookupValueAndGetID($valueToInsert);

    /**
     * @param string $userName
     * @return int
     */
    public function getLookupIDForUser($userName);

    /** @return void */
    public function correctDuplicateLookupValues(): void;

    /**
     * @param string|null $raw
     * @return array<int, array{step: string, outcome: string, detail: string}>|null
     */
    public static function decompressPipelineTrace(?string $raw): ?array;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogWriteInterface::class);
}
