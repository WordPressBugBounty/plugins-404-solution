<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\Opcache;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Post-upgrade opcache guard.
 *
 * PHP's opcache revalidates cached bytecode per file, on its own schedule
 * (`opcache.validate_timestamps` + a nonzero `opcache.revalidate_freq`). For a
 * few seconds after a plugin update the class graph can therefore be MIXED:
 * a file whose path is new to this release compiles fresh from disk, while a
 * file whose path is unchanged is still served as the previous release's
 * bytecode. If a parent and its subclass land on opposite sides of that split
 * and a method signature changed between the two releases, PHP raises an
 * uncatchable E_ERROR at class-linking time.
 *
 * Observed in production (westcoato.kinsta.cloud, 2026-07-18, PHP 8.4/8.5,
 * upgrade 4.2.0 -> 4.3.1):
 *
 *   Declaration of ABJ404_Solution_FunctionsPreg::substr(...) must be
 *   compatible with ABJ404_Solution_Functions::substr(...)
 *
 * `includes/core/Functions.php` is a path that only exists in 4.3.0+, so it
 * compiled fresh; `includes/php/FunctionsPreg.php` kept its path across the
 * upgrade, so the 4.2.0 bytecode was still cached. The same log shows a second,
 * independent symptom of the same mixed state one second earlier: 4.2.0
 * bytecode asking for `includes/sql/getRedirectsForViewStaged/...`, a directory
 * the 4.3.1 tree does not contain.
 *
 * Ordering, not coverage, is what makes this fixable. The fatal happens while
 * the autoloader links classes, so any mitigation that lives inside the booted
 * plugin (as the previous `invalidateOpcacheForCriticalFiles()` did) runs
 * strictly too late for the request that dies. This file is therefore required
 * and executed by `404-solution.php` BEFORE any other plugin file is required
 * and before `spl_autoload_register()`, so the invalidated files are recompiled
 * from disk for the very request that detects the upgrade.
 *
 * The file set is DERIVED, never hand-listed: see OpcacheFlushTargets.php, which
 * this file loads only once its version gate has decided a flush is due.
 *
 * What this CANNOT protect, stated plainly so nobody re-derives it: the upgrade
 * that first ships this guard. `404-solution.php` keeps its path across
 * releases, so a warm worker can be running the PREVIOUS release's bytecode of
 * the entry point itself -- and that bytecode has no call to this file. The
 * guard therefore protects every upgrade from the release that introduces it
 * onward, and the introducing upgrade still depends on opcache revalidating the
 * entry point on its own schedule. There is no way to fix that from inside the
 * plugin; code that is not running cannot invalidate itself.
 */
// allow-no-test-found: boot-time global functions executed from 404-solution.php before the autoloader exists; there is no class seam to name a same-named unit file after. Behavior is covered end-to-end by OpcacheInvalidateOnUpgradeTest (boot-order probe, derived-set coverage, gate, restrict_api guard, truncation).

/**
 * Name of the option holding the head (see abj404_opcache_head_id()) that last
 * wrote the version stamp. The stamp is per site or network but opcache is per
 * head, so a fatal on a head other than this one is the stamp-scope failure.
 */
if (!defined('ABJ404_OPCACHE_STAMP_HEAD_OPTION')) {
    define('ABJ404_OPCACHE_STAMP_HEAD_OPTION', 'abj404_opcache_stamp_head');
}

/**
 * Name of the option holding the plugin version whose files were last flushed
 * from opcache. Kept separate from `abj404_settings['DB_VERSION']` so the flush
 * happens exactly once per upgrade even when the database upgrade itself is
 * failing or repeatedly deferred.
 */
if (!defined('ABJ404_OPCACHE_VERSION_OPTION')) {
    define('ABJ404_OPCACHE_VERSION_OPTION', 'abj404_opcache_version');
}

if (!function_exists('abj404_opcache_api_is_restricted')) {
    /**
     * Decide whether `opcache_invalidate()` is callable from this file.
     *
     * Hosts can set `opcache.restrict_api` to a path prefix; PHP then emits an
     * E_WARNING and refuses the call for any script outside that prefix. Even
     * a suppressed `@opcache_invalidate()` warning is a wasted failing call on
     * such hosts (it once reached the email reporter 24 times in one debug zip).
     * Checking the prefix up front means we never make the restricted call at
     * all, instead of making it several hundred times and suppressing each one.
     *
     * @param mixed  $restrictSetting Raw value of the opcache.restrict_api ini setting.
     * @param string $callerFile      Absolute path of the file making the call.
     * @return bool True when the API must not be called from $callerFile.
     */
    function abj404_opcache_api_is_restricted($restrictSetting, $callerFile) {
        if (!is_string($restrictSetting)) {
            return false;
        }
        $prefix = trim($restrictSetting);
        if ($prefix === '') {
            return false;
        }
        if (!is_string($callerFile) || $callerFile === '') {
            return true;
        }
        // PHP compares the caller path against the prefix with a plain
        // case-sensitive prefix match on POSIX, case-insensitive on Windows.
        if (DIRECTORY_SEPARATOR === '\\') {
            return stripos($callerFile, $prefix) !== 0;
        }
        return strpos($callerFile, $prefix) !== 0;
    }
}

