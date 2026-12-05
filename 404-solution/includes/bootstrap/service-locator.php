<?php

if (!defined('ABSPATH')) {
    exit;
}

// Keep the boot entry stable and let the classloader resolve the locator separately after an update.
require_once __DIR__ . '/ServiceLocator.php';

// Retained classes from earlier releases call these globals after a mixed-generation update.
if (!function_exists('abj_service')) {
    /**
     * @param string $name Service identifier.
     * @return mixed Registered service instance.
     */
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Released caller symbol.
    function abj_service($name) {
        return ABJ_404_Solution_ServiceLocator::get($name);
    }
}

if (!function_exists('abj_service_optional')) {
    /**
     * @param string $name Service identifier.
     * @return mixed Registered service instance, or null if unavailable.
     */
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Released caller symbol.
    function abj_service_optional($name) {
        return ABJ_404_Solution_ServiceLocator::optional($name);
    }
}

if (!function_exists('abj_cron_scheduler')) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Released caller symbol.
    function abj_cron_scheduler(): ABJ_404_Solution_CronScheduler {
        return ABJ_404_Solution_ServiceLocator::cronScheduler();
    }
}

if (!function_exists('abj_cron_recurrence_migration')) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Released caller symbol.
    function abj_cron_recurrence_migration(): ABJ_404_Solution_CronRecurrenceMigration {
        return ABJ_404_Solution_ServiceLocator::cronRecurrenceMigration();
    }
}

if (!function_exists('abj_clock')) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Released caller symbol.
    function abj_clock(): ABJ_404_Solution_Clock {
        return ABJ_404_Solution_ServiceLocator::clock();
    }
}
