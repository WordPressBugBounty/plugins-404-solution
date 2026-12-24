<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Cross-request runtime state the database layer maintains: transient-backed
 * flags, plugin admin notices about DB issues, and the write-block status
 * that gates non-essential writes during disk-full / read-only cooldowns.
 */
interface ABJ404_Solution_DatabaseRuntimeStateInterface {

    /**
     * Set/get runtime flags (transients with option fallback).
     *
     * @param string $key
     * @param mixed $value
     * @param int $ttlSeconds
     * @return void
     */
    public function setRuntimeFlag(string $key, $value, int $ttlSeconds): void;

    /**
     * @param string $key
     * @return mixed
     */
    public function getRuntimeFlag(string $key);

    /**
     * Surface a plugin-specific admin notice about a DB issue.
     *
     * @param string $type
     * @param string $message
     * @param string $guidance
     * @param string $errorString
     * @param string $severity One of ABJ404_Solution_DatabaseNoticeStateHolder::SEVERITY_*.
     * @return void
     */
    public function setPluginDbNotice(string $type, string $message, string $guidance, string $errorString = '', string $severity = ABJ404_Solution_DatabaseNoticeStateHolder::SEVERITY_ERROR): void;

    /**
     * Clear the plugin DB notice only when its current type matches.
     *
     * @param string $type
     * @return void
     */
    public function clearPluginDbNoticeIfType(string $type): void;

    /**
     * @return bool True when a write-block cooldown is active (disk full or read-only).
     */
    public function isWriteBlockActive(): bool;

    /**
     * @return bool True when non-essential DB writes should be skipped.
     */
    public function shouldSkipNonEssentialDbWrites(): bool;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseRuntimeStateInterface::class);
}