if (!function_exists('abj404_opcache_read_text_option')) {
    /**
     * Read one of this file's own string options, at network scope where there is one.
     *
     * @param string $name
     * @return string|null '' when nothing usable is stored; null when the options API is not available yet.
     */
    function abj404_opcache_read_text_option($name) {
        $network = function_exists('get_site_option');
        if (!$network && !function_exists('get_option')) {
            return null;
        }
        $stamp = $network ? get_site_option($name, '') : get_option($name, '');
        if (!is_string($stamp) && function_exists('wp_cache_delete')) {
            // A persistent object cache answered with a value this file never
            // writes (the plugin's shape-recovering reader is not loaded yet):
            // drop the cached entries so WordPress reads the options table.
            $multisite = $network && function_exists('is_multisite') && is_multisite();
            $networkId = $multisite && function_exists('get_current_network_id') ? (int) get_current_network_id() : 1;
            if ($multisite) {
                wp_cache_delete($networkId . ':' . $name, 'site-options');
                wp_cache_delete($networkId . ':notoptions', 'site-options');
            } else {
                wp_cache_delete($name, 'options');
                wp_cache_delete('notoptions', 'options');
                $allOptions = function_exists('wp_cache_get') ? wp_cache_get('alloptions', 'options') : false;
                if (!is_array($allOptions) || array_key_exists($name, $allOptions)) {
                    wp_cache_delete('alloptions', 'options');
                }
            }
            $stamp = $network ? get_site_option($name, '') : get_option($name, '');
        }
        return is_string($stamp) ? $stamp : '';
    }
}

if (!function_exists('abj404_opcache_read_version_stamp')) {
    /**
     * Read the plugin version whose files were last flushed from opcache.
     *
     * @return string|null Null when the options API is not available yet, which
     *                     means the change cannot be gated and must be skipped.
     */
    function abj404_opcache_read_version_stamp() {
        return abj404_opcache_read_text_option(ABJ404_OPCACHE_VERSION_OPTION);
    }
}

if (!function_exists('abj404_opcache_head_id_from')) {
    /**
     * A short, non-reversible identity for the PHP head (the process group that
     * owns one opcode cache): a hash of the host name, the moment the cache was
     * started and the SAPI. A restarted cache is a new head because it holds no
     * stale bytecode. The host name is hashed, never reported.
     *
     * @param string $host
     * @param int    $cacheStartTime
     * @param string $sapi
     * @return string 12 hex characters
     */
    function abj404_opcache_head_id_from($host, $cacheStartTime, $sapi) {
        return substr(hash('sha256', 'abj404-head|' . $host . '|' . (int) $cacheStartTime . '|' . $sapi), 0, 12);
    }
}

if (!function_exists('abj404_opcache_head_id')) {
    /**
     * Identity of the head running this request, or null when opcache does not
     * report when its cache started (no opcache, or its API is restricted).
     * opcache_get_status(false) is cheap: it omits the per-script list.
     *
     * @return string|null
     */
    function abj404_opcache_head_id() {
        if (!class_exists(Opcache::class, false)) {
            // Reachable before either autoloader exists (the guard) and after it (a fatal handler).
            $opcacheFile = dirname(__DIR__) . '/vendor-prefixed/forethought/wp-plugin-shared/lib/Capability/Opcache.php';
            if (!is_file($opcacheFile)) {
                return null;
            }
            require_once $opcacheFile;
        }
        if (abj404_opcache_api_is_restricted(ini_get('opcache.restrict_api'), __FILE__)) {
            return null;
        }
        $status = Opcache::status(false);
        $start = is_array($status) && is_array($status['opcache_statistics'] ?? null)
            ? ($status['opcache_statistics']['start_time'] ?? null) : null;
        if (!is_int($start)) {
            return null;
        }
        return abj404_opcache_head_id_from(function_exists('php_uname') ? php_uname('n') : '', $start, PHP_SAPI);
    }
}

if (!function_exists('abj404_opcache_guard_result')) {
    /**
     * Keep the guard's outcome for the rest of the request so a crash beacon can
     * report it. Pass the result to store it; call with no argument to read it.
     * Null means the guard never ran in this request (a stale entry point).
     *
     * @param array<string, mixed>|null $result
     * @return array<string, mixed>|null
     */
    function abj404_opcache_guard_result($result = null) {
        static $kept = null;
        if (is_array($result)) {
            $kept = $result;
        }
        $unchanged = $GLOBALS['abj404_opcache_boot_stamp'] ?? null;
        if ($kept === null && is_string($unchanged)) {
            return abj404_opcache_refresh_after_upgrade($unchanged);
        }
        return $kept;
    }
}

