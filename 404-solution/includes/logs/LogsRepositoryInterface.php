<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/LogReadQueryInterface.php';
require_once __DIR__ . '/LogPrivacyInterface.php';
require_once __DIR__ . '/LogWriteInterface.php';
require_once __DIR__ . '/LogHitsRebuildInterface.php';
require_once __DIR__ . '/LogHitsLifecycleInterface.php';

/**
 * Aggregate type that bundles the five log subsystem sub-interfaces. New
 * code should depend on the narrowest sub-interface it actually uses; this
 * composite stays so DataAccess and existing typed callers keep compiling.
 *
 * @see docs/dataaccess-refactor-plan.md Phase 3.
 */
interface ABJ404_Solution_LogsRepositoryInterface extends
    ABJ404_Solution_LogReadQueryInterface,
    ABJ404_Solution_LogPrivacyInterface,
    ABJ404_Solution_LogWriteInterface,
    ABJ404_Solution_LogHitsRebuildInterface,
    ABJ404_Solution_LogHitsLifecycleInterface {
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsRepositoryInterface::class);
}
