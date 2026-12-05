<?php

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capability\Opcache;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Flush-target derivation for the post-upgrade opcache guard.
 *
 * Answers one question for OpcacheUpgradeGuard.php: which plugin files may still
 * be served from the previous release's cached bytecode, and so must be
 * invalidated?
 *
 * The file set is DERIVED, never hand-listed: a hand-maintained list is
 * drift-prone by construction and would miss the next subclass that happens to
 * sit at a stable path. The derivation asks the opcode cache which of ITS
 * cached scripts live under the plugin directory, which is both exact (a file
 * the cache does not hold cannot be stale) and free of filesystem access. A
 * bounded directory walk is kept only as a fallback for hosts that expose
 * `opcache_invalidate()` without `opcache_get_status()`.
 *
 * Like the guard, this file runs before the autoloader is registered, so it is
 * plain global functions that call no plugin class. The guard requires it only
 * after its version gate has decided a flush is due: until then nothing but the
 * entry point and the guard itself may be included, because any other plugin
 * file could still be stale bytecode.
 */
// allow-no-test-found: boot-time global functions loaded by OpcacheUpgradeGuard.php before the autoloader exists; there is no class seam to name a same-named unit file after. Behavior is covered end-to-end by OpcacheInvalidateOnUpgradeTest (derived-set coverage, truncation, status-shape judgement).

if (!function_exists('abj404_opcache_scripts_under')) {
    /**
     * Select the cached scripts that live under the plugin directory.
     *
     * `opcache_get_status(true)` reports every script currently held in the
     * shared opcode cache, keyed by absolute path. That list IS the set of
     * files that can serve stale bytecode: a file the cache does not hold gets
     * compiled from disk on first include and cannot be stale by definition.
     * Filtering it by the plugin root therefore derives the exact target set
     * with no filesystem access at all, which is what makes this affordable to
     * run from the boot path.
     *
     * @param mixed  $scripts The `scripts` member of an opcache_get_status(true) result.
     * @param string $root    Absolute plugin directory, trailing separator optional.
     * @return string[] Absolute paths, sorted.
     */
    function abj404_opcache_scripts_under($scripts, $root) {
        if (!is_array($scripts) || !is_string($root) || $root === '') {
            return array();
        }
        // Compare with a single trailing separator on both sides so a sibling
        // plugin directory sharing our prefix (`404-solution-pro/`) cannot be
        // swept into the flush.
        $prefix = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $caseInsensitive = (DIRECTORY_SEPARATOR === '\\');

        $matched = array();
        foreach ($scripts as $path => $ignored) {
            if (!is_string($path) || $path === '') {
                continue;
            }
            $normalized = str_replace('\\', '/', $path);
            $isMatch = $caseInsensitive
                ? (stripos($normalized, $prefix) === 0)
                : (strpos($normalized, $prefix) === 0);
            if ($isMatch) {
                $matched[] = $path;
            }
        }
        sort($matched);

        return $matched;
    }
}

if (!function_exists('abj404_opcache_collect_plugin_php_files')) {
    /**
     * FALLBACK derivation: every PHP file the plugin can include at runtime.
     *
     * Only used when `opcache_get_status()` is unavailable (a host that put it
     * in `disable_functions` while leaving `opcache_invalidate()` callable).
     * The cached-script list is preferred because it is both exact and free;
     * this walk costs a stat per directory entry, which is a few milliseconds
     * on a release tree (~520 PHP files) but grows with whatever else the site
     * owner has left inside the plugin directory. Hence the caps.
     *
     * Walks $root breadth-first, skipping dot-directories (`.git`, `.queue`,
     * ...) and `node_modules`. Neither can hold PHP this plugin includes, and
     * both are excluded from the release package, so pruning them is a property
     * of the tree rather than a maintained exclusion list. Everything else is
     * included, so a future top-level source directory is covered without
     * anyone remembering to add it here.
     *
     * Symlinked directories are not followed. A self-referential link inside
     * the plugin directory would otherwise make this walk run forever at boot
     * (for example, a `vendor/vendor` link to its parent), and code reached only through
     * a link out of the plugin directory is not this plugin's bytecode to flush.
     *
     * Directories are read entry by entry (opendir/readdir), never listed whole
     * first: a scandir() of a directory with hundreds of thousands of entries
     * cannot be interrupted, so neither the clock nor a cap could bound it.
     *
     * @param string $root       Absolute directory to walk.
     * @param int    $maxFiles   Runaway guard on the PHP files collected; a plugin
     *                           release ships ~520 PHP files.
     * @param float  $maxSeconds Wall-clock budget, read for every entry. A stray
     *                           backup or media directory inside the plugin folder
     *                           can hold tens of thousands of entries on slow
     *                           shared storage; a boot-path walk must give up
     *                           rather than spend the request's whole execution
     *                           budget. Reported as truncated, never as full
     *                           coverage.
     * @param int    $maxEntries Runaway guard on every directory entry read, PHP
     *                           or not: a directory of non-PHP files adds nothing
     *                           to $maxFiles. A plugin release holds under 2000
     *                           entries in all.
     * @return array{files: string[], truncated: bool}
     */
    function abj404_opcache_collect_plugin_php_files($root, $maxFiles = 20000, $maxSeconds = 2.0, $maxEntries = 100000) {
        /** @var string[] $files */
        $files = array();
        $truncated = false;

        if (!is_string($root) || $root === '' || !is_dir($root) || $maxFiles < 1) {
            return array('files' => $files, 'truncated' => false);
        }

        // No clock adapter exists this early in the boot: the autoloader has
        // not been registered yet, by design. microtime() is the only option.
        $deadline = ($maxSeconds > 0) ? (microtime(true) + $maxSeconds) : null;

        $entriesRead = 0;

        /** @var string[] $pending */
        $pending = array(rtrim($root, '/\\'));
        while ($pending !== array()) {
            $directory = array_pop($pending);
            $handle = @opendir($directory);
            if ($handle === false) {
                // Unreadable directory (permissions, open_basedir). Skipping it
                // costs coverage of that subtree only; opcache's own timestamp
                // revalidation remains the backstop there.
                continue;
            }
            while (($entry = readdir($handle)) !== false) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                // Every entry read counts, whatever it is, and the clock is read
                // for each one: the bound is on what the walk reads, not on what
                // it finds.
                $entriesRead++;
                if ($entriesRead > $maxEntries || ($deadline !== null && microtime(true) > $deadline)) {
                    closedir($handle);
                    $truncated = true;
                    break 2;
                }
                $path = $directory . DIRECTORY_SEPARATOR . $entry;
                if (is_link($path)) {
                    continue;
                }
                if (is_dir($path)) {
                    if ($entry[0] === '.' || $entry === 'node_modules') {
                        continue;
                    }
                    $pending[] = $path;
                    continue;
                }
                if (substr($entry, -4) !== '.php') {
                    continue;
                }
                if (count($files) >= $maxFiles) {
                    closedir($handle);
                    $truncated = true;
                    break 2;
                }
                $files[] = $path;
            }
            closedir($handle);
        }

        sort($files);

        return array('files' => $files, 'truncated' => $truncated);
    }
}

