<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\Opcache;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The facts a crash beacon carries about a fatal raised while plugin classes
 * link, so a mixed-version fatal (a stale parent or child file served from
 * opcache after an update, c17307) can be diagnosed from the report alone.
 *
 * Four groups, every one an allowlisted scalar (nothing here is a hostname or a
 * path outside the plugin directory; docs/diagnostic-catalog.md section 12.1):
 *   - guard:  the post-upgrade opcache guard's outcome in the crashing request;
 *   - stamp:  the version stamp it saw, the version on disk, and a hash identity
 *             of the PHP head now compared with the head that wrote the stamp;
 *   - opcache: the API limits that decide whether a flush can work at all;
 *   - files:  the failing file and the parent class's file named in the message,
 *             each as plugin-relative path, size, mtime, short content hash and
 *             whether opcache holds it.
 *
 * This runs inside the fatal handler, so it is a leaf: it loads no plugin class,
 * does one stat and one streamed hash per named file, and never asks opcache for
 * its script list (opcache_get_status(true) is a host-wide walk).
 *
 * collect() takes the environment as an explicit argument so it is a pure
 * function of its inputs; collectLive() is the only place that reads the host.
 */
final class ABJ404_Solution_LinkFailureEvidence {

    const VERSION = 1;

    /** The failing file and one parent file. */
    const MAX_FILES = 2;

    /** Boot-guard reasons and sources are short lowercase tokens; anything else is not forwarded. */
    const TOKEN_PATTERN = '/\A[a-z0-9-]{1,40}\z/D';

    /** A plugin-relative path: safe segments only, never absolute and never containing "..". */
    const RELATIVE_PATH_PATTERN = '#\A(?:[A-Za-z0-9_-][A-Za-z0-9_.-]*/)*[A-Za-z0-9_-][A-Za-z0-9_.-]*\z#D';

