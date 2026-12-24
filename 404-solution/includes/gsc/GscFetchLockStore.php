<?php

// allow-no-test-found: exercised through GscFetchPipelineTest lock lifecycle and migration scenarios

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/GscConfig.php';

/** Persistence adapter for the GSC fetch lock's migration marker and the transient-era lock it replaced. */
final class ABJ404_Solution_GscFetchLockStore {

    /** @return mixed */
    public function atomicReadyAt() {
        return ABJ404_Solution_OptionShapeRead::scalar(ABJ404_Solution_GscConfig::ATOMIC_LOCK_READY_OPTION, false);
    }

    /**
     * The stored deadline, read past this request's cached copy of it.
     *
     * Consulted after a refused write, where the cached copy is exactly the
     * answer that cannot be trusted: `update_option()` reads the option before
     * it writes, so a key it found absent is in the `notoptions` cache by the
     * time the write comes back false, and a plain re-read would keep
     * reporting absent however the row actually ended up.
     *
     * @return mixed The raw stored value, or false when nothing is stored.
     */
    public function freshAtomicReadyAt() {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete(ABJ404_Solution_GscConfig::ATOMIC_LOCK_READY_OPTION, 'options');
            wp_cache_delete('notoptions', 'options');
        }
        return $this->atomicReadyAt();
    }

    public function persistAtomicReadyAt(int $readyAt): bool {
        return update_option(
            ABJ404_Solution_GscConfig::ATOMIC_LOCK_READY_OPTION,
            (string)$readyAt,
            false
        );
    }

    /** @return mixed */
    public function legacyOwner() {
        return get_transient(ABJ404_Solution_GscConfig::LOCK_TRANSIENT_KEY);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_GscFetchLockStore::class);
}