if (!function_exists('abj404_opcache_read_stamp_head')) {
    /**
     * The head that wrote the version stamp, read at the same scope as the stamp.
     * Read lazily by the crash beacon, never on the healthy request path.
     *
     * @return string|null
     */
    function abj404_opcache_read_stamp_head() {
        $head = abj404_opcache_read_text_option(ABJ404_OPCACHE_STAMP_HEAD_OPTION);
        return $head !== '' ? $head : null;
    }
}

if (!function_exists('abj404_opcache_write_version_stamp')) {
    /**
     * Record the plugin version whose files have now been flushed.
     *
     * Uses the network-wide option on multisite: opcache is per PHP worker, not
     * per blog, so one flush per network per release is the correct scope.
     *
     * @param string $version
     * @return bool
     */
    function abj404_opcache_write_version_stamp($version) {
        if (function_exists('update_site_option')) {
            return (bool) update_site_option(ABJ404_OPCACHE_VERSION_OPTION, $version);
        }
        if (function_exists('update_option')) {
            return (bool) update_option(ABJ404_OPCACHE_VERSION_OPTION, $version);
        }
        return false;
    }
}

if (!function_exists('abj404_opcache_write_stamp_head')) {
    /**
     * Record which head claimed the stamp. An empty string means the head could
     * not be identified, which also clears a previous head's claim.
     *
     * @param string $head
     * @return bool
     */
    function abj404_opcache_write_stamp_head($head) {
        if (function_exists('update_site_option')) {
            return (bool) update_site_option(ABJ404_OPCACHE_STAMP_HEAD_OPTION, $head);
        }
        if (function_exists('update_option')) {
            return (bool) update_option(ABJ404_OPCACHE_STAMP_HEAD_OPTION, $head);
        }
        return false;
    }
}

if (!function_exists('abj404_opcache_load_flush_tools')) {
    /**
     * Load the dependency-free wrappers and the flush-target derivation, and say whether this file may invalidate.
     * Only called once a flush is due, and before either autoloader is available.
     *
     * @return string '' when invalidation can proceed, else why it cannot.
     */
    function abj404_opcache_load_flush_tools() {
        $runtimeFile = dirname(__DIR__) . '/vendor-prefixed/forethought/wp-plugin-shared/lib/Capability/PhpRuntime.php';
        $opcacheFile = dirname(__DIR__) . '/vendor-prefixed/forethought/wp-plugin-shared/lib/Capability/Opcache.php';
        $targetsFile = __DIR__ . '/OpcacheFlushTargets.php';
        // A partial bundle cannot refresh OPcache.
        if (!is_file($runtimeFile) || !is_file($opcacheFile) || !is_file($targetsFile)) {
            return 'opcache-unavailable';
        }
        require_once $runtimeFile;
        require_once $opcacheFile;
        require_once $targetsFile;
        if (!PhpRuntime::isFunctionAvailable('opcache_invalidate')) {
            return 'opcache-unavailable';
        }
        if (abj404_opcache_api_is_restricted(ini_get('opcache.restrict_api'), __FILE__)) {
            return 'opcache-api-restricted';
        }
        return '';
    }
}

if (!function_exists('abj404_opcache_flush_stale_entry')) {
    /**
     * Drop this PHP process group's cached copies of the plugin, because the entry file it is running is from another
     * release than the files on disk. The entry goes last, and only after every other file was dropped: while the old
     * entry stays cached, requests keep skipping the plugin instead of linking an old class to a new one.
     *
     * The database stamp cannot decide this: it is shared by every server and PHP instance, and each one has its own
     * opcode cache.
     *
     * Cross-release contract: a cached entry from an earlier release calls this in a newer copy of this file, so the
     * name and the empty signature must stay.
     */
    function abj404_opcache_flush_stale_entry(): void {
        $reason = abj404_opcache_load_flush_tools();
        if ($reason === '') {
            // The directory walk, not the cached-script list: opcache_get_status(true) costs time in proportion to
            // every script on the host, and this can run on many requests.
            $collected = abj404_opcache_collect_plugin_php_files(ABJ404_PATH);
            $entry = str_replace('\\', '/', ABJ404_FILE);
            $reason = $collected['truncated'] ? 'plugin-directory-walk-truncated' : '';
            foreach ($collected['files'] as $file) {
                if (str_replace('\\', '/', $file) !== $entry && !Opcache::invalidate($file, true)) {
                    $reason = 'invalidate-refused';
                }
            }
            if ($reason === '' && !Opcache::invalidate(ABJ404_FILE, true)) {
                $reason = 'invalidate-refused';
            }
        }
        if ($reason === '') {
            return;
        }

        require_once dirname(__DIR__) . '/core/PhpErrorLogFallback.php';
        abj404_logPhpFallback('early-boot', 'Skipped for this request: PHP is running a cached plugin file from before '
            . 'the last update and could not drop it (' . $reason . '). If this message continues, restart PHP.');
    }
}

