<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * KD-565: the calls the current code makes to DatabaseDriverCall methods that release 4.4.2 did not have, for the length of
 * a plugin update.
 *
 * WordPress replaces the plugin directory underneath a request that is already running. DatabaseDriverCall is loaded by
 * every request at boot (every plugin statement goes through it), so a request that booted on 4.4.2 holds 4.4.2's class
 * while the files it autoloads from then on are the next release's. That class has getVar() and no getPrimaryVar() or
 * preservingResult(), so a current caller that reached either ended the request on an undefined method: the initialization
 * lock and the redirect graph lock lost their redirect to the plugin's own catch, and a database error's own handling
 * (the mutation receipt, the diagnostics after a failed statement) died inside the handler. This class is new in the
 * current release, so it always loads from the current files, whichever DatabaseDriverCall is in memory (the autoloader of
 * a request that booted on 4.4.2 re-reads the classmap on a miss when the classmap changed on disk). A class that 4.4.2
 * also shipped cannot hold this code, because it can be 4.4.2's in memory too.
 *
 * Each method asks the class in memory whether it has the current method and, when it does not, does what 4.4.2 did at
 * that call: the read runs directly, with the ordinary routing and leaving wpdb reporting the read. The next request boots
 * on the current release and gets the current behavior. The check is a method_exists() on the class name, so it needs no
 * version or state of its own.
 *
 * Delete with 4.4.2 update support: delete this file and its classmap entry, and have each caller call
 * ABJ404_Solution_DatabaseDriverCall directly again.
 */
// allow-no-test-found: update-window fallback, covered by tests/PluginUpdateClassmapCompatibilityTest.php through child processes whose DatabaseDriverCall in memory is the frozen 4.4.2 file.
final class ABJ404_Solution_DatabaseDriverCallFallback {

    /**
     * Read one scalar on the writer connection the driver call selects, or through the ordinary routing when the driver
     * call in memory is 4.4.2's, which has no primary routing.
     *
     * @param object $wpdb The connection the caller would have called.
     * @param string $query
     * @return mixed The provider's exact scalar value.
     */
    public static function readPrimaryVar($wpdb, string $query) {
        if (method_exists(ABJ404_Solution_DatabaseDriverCall::class, 'getPrimaryVar')) { // @phpstan-ignore function.alreadyNarrowedType (the class in memory can be 4.4.2's, declared before the swap)
            // DAO-bypass-approved: read the lock on the connection that performs the guarded work, without query recovery retries.
            return ABJ404_Solution_DatabaseDriverCall::getPrimaryVar($wpdb, $query);
        }
        // DAO-bypass-approved: the released driver call has no primary routing; read the lock without query recovery retries.
        return ABJ404_Solution_DatabaseDriverCall::getVar($wpdb, $query);
    }

    /**
     * Run a bookkeeping read and leave wpdb reporting the statement it reported before, or, when the driver call in memory
     * is 4.4.2's, which has no such method, run the read and leave wpdb reporting it, as 4.4.2 did at every one of these
     * calls.
     *
     * @template T
     * @param object $wpdb The connection the bookkeeping runs on.
     * @param callable(): T $bookkeeping
     * @return T
     */
    public static function preservingResult($wpdb, callable $bookkeeping) {
        if (method_exists(ABJ404_Solution_DatabaseDriverCall::class, 'preservingResult')) { // @phpstan-ignore function.alreadyNarrowedType (the class in memory can be 4.4.2's, declared before the swap)
            return ABJ404_Solution_DatabaseDriverCall::preservingResult($wpdb, $bookkeeping);
        }
        return $bookkeeping();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseDriverCallFallback::class);
}