    /**
     * Collect from the live host, for the fatal that just happened.
     *
     * @param array{type?: int, message?: string, file?: string, line?: int} $fatal
     * @return array<string, mixed>
     */
    public static function collectLive(array $fatal, string $pluginDir): array {
        if (!function_exists('abj404_opcache_guard_result') && isset($GLOBALS['abj404_opcache_boot_stamp'])) {
            ABJ404_Solution_ReleaseBoundary::requireOnce(dirname(__DIR__) . '/root-boot/OpcacheUpgradeGuard.php');
        }
        $guard = function_exists('abj404_opcache_guard_result') ? abj404_opcache_guard_result() : null;
        $env = array(
            'head' => function_exists('abj404_opcache_head_id') ? abj404_opcache_head_id() : null,
            'stamp_head' => function_exists('abj404_opcache_read_stamp_head') ? abj404_opcache_read_stamp_head() : null,
            'restrict_api' => ini_get('opcache.restrict_api'),
            'file_cache_only' => ini_get('opcache.file_cache_only'),
            'revalidate_freq' => ini_get('opcache.revalidate_freq'),
            'invalidate_callable' => self::functionCallable('opcache_invalidate'),
            'php_version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'cached' => static function (string $path): ?bool {
                return class_exists(Opcache::class) ? Opcache::isScriptCached($path) : null;
            },
        );
        return self::collect($fatal, $pluginDir, is_array($guard) ? $guard : null, $env);
    }

    /**
     * @param array{type?: int, message?: string, file?: string, line?: int} $fatal
     * @param array<string, mixed>|null $guard Result record of abj404_opcache_refresh_after_upgrade(), or null when it never ran.
     * @param array<string, mixed> $env head, stamp_head, restrict_api, file_cache_only, revalidate_freq, invalidate_callable, php_version, sapi, cached(callable)
     * @return array<string, mixed>
     */
    public static function collect(array $fatal, string $pluginDir, ?array $guard, array $env): array {
        return array(
            'v' => self::VERSION,
            'guard' => self::guardGroup($guard),
            'stamp' => self::stampGroup($guard, $env),
            'php' => array(
                'version' => self::text($env['php_version'] ?? null),
                'sapi' => self::text($env['sapi'] ?? null),
            ),
            'opcache' => array(
                'restrict_api' => self::restrictApi($env['restrict_api'] ?? false, $pluginDir),
                'file_cache_only' => self::flag($env['file_cache_only'] ?? false),
                'revalidate_freq' => self::revalidationInterval($env['revalidate_freq'] ?? null),
                'invalidate_callable' => ($env['invalidate_callable'] ?? false) === true,
            ),
            'files' => self::fileGroup($fatal, $pluginDir, $env['cached'] ?? null),
        );
    }

    /**
     * The failing file and, when the message names one, the parent class's file.
     *
     * @param array{type?: int, message?: string, file?: string, line?: int} $fatal
     * @param mixed $cached fn(string $path): ?bool, opcache holds the script
     * @return list<array<string, mixed>>
     */
    private static function fileGroup(array $fatal, string $pluginDir, $cached): array {
        $files = array();
        $failing = self::text($fatal['file'] ?? null) ?? '';
        if ($failing !== '') {
            $files[] = array('role' => 'failing') + self::identify($failing, $pluginDir, $cached);
        }
        $parent = self::parentFile(self::text($fatal['message'] ?? null) ?? '');
        if ($parent !== null && $parent !== $failing) {
            $files[] = array('role' => 'parent') + self::identify($parent, $pluginDir, $cached);
        }
        return $files;
    }

    /**
     * The version stamp the guard saw and how the PHP head compares with the head that wrote it.
     *
     * @param array<string, mixed>|null $guard
     * @param array<string, mixed> $env
     * @return array<string, mixed>
     */
    private static function stampGroup(?array $guard, array $env): array {
        $head = self::nonEmptyText($env['head'] ?? null);
        $stampHead = self::nonEmptyText($env['stamp_head'] ?? null);
        if ($head === null || $stampHead === null) {
            $match = 'unknown';
        } else {
            $match = $head === $stampHead ? 'same' : 'different';
        }
        return array(
            'seen' => self::text($guard['stamp_before'] ?? null),
            'target' => self::text($guard['target'] ?? null),
            'head' => $head,
            'stamp_head' => $stampHead,
            'head_match' => $match,
        );
    }

    /**
     * Rebuild the evidence from a stored beacon through the allowlist; unknown
     * keys, absolute paths and free text are dropped, never forwarded.
     *
     * @param mixed $raw
     * @return array<string, mixed>|null
     */
    public static function normalize($raw): ?array {
        if (!is_array($raw) || ($raw['v'] ?? null) !== self::VERSION) {
            return null;
        }
        $php = self::section($raw, 'php');
        return array(
            'v' => self::VERSION,
            'guard' => self::normalizeGuard(self::section($raw, 'guard')),
            'stamp' => self::normalizeStamp(self::section($raw, 'stamp')),
            'php' => array('version' => self::version($php['version'] ?? null), 'sapi' => self::sapi($php['sapi'] ?? null)),
            'opcache' => self::normalizeOpcache(self::section($raw, 'opcache')),
            'files' => self::normalizeFiles($raw['files'] ?? null),
        );
    }

    /**
     * One named group of a stored beacon, or an empty group when it is absent or not an array.
     *
     * @param array<mixed, mixed> $raw
     * @return array<mixed, mixed>
     */
    private static function section(array $raw, string $key): array {
        $group = $raw[$key] ?? null;
        return is_array($group) ? $group : array();
    }

    /**
     * @param array<mixed, mixed> $guard
     * @return array<string, mixed>
     */
    private static function normalizeGuard(array $guard): array {
        if (($guard['status'] ?? null) !== 'recorded') {
            return array('status' => 'unavailable');
        }
        return array(
            'status' => 'recorded',
            'ran' => ($guard['ran'] ?? false) === true,
            'reason' => self::token($guard['reason'] ?? null),
            'invalidated' => self::integer($guard['invalidated'] ?? null) ?? 0,
            'scanned' => self::integer($guard['scanned'] ?? null) ?? 0,
            'truncated' => ($guard['truncated'] ?? false) === true,
            'source' => self::token($guard['source'] ?? null),
        );
    }

    /**
     * @param array<mixed, mixed> $stamp
     * @return array<string, mixed>
     */
    private static function normalizeStamp(array $stamp): array {
        $match = $stamp['head_match'] ?? null;
        return array(
            'seen' => self::version($stamp['seen'] ?? null),
            'target' => self::version($stamp['target'] ?? null),
            'head' => self::head($stamp['head'] ?? null),
            'stamp_head' => self::head($stamp['stamp_head'] ?? null),
            'head_match' => in_array($match, array('same', 'different'), true) ? $match : 'unknown',
        );
    }

    /**
     * @param array<mixed, mixed> $opcache
     * @return array<string, mixed>
     */
    private static function normalizeOpcache(array $opcache): array {
        $restrict = $opcache['restrict_api'] ?? null;
        $fileCacheOnly = $opcache['file_cache_only'] ?? null;
        return array(
            'restrict_api' => in_array($restrict, array('empty', 'allows-plugin', 'blocks-plugin'), true) ? $restrict : 'unavailable',
            'file_cache_only' => is_bool($fileCacheOnly) ? $fileCacheOnly : null,
            'revalidate_freq' => self::integer($opcache['revalidate_freq'] ?? null),
            'invalidate_callable' => ($opcache['invalidate_callable'] ?? false) === true,
        );
    }

    /**
     * @param mixed $rows The stored file rows.
     * @return list<array<string, mixed>>
     */
    private static function normalizeFiles($rows): array {
        if (!is_array($rows)) {
            return array();
        }
        $files = array();
        foreach (array_slice(array_values($rows), 0, self::MAX_FILES) as $row) {
            if (!is_array($row) || !in_array($row['role'] ?? null, array('failing', 'parent'), true)) {
                continue;
            }
            $cached = $row['cached'] ?? null;
            $files[] = array(
                'role' => $row['role'],
                'path' => self::relativePath($row['path'] ?? null),
                'size' => self::integer($row['size'] ?? null),
                'mtime' => self::integer($row['mtime'] ?? null),
                'hash' => self::head($row['hash'] ?? null),
                'cached' => is_bool($cached) ? $cached : null,
            );
        }
        return $files;
    }

    /**
     * @param array<string, mixed>|null $guard
     * @return array<string, mixed>
     */
    private static function guardGroup(?array $guard): array {
        if ($guard === null) {
            return array('status' => 'unavailable');
        }
        $invalidated = $guard['invalidated'] ?? 0;
        return array(
            'status' => 'recorded',
            'ran' => ($guard['ran'] ?? false) === true,
            'reason' => self::token($guard['reason'] ?? null),
            'invalidated' => is_array($invalidated) ? count($invalidated) : (self::integer($invalidated) ?? 0),
            'scanned' => self::integer($guard['scanned'] ?? null) ?? 0,
            'truncated' => ($guard['truncated'] ?? false) === true,
            'source' => self::token($guard['source'] ?? null),
        );
    }

    /**
     * Whether opcache's API may be called from the guard's own file, as a word.
     * The raw setting is a path prefix on the host and is never reported.
     *
     * @param mixed $setting
     */
    private static function restrictApi($setting, string $pluginDir): string {
        if (!is_string($setting)) {
            return 'unavailable';
        }
        if (trim($setting) === '') {
            return 'empty';
        }
        if (!function_exists('abj404_opcache_api_is_restricted')) {
            return 'unavailable';
        }
        return abj404_opcache_api_is_restricted($setting, rtrim($pluginDir, '/\\') . '/includes/root-boot/OpcacheUpgradeGuard.php')
            ? 'blocks-plugin' : 'allows-plugin';
    }

    /** @param mixed $value */
    private static function flag($value): ?bool {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return is_bool($parsed) ? $parsed : null;
    }

    /** The file that declares the parent class a "must be compatible with Parent::method" message names. */
    private static function parentFile(string $message): ?string {
        if (preg_match('/compatible with ([A-Za-z_][A-Za-z0-9_\\\\]*)::/', $message, $found) !== 1) {
            return null;
        }
        if (!class_exists($found[1], false) && !interface_exists($found[1], false)) {
            return null;
        }
        $file = (new ReflectionClass($found[1]))->getFileName();
        return is_string($file) ? $file : null;
    }

    /**
     * @param mixed $cached fn(string $path): ?bool, opcache holds the script
     * @return array{path: ?string, size: ?int, mtime: ?int, hash: ?string, cached: ?bool}
     */
    private static function identify(string $path, string $pluginDir, $cached): array {
        $readable = is_file($path) && is_readable($path);
        $hash = $readable ? @hash_file('sha256', $path) : false;
        $size = $readable ? @filesize($path) : false;
        $mtime = $readable ? @filemtime($path) : false;
        $state = null;
        if (is_callable($cached)) {
            $answer = $cached($path);
            $state = is_bool($answer) ? $answer : null;
        }
        return array(
            'path' => self::pluginRelative($path, $pluginDir),
            'size' => is_int($size) ? $size : null,
            'mtime' => is_int($mtime) ? $mtime : null,
            'hash' => is_string($hash) ? substr($hash, 0, 12) : null,
            'cached' => $state,
        );
    }

    /** The path relative to the plugin directory, or null for a file outside it. */
    private static function pluginRelative(string $path, string $pluginDir): ?string {
        $roots = array_filter(array(realpath($pluginDir), $pluginDir), 'is_string');
        $candidates = array_filter(array(realpath($path), $path), 'is_string');
        foreach ($roots as $root) {
            $prefix = rtrim(str_replace('\\', '/', $root), '/') . '/';
            foreach ($candidates as $candidate) {
                $normalized = str_replace('\\', '/', $candidate);
                if (strpos($normalized, $prefix) === 0) {
                    return self::relativePath(substr($normalized, strlen($prefix)));
                }
            }
        }
        return null;
    }

    /** @param mixed $value */
    private static function relativePath($value): ?string {
        return is_string($value) && preg_match(self::RELATIVE_PATH_PATTERN, $value) === 1 ? $value : null;
    }

    /** @param mixed $value */
    private static function token($value): string {
        return is_string($value) && preg_match(self::TOKEN_PATTERN, $value) === 1 ? $value : 'unrecognized';
    }

    /** @param mixed $value */
    private static function version($value): ?string {
        return is_string($value) && preg_match('/\A[0-9A-Za-z][0-9A-Za-z.+-]{0,31}\z/D', $value) === 1 ? $value : null;
    }

    /** @param mixed $value */
    private static function head($value): ?string {
        return is_string($value) && preg_match('/\A[a-f0-9]{12}\z/D', $value) === 1 ? $value : null;
    }

    /** @param mixed $value */
    private static function sapi($value): ?string {
        return is_string($value) && preg_match('/\A[a-z0-9-]{1,24}\z/D', $value) === 1 ? $value : null;
    }

    /** @param mixed $value */
    private static function text($value): ?string {
        return is_string($value) ? $value : null;
    }

    /** @param mixed $value */
    private static function nonEmptyText($value): ?string {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param mixed $value The raw INI interval in seconds. */
    private static function revalidationInterval($value): ?int {
        if (is_string($value)) {
            $value = filter_var($value, FILTER_VALIDATE_INT, FILTER_FLAG_ALLOW_OCTAL | FILTER_FLAG_ALLOW_HEX);
        }
        return self::integer($value);
    }

    /** @param mixed $value */
    private static function integer($value): ?int {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function functionCallable(string $name): bool {
        if (!function_exists($name)) {
            return false;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        return !in_array($name, $disabled, true);
    }
}