if (!function_exists('abj404_opcache_refresh_after_upgrade')) {
    /**
     * Flush stale plugin bytecode when the on-disk plugin version has changed.
     *
     * Must be called from `404-solution.php` before any other plugin file is
     * required. Returns a result record rather than a bare list so the boot path
     * can stash it for diagnostics without this function needing a logger (none
     * exists this early in the boot).
     *
     * Known limit, deliberately not engineered around: the version stamp lives
     * in the database, which is shared across a multi-server deployment, while
     * the opcode cache is per PHP master process. On such a deployment the node
     * that first observes the version change flushes; the others skip and fall
     * back to opcache's own timestamp revalidation, i.e. the behaviour every
     * node had before this guard existed. Making the stamp per-node would mean
     * inventing a node identity that survives restarts and is stable behind a
     * load balancer, which is a larger and more fragile problem than the
     * seconds-wide window it would close.
     *
     * @param string|null $observedStamp String already read at entry; null also covers a cache value of the wrong shape.
     * @return array{ran: bool, reason: string, invalidated: string[], scanned: int, truncated: bool, source: string, stamp_before: string|null, target: string|null}
     */
    function abj404_opcache_refresh_after_upgrade(?string $observedStamp = null) {
        $result = array(
            'ran' => false,
            'reason' => '',
            'invalidated' => array(),
            'scanned' => 0,
            'truncated' => false,
            'source' => '',
            'stamp_before' => null,
            'target' => defined('ABJ404_VERSION') ? (string) ABJ404_VERSION : null,
        );

        if (!defined('ABJ404_PATH') || !defined('ABJ404_VERSION')) {
            $result['reason'] = 'boot-constants-missing';
            return $result;
        }

        $stamp = $observedStamp ?? abj404_opcache_read_version_stamp();
        if ($stamp === null) {
            // Without a persistent stamp there is no way to make this one-time,
            // and flushing the plugin's whole bytecode set on every single
            // request is a worse bug than the one being fixed. opcache's own
            // timestamp revalidation stays the backstop.
            $result['reason'] = 'options-api-unavailable';
            return $result;
        }
        $result['stamp_before'] = $stamp;
        if ($stamp === (string) ABJ404_VERSION) {
            $result['reason'] = 'version-unchanged';
            return $result;
        }

        // Claim the upgrade BEFORE doing any work, not after. The stamp is what
        // makes this one-time, so if it cannot be persisted -- read-only replica,
        // full disk, options table missing -- then doing the work anyway means
        // repeating it on every single request from now on. On a host that falls
        // back to the directory walk that is seconds of boot time per request:
        // far worse than the seconds-wide staleness window being closed. Claim
        // first, and if the claim does not stick, do nothing at all.
        //
        // The cost of claiming first is that a request killed between the claim
        // and the flush leaves the flush undone. That degrades to exactly the
        // pre-guard behaviour (opcache revalidates on its own schedule), so the
        // trade is strictly in favour of claiming first.
        $result['ran'] = true;

        if (!abj404_opcache_write_version_stamp((string) ABJ404_VERSION)) {
            // update_option() also reports false when the stored value already
            // equals the new one, which here means a concurrent request claimed
            // this upgrade between our read and our write and is doing the flush.
            // Both outcomes mean "do nothing", but they are different facts and
            // the reason string is the only record either one leaves.
            $result['reason'] = (abj404_opcache_read_version_stamp() === (string) ABJ404_VERSION)
                ? 'claimed-by-concurrent-request'
                : 'stamp-write-failed';
            return $result;
        }
        abj404_opcache_write_stamp_head((string) abj404_opcache_head_id());

        $unavailable = abj404_opcache_load_flush_tools();
        if ($unavailable !== '') {
            $result['reason'] = $unavailable;
            return $result;
        }

        $collected = abj404_opcache_target_files(ABJ404_PATH);
        $result['scanned'] = count($collected['files']);
        $result['truncated'] = $collected['truncated'];
        $result['source'] = $collected['source'];

        foreach ($collected['files'] as $file) {
            // A file that is not currently cached returns false; that is a
            // normal outcome here, not an error, so only successes are recorded.
            if (Opcache::invalidate($file, true)) {
                $result['invalidated'][] = $file;
            }
        }

        $result['reason'] = 'version-changed';

        return $result;
    }
}
