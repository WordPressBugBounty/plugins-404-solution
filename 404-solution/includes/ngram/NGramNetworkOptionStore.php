<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Network-aware option storage helper for the n-gram cache rebuild
 * subsystem.
 *
 * In a multisite network-activated installation, n-gram rebuild
 * progress (offset, current site, total sites, initialization flag)
 * must be shared across all sites in the network so each scheduled
 * batch sees the same state. In a per-site install, the same options
 * live in `wp_options`.
 *
 * A null value is this adapter's absence contract. WordPress persists a null
 * update as an empty string, so nullable reads normalize that legacy marker
 * and nullable writes use the matching delete API.
 *
 * This collaborator picks the right WordPress option API (site option
 * vs option) based on `is_plugin_active_for_network(ABJ404_FILE)` and
 * surfaces a stable get/set contract to callers (scheduler, async
 * batch runner, orchestrator).
 */
class ABJ404_Solution_NGramNetworkOptionStore {

    /**
     * Returns true when the plugin is network-activated in a multisite
     * install — i.e. one shared activation across all sites.
     *
     * Falls through to false on single-site (no `is_multisite()`).
     *
     * @return bool
     */
    public function isNetworkActivated() {
        if (!is_multisite()) {
            return false;
        }

        if (!function_exists('is_plugin_active_for_network')) {
            require_once ABSPATH . '/wp-admin/includes/plugin.php';
        }

        return is_plugin_active_for_network(plugin_basename(ABJ404_FILE));
    }

    /**
     * Read a scalar progress option (flag, cursor, counter) from the
     * network-wide store when network-activated, otherwise from the
     * site-local store.
     *
     * The object cache answers before the options table does, and a
     * misbehaving one can answer with an array. Read as "unset", that lie
     * reschedules a rebuild the site finished or restarts a walk at zero, so
     * the read recovers the stored value instead
     * ({@see ABJ404_Solution_OptionShapeRead}).
     *
     * @param string $option_name
     * @param mixed $default
     * @return mixed Null means absent when the default is null.
     */
    public function getOption($option_name, $default = false) {
        return $this->read($option_name, $default, ABJ404_Solution_OptionShapeRead::SHAPE_SCALAR);
    }

    /**
     * Read an array option (a state record or site list) with the same
     * scoping and cache recovery as {@see getOption()}.
     *
     * @param string $option_name
     * @param mixed $default
     * @return mixed Null means absent when the default is null.
     */
    public function getArrayOption($option_name, $default = null) {
        return $this->read($option_name, $default, ABJ404_Solution_OptionShapeRead::SHAPE_ARRAY);
    }

    /**
     * @param string $option_name
     * @param mixed $default
     * @param string $shape
     * @return mixed
     */
    private function read($option_name, $default, string $shape) {
        $value = ABJ404_Solution_OptionShapeRead::read(array(
            'name' => (string)$option_name,
            'shape' => $shape,
            'default' => $default,
            'scope' => $this->isNetworkActivated()
                ? ABJ404_Solution_OptionShapeRead::SCOPE_NETWORK
                : ABJ404_Solution_OptionShapeRead::SCOPE_SITE,
        ));

        // WordPress serializes update_option($name, null) as an empty string.
        // Within this adapter, a nullable read represents absence, including
        // the empty-string clear marker written by older releases.
        return $default === null && $value === '' ? null : $value;
    }

    /**
     * Write an option to the network-wide store when network-activated,
     * otherwise to the site-local store.
     *
     * @param string $option_name
     * @param mixed $value
     * @return bool Null values delete the correctly scoped option.
     */
    public function updateOption($option_name, $value) {
        $network = $this->isNetworkActivated();
        switch ($option_name) {
            case 'abj404_ngram_pending_sites':
                $update = static fn (): bool => $network
                    ? update_site_option('abj404_ngram_pending_sites', $value)
                    : update_option('abj404_ngram_pending_sites', $value);
                break;
            case 'abj404_ngram_sites_completed':
                $update = static fn (): bool => $network
                    ? update_site_option('abj404_ngram_sites_completed', $value)
                    : update_option('abj404_ngram_sites_completed', $value);
                break;
            case 'abj404_ngram_last_site_id':
                $update = static fn (): bool => $network
                    ? update_site_option('abj404_ngram_last_site_id', $value)
                    : update_option('abj404_ngram_last_site_id', $value);
                break;
            case 'abj404_ngram_total_sites':
                $update = static fn (): bool => $network
                    ? update_site_option('abj404_ngram_total_sites', $value)
                    : update_option('abj404_ngram_total_sites', $value);
                break;
            case 'abj404_ngram_current_site_offset':
                $update = static fn (): bool => $network
                    ? update_site_option('abj404_ngram_current_site_offset', $value)
                    : update_option('abj404_ngram_current_site_offset', $value);
                break;
            case 'abj404_ngram_rebuild_offset':
                $update = static fn (): bool => $network
                    ? update_site_option('abj404_ngram_rebuild_offset', $value)
                    : update_option('abj404_ngram_rebuild_offset', $value);
                break;
            case 'abj404_ngram_rebuild_page_id':
                $update = static fn (): bool => $network
                    ? update_site_option('abj404_ngram_rebuild_page_id', $value)
                    : update_option('abj404_ngram_rebuild_page_id', $value);
                break;
            case 'abj404_ngram_current_site_page_id':
                $update = static fn (): bool => $network
                    ? update_site_option('abj404_ngram_current_site_page_id', $value)
                    : update_option('abj404_ngram_current_site_page_id', $value);
                break;
            case 'abj404_ngram_cache_initialized':
                $update = static fn (): bool => $network
                    ? update_site_option('abj404_ngram_cache_initialized', $value)
                    : update_option('abj404_ngram_cache_initialized', $value);
                break;
            case 'abj404_ngram_consecutive_failures':
                $update = static fn (): bool => $network
                    ? update_site_option('abj404_ngram_consecutive_failures', $value)
                    : update_option('abj404_ngram_consecutive_failures', $value);
                break;
            case 'abj404_ngram_cron_fallback_state':
                $update = static fn (): bool => $network
                    ? update_site_option('abj404_ngram_cron_fallback_state', $value)
                    : update_option('abj404_ngram_cron_fallback_state', $value);
                break;
            default:
                $logger = ABJ404_Solution_ServiceLocator::optional('logging');
                if ($logger !== null) {
                    $logger->warn('Cannot update an undeclared N-gram progress option.');
                }
                return false;
        }

        if ($value === null) {
            return $network ? delete_site_option($option_name) : delete_option($option_name);
        }
        return $update();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramNetworkOptionStore::class);
}
