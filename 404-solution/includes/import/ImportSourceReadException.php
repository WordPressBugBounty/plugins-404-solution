<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * A source-plugin database read did not establish a usable row set.
 *
 * The distinct type lets import and preview boundaries preserve partial writes
 * and report the cause without swallowing unrelated programming exceptions.
 */
final class ABJ404_Solution_ImportSourceReadException extends RuntimeException {
    public const FAILURE_CODE = 'ABJ404-IMPORT-SOURCE-READ-FAILED';

    public function __construct(string $message) {
        parent::__construct('[' . self::FAILURE_CODE . '] ' . $message);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ImportSourceReadException::class);
}
