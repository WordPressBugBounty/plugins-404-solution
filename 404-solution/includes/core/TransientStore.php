<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The plugin's transient WRITE boundary, and the only place allowed to decide
 * what a refused `set_transient()` means.
 *
 * WordPress's transient API answers a question callers do not ask. `store()`'s
 * callers want to know "is the value I asked for in the store now"; the
 * primitive returns whether the STORED BYTES CHANGED:
 *
 *   - `update_option()` returns false for a write whose serialized value is
 *     already in the row, byte for byte (wp-includes/option.php compares
 *     `maybe_serialize($value) === maybe_serialize($old_value)` and returns
 *     early). Two requests publishing the same packet inside one wall-clock
 *     second are the common way to hit it.
 *   - `add_option()` returns false when the option already exists, which is
 *     the losing side of an add/add race whose winner stored the same thing.
 *
 * Both are the store agreeing with the caller, and reading them as failure
 * produces a diagnostic about work that was already done, plus whatever
 * "recovery" the caller announces for it. That reached production twice: as
 * `[SUGGESTION_CACHE_WRITE_FAILED]` (report 395) and, through the same
 * primitive one layer down, as WordPress's own `could_not_set` cron error
 * (reports 276 / 285 / 292, settled by {@see ABJ404_Solution_CronWriteOutcome}).
 *
 * So the verdict comes from the durable end state: write, and when the store
 * declines, read back and compare. Only a store that does not hold the
 * requested value afterwards has failed, and that case still reports, because
 * a full options table and a downed object cache are real and the caller's
 * fallback is real work.
 *
 * The fixed names still use WordPress transients. Computed keys from a
 * released caller are written to the same cache table as current callers.
 */
class ABJ404_Solution_TransientStore {

    /**
     * Store a transient and confirm the requested value. A computed key can
     * be claimed by a reader before the cache write is confirmed.
     *
     * @param string $key Transient key (already namespaced by the caller).
     * @param mixed $value Value to store. Encoded by the selected store.
     * @param int $ttlSeconds Transient lifetime in seconds.
     * @return bool True when the selected store confirms $value was stored.
     */
    public static function store(string $key, $value, int $ttlSeconds): bool {
        // The caller decides whether $value is worth caching.
        switch ($key) {
            case 'abj404_broken_links_scan':
                // allow-cache-empty: a completed scan can find no broken links.
                $changed = function_exists('set_transient') && set_transient('abj404_broken_links_scan', $value, $ttlSeconds);
                break;
            case 'abj404_gsc_data':
                // allow-cache-empty: a successful Search Console response can contain no results.
                $changed = function_exists('set_transient') && set_transient('abj404_gsc_data', $value, $ttlSeconds);
                break;
            case 'abj404_gsc_fetch_progress':
                // allow-cache-empty: GscFetchProgress assembles the progress record before calling this adapter.
                $changed = function_exists('set_transient') && set_transient('abj404_gsc_fetch_progress', $value, $ttlSeconds);
                break;
            default:
                return ABJ404_Solution_ExpiringKeyStore::set($key, $value, $ttlSeconds);
        }
        return $changed || self::holdsValue($key, $value);
    }

    /**
     * Whether the store currently holds $value under $key.
     *
     * Consulted after a refused write. A prior value or timeout can still be
     * cached after another request replaces the transient. Compare the fresh
     * value, allowing only for the options table's scalar-to-string round trip.
     *
     * @param string $key Transient key.
     * @param mixed $value The value the caller asked to store.
     * @return bool
     */
    public static function holdsValue(string $key, $value): bool {
        if (!function_exists('get_transient')) {
            return false;
        }
        if (!wp_using_ext_object_cache() && !wp_installing()) {
            ABJ404_Solution_OptionCacheInvalidator::site('_transient_' . $key);
            ABJ404_Solution_OptionCacheInvalidator::site('_transient_timeout_' . $key);
        }
        $stored = get_transient($key);
        // get_transient() cannot distinguish "absent" from "holds false", so an
        // absent-looking read is treated as a failed write. Conservative on
        // purpose: the caller keeps the behaviour it had before this class.
        if ($stored === false) {
            return false;
        }
        return self::isSameStoredValue($stored, $value);
    }

    /**
     * Compare a read-back value against the one that was requested, the way
     * the storage layer itself would.
     *
     * @param mixed $stored Value read back from the store.
     * @param mixed $requested Value the caller asked to store.
     * @return bool
     */
    private static function isSameStoredValue($stored, $requested): bool {
        if (is_array($stored) || is_object($stored) || is_array($requested) || is_object($requested)) {
            return self::serializeForComparison($stored) === self::serializeForComparison($requested);
        }
        if (is_bool($stored) || is_bool($requested) || $stored === null || $requested === null) {
            return $stored === $requested;
        }
        if (!is_scalar($stored) || !is_scalar($requested)) {
            return false;
        }
        // wp_options stores every scalar as a string, so an int written is an
        // int-shaped string read. Comparing the stored forms is what the round
        // trip actually preserves; `===` here would call every counter write a
        // failure the moment the store declined a no-op.
        return (string) $stored === (string) $requested;
    }

    /**
     * Serialize for comparison the way WordPress serializes for storage.
     *
     * @param mixed $value
     * @return string
     */
    private static function serializeForComparison($value): string {
        if (function_exists('maybe_serialize')) {
            $serialized = maybe_serialize($value);
            return is_string($serialized) ? $serialized : serialize($serialized);
        }
        return serialize($value);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_TransientStore::class);
}