if (!function_exists('abj404_opcache_scripts_from_status')) {
    /**
     * Decide whether an opcache_get_status() result can name our target files.
     *
     * Split out from the caller so this judgement is directly testable against
     * crafted status arrays; the shapes below are configurations a test process
     * cannot enter and leave at will.
     *
     * Returns null (meaning "ask the filesystem instead") when:
     *
     *  - the call failed, or the host reports opcache disabled for this SAPI;
     *  - `opcache.file_cache_only` is on. PHP omits the `scripts` key entirely
     *    then, because there is no shared-memory table to report. Treating
     *    "no scripts reported" as "nothing is cached" would be wrong, so we
     *    look at the disk instead. Measured caveat, so nobody re-derives it:
     *    on a PURE file-cache-only host neither `opcache_invalidate()` nor
     *    `opcache_reset()` can evict an entry (both operate on the shared
     *    memory table that does not exist there), so the flush is a no-op and
     *    opcache's own timestamp revalidation remains the only recovery. The
     *    fallback still matters for mixed setups, where a file cache backs a
     *    live shared-memory cache that this branch would otherwise skip;
     *  - the script list is present but empty. Either the cache is genuinely
     *    cold (the walk then invalidates nothing, costing a few milliseconds
     *    once) or the host is reporting something we do not understand. Both
     *    are better served by looking at the disk than by concluding there is
     *    no work to do.
     *
     * @param mixed  $status Return value of opcache_get_status(true).
     * @param string $root   Absolute plugin directory.
     * @return string[]|null Absolute paths, or null when the status cannot answer.
     */
    function abj404_opcache_scripts_from_status($status, $root) {
        if (!is_array($status)) {
            return null;
        }
        if (array_key_exists('opcache_enabled', $status) && !$status['opcache_enabled']) {
            return null;
        }
        if (!empty($status['file_cache_only'])) {
            return null;
        }
        if (!isset($status['scripts']) || !is_array($status['scripts']) || $status['scripts'] === array()) {
            return null;
        }
        return abj404_opcache_scripts_under($status['scripts'], $root);
    }
}

if (!function_exists('abj404_opcache_target_files')) {
    /**
     * Derive the set of plugin files whose bytecode may be stale.
     *
     * Preferred source is the shared opcode cache's own script list, which is
     * exact (only cached files can be stale) and costs no filesystem access.
     * The directory walk is the fallback for every configuration where that
     * list cannot answer; see abj404_opcache_scripts_from_status().
     *
     * @param string $root Absolute plugin directory.
     * @return array{files: string[], source: string, truncated: bool}
     */
    function abj404_opcache_target_files($root) {
        // Load the dependency-free capability boundary only after the upgrade
        // guard has been consulted. Loading any ordinary plugin class before
        // that decision would recreate the stale class-linking fatal this
        // guard exists to prevent.
        $opcacheFile = dirname(__DIR__) . '/vendor-prefixed/forethought/wp-plugin-shared/lib/Capability/Opcache.php';
        if (is_file($opcacheFile)) {
            require_once $opcacheFile;
            // Suppressed because a host with opcache compiled in but disabled
            // for this SAPI raises a warning here rather than returning false.
            $fromStatus = abj404_opcache_scripts_from_status(
                Opcache::status(true),
                $root
            );
            if ($fromStatus !== null) {
                return array(
                    'files' => $fromStatus,
                    'source' => 'opcache-script-list',
                    'truncated' => false,
                );
            }
        }

        $collected = abj404_opcache_collect_plugin_php_files($root);

        return array(
            'files' => $collected['files'],
            'source' => 'directory-walk',
            'truncated' => $collected['truncated'],
        );
    }
}
