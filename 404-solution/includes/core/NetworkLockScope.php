<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Which synchronizer locks are network-wide, and the one way to run a lock operation on the network's main site.
 *
 * A lease row lives in the options table of the site serving the request, so a lock that must exclude every site of a
 * network (the n-gram rebuild and its schedule on a network-activated plugin, and the network maintenance batch) has to
 * live in ONE site's table. The main site's options table is the one core table that every site can reach and that is
 * uniquely keyed; sitemeta is not (its meta_key index is not unique, so concurrent inserts all succeed). The table is
 * chosen at call time, so every operation on a network-wide lease (take, release) runs inside {@see self::run()}.
 */
final class ABJ404_Solution_NetworkLockScope {

    /** The lock key of the network maintenance batch (network activation and network upgrade jobs). */
    public const NETWORK_MAINTENANCE_KEY = 'network_maintenance';

    /** Locks that contend across the whole network when the plugin is network-activated. */
    private const NETWORK_WIDE_WHEN_ACTIVATED = array('ngram_rebuild', 'ngram_schedule');

    /**
     * Whether a lock key must live on the main site.
     *
     * @param string $key The caller's lock key.
     * @return bool
     */
    public static function isNetworkWide(string $key): bool {
        if ($key === self::NETWORK_MAINTENANCE_KEY) {
            return function_exists('is_multisite') && is_multisite();
        }
        return in_array($key, self::NETWORK_WIDE_WHEN_ACTIVATED, true) && self::isNetworkActivated();
    }

    /**
     * Run a lock operation where the key's row lives: on the main site for a network-wide key, here otherwise.
     *
     * @template T
     * @param string $key The caller's lock key.
     * @param callable(): T $operation Reads or writes the lock's row.
     * @param T $unavailable What to answer when the main site cannot be reached (the lock then reads as busy).
     * @return T
     */
    public static function run(string $key, callable $operation, $unavailable) {
        if (!self::isNetworkWide($key)) {
            return $operation();
        }
        if (!function_exists('get_main_site_id')) {
            self::logUnavailable($key, 'get_main_site_id API unavailable');
            return $unavailable;
        }
        $mainSiteId = ABJ404_Solution_ExactInteger::read(get_main_site_id(), 1);
        if ($mainSiteId === null) {
            self::logUnavailable($key, 'invalid main site ID');
            return $unavailable;
        }
        return self::runAtSite($key, $mainSiteId, $operation, $unavailable);
    }

    /** Capture the selected site while its lease is acquired. */
    public static function currentSiteId(): ?int {
        return function_exists('get_current_blog_id')
            ? ABJ404_Solution_ExactInteger::read(get_current_blog_id(), 1) : null;
    }

    /**
     * Run an operation on the site's options table and restore the caller's site.
     * @template T
     * @param string $key Lock key for diagnostics.
     * @param int|null $siteId Site of the lease, or null when the site API is absent.
     * @param callable(): T $operation
     * @param T $unavailable
     * @return T
     */
    public static function runAtSite(string $key, ?int $siteId, callable $operation, $unavailable) {
        if ($siteId === null || self::currentSiteId() === $siteId) {
            return $operation();
        }
        foreach (array('get_current_blog_id', 'switch_to_blog', 'restore_current_blog') as $api) {
            if (!function_exists($api)) {
                self::logUnavailable($key, $api . ' API unavailable');
                return $unavailable;
            }
        }
        if (!switch_to_blog($siteId)) {
            self::logUnavailable($key, 'could not switch to the site that owns the lease row');
            return $unavailable;
        }
        try {
            return $operation();
        } finally {
            restore_current_blog();
        }
    }

    /** Whether the plugin is network-activated (false when the multisite API is missing, as in a minimal shutdown bootstrap). */
    private static function isNetworkActivated(): bool {
        if (!function_exists('is_multisite') || !is_multisite()) {
            return false;
        }
        if (!function_exists('is_plugin_active_for_network')) {
            require_once ABSPATH . '/wp-admin/includes/plugin.php';
        }
        return is_plugin_active_for_network(plugin_basename(ABJ404_FILE));
    }

    /** One warning naming the key and the cause; the caller treats the lock as busy. */
    private static function logUnavailable(string $key, string $cause): void {
        $logger = class_exists('ABJ404_Solution_ServiceLocator', false) ? ABJ404_Solution_ServiceLocator::get('logging') : null;
        if (is_object($logger) && method_exists($logger, 'warn')) {
            $logger->warn('Could not reach the storage site for lock ' . $key . ' (' . $cause . '); treating it as busy.');
        }
    }
}
