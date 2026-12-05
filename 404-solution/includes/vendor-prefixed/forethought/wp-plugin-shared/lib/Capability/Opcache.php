<?php

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capability;

/**
 * Capability-safe boundary for the OPcache functions.
 *
 * Hosts can omit the OPcache extension, and also gate opcache_get_status()
 * behind opcache.restrict_api independently of disable_functions. That makes
 * the host's ability to answer OPcache questions a separate capability.
 */
final class Opcache
{
    /** Functions this boundary owns; consumed by the disable-functions lint. */
    private const OWNED_FUNCTIONS = [
        'opcache_get_status',
        'opcache_invalidate',
        'opcache_is_script_cached',
    ];

    /** @return array<int, string> Functions whose direct use this boundary owns. */
    public static function ownedFunctions(): array
    {
        return self::OWNED_FUNCTIONS;
    }

    /**
     * The OPcache status array, or false when this host will not disclose it.
     *
     * `$includeScripts` has no default on purpose. True adds the per-script
     * map, which walks every script cached on the HOST (every site and plugin
     * sharing the pool), so its cost grows with the host. A caller must choose
     * it explicitly. Per-path questions belong to
     * isScriptCached().
     *
     * @return array<string, mixed>|false
     */
    public static function status(bool $includeScripts)
    {
        return \function_exists('opcache_get_status')
            ? @\opcache_get_status($includeScripts) : false;
    }

    /**
     * Whether OPcache holds a compiled entry for this one path: one hash
     * lookup, whatever the host has cached. Null (never false) when the
     * function is unavailable, so a missing API is not reported as "not
     * cached". Under opcache.restrict_api PHP answers false with a warning,
     * so a caller that must tell "restricted" from "not cached" checks that
     * setting first, as 404 Solution's OPcache generation probe does.
     */
    public static function isScriptCached(string $path): ?bool
    {
        return \function_exists('opcache_is_script_cached')
            ? (bool) @\opcache_is_script_cached($path) : null;
    }

    /** Attempt to invalidate one OPcache entry. */
    public static function invalidate(string $path, bool $force = false): bool
    {
        return \function_exists('opcache_invalidate')
            && @\opcache_invalidate($path, $force);
    }
}
