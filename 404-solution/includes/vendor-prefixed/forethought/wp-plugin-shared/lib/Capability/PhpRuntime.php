<?php

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability;

/**
 * Capability-safe boundary for PHP functions a hosting provider can remove.
 *
 * PHP 8 removes names in disable_functions from the function table, so a
 * direct call raises Error before a return-value check can help. PHP 7.4 emits
 * a warning and returns null for the same configuration. Callers use this
 * adapter so both runtimes degrade to one explicit return contract and the
 * capability decision exists in one place.
 */
final class PhpRuntime
{
    /**
     * Functions the shared runtime or a consumer invokes through this adapter.
     *
     * Hosts can omit the pcntl and OPcache extensions as a unit, so each has
     * its own adapter and list. The shared linters compose the union across
     * all three and flag direct use outside the adapters.
     */
    private const OWNED_FUNCTIONS = [
        'curl_exec',
        'curl_init',
        'disk_free_space',
        'disk_total_space',
        'error_log',
        'fastcgi_finish_request',
        'getenv',
        'gethostname',
        'getmypid',
        'getrusage',
        'ignore_user_abort',
        'ini_set',
        'link',
        'litespeed_finish_request',
        'posix_geteuid',
        'sleep',
        'sys_get_temp_dir',
        'sys_getloadavg',
    ];

    /** @return array<int, string> Functions whose direct use this boundary owns. */
    public static function ownedFunctions(): array
    {
        return self::OWNED_FUNCTIONS;
    }

    /** Whether a PHP function is callable on this host. */
    public static function isFunctionAvailable(string $name): bool
    {
        return \function_exists($name);
    }

    /** The real positive process ID, or null when the host withholds it. */
    public static function processId(): ?int
    {
        if (!self::isFunctionAvailable('getmypid')) {
            return null;
        }
        $pid = \getmypid();
        return is_int($pid) && $pid > 0 ? $pid : null;
    }

    /** Server hostname, or null when unavailable or invalid. */
    public static function hostname(): ?string
    {
        if (!self::isFunctionAvailable('gethostname')) {
            return null;
        }
        $hostname = \gethostname();
        return is_string($hostname) && $hostname !== '' ? $hostname : null;
    }

    /** @return array<string, int>|null Process resource counters, or null when unavailable. */
    public static function resourceUsage(): ?array
    {
        if (!self::isFunctionAvailable('getrusage')) {
            return null;
        }
        $usage = \getrusage();
        return is_array($usage) ? $usage : null;
    }

    /** Effective numeric OS user ID, or null when unavailable. */
    public static function effectiveUserId(): ?int
    {
        if (!self::isFunctionAvailable('posix_geteuid')) {
            return null;
        }
        return \posix_geteuid();
    }

    /** System temporary directory, or null when the host withholds it. */
    public static function temporaryDirectory(): ?string
    {
        if (!self::isFunctionAvailable('sys_get_temp_dir')) {
            return null;
        }
        $directory = \sys_get_temp_dir();
        return $directory !== '' ? $directory : null;
    }

    /** @return float|false */
    public static function diskFreeSpace(string $path)
    {
        return self::isFunctionAvailable('disk_free_space') ? @\disk_free_space($path) : false;
    }

    /** @return float|false */
    public static function diskTotalSpace(string $path)
    {
        return self::isFunctionAvailable('disk_total_space') ? @\disk_total_space($path) : false;
    }

    /** @return array<int, float>|false */
    public static function systemLoadAverage()
    {
        return self::isFunctionAvailable('sys_getloadavg') ? @\sys_getloadavg() : false;
    }

    /**
     * Set one INI directive for the rest of this request.
     *
     * Both parts are strings. Swapping them would ask ini_set() to set a
     * directive named "0" and leave `display_errors` on. At two 404 Solution
     * call sites that would print PHP notices into an AJAX response body,
     * which the canary ladder diagnoses. The keyed bag works on the PHP 7.4
     * floor and prevents that positional swap.
     *
     * @param array{directive: string, value: string} $setting
     * @return string|false Previous value, or false when unavailable/refused.
     */
    public static function setIni(array $setting)
    {
        return self::isFunctionAvailable('ini_set')
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- no WordPress API sets an arbitrary ini directive for one request, and the host's disable_functions list is honored before the call
            ? @\ini_set($setting['directive'], $setting['value']) : false;
    }

    /** Write the final PHP-log fallback, or return false when no sink exists. */
    public static function writeErrorLog(string $message): bool
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the last-resort sink when the plugin log itself cannot be written, so PHP's error log is the only place left to report that
        return self::isFunctionAvailable('error_log') && @\error_log($message);
    }

    /** Previous abort setting, or null when the host withholds this function. */
    public static function ignoreUserAbort(bool $ignore): ?int
    {
        if (!self::isFunctionAvailable('ignore_user_abort')) {
            return null;
        }
        return \ignore_user_abort($ignore);
    }

    /** One environment value, or null when it is unset or getenv is unavailable. */
    public static function environmentValue(string $name): ?string
    {
        if (!self::isFunctionAvailable('getenv')) {
            return null;
        }
        $value = \getenv($name);
        return is_string($value) ? $value : null;
    }

    /**
     * Full process environment, or null when getenv is unavailable.
     *
     * @return array<string, string>|null
     */
    public static function environment(): ?array
    {
        if (!self::isFunctionAvailable('getenv')) {
            return null;
        }
        $environment = \getenv();
        return is_array($environment) ? $environment : null;
    }

    /**
     * Fetch the URL with one short-lived cURL handle for both PHP handle types.
     *
     * @param non-empty-string $url
     * @return string|bool
     */
    public static function curlFetch(string $url, int $timeout)
    {
        if (!self::isFunctionAvailable('curl_init') || !self::isFunctionAvailable('curl_exec')) {
            return false;
        }
        // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_exec,WordPress.WP.AlternativeFunctions.curl_curl_init,WordPress.WP.AlternativeFunctions.curl_curl_setopt -- reads a local file:// path through cURL when file_get_contents is refused, and wp_remote_get supports only http and https URLs
        $handle = \curl_init();
        if ($handle === false) {
            return false;
        }
        \curl_setopt($handle, CURLOPT_URL, $url);
        \curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        \curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, $timeout);
        \curl_setopt($handle, CURLOPT_TIMEOUT, $timeout);
        if (defined('CURLOPT_NOSIGNAL')) {
            \curl_setopt($handle, CURLOPT_NOSIGNAL, true);
        }
        // The native handle stays local, so PHP releases either representation on return or exception.
        return \curl_exec($handle);
        // phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_exec,WordPress.WP.AlternativeFunctions.curl_curl_init,WordPress.WP.AlternativeFunctions.curl_curl_setopt
    }

    /** Wait for the requested seconds when the host provides sleep(). */
    public static function sleepSeconds(int $seconds): bool
    {
        return self::isFunctionAvailable('sleep') && \sleep($seconds) === 0;
    }

    /** Preserve a native link warning; absence itself is a quiet false result. */
    public static function hardLink(string $target, string $link): bool
    {
        return self::isFunctionAvailable('link') && \link($target, $link);
    }

    /** Finish an FPM response, or false when this SAPI does not expose it. */
    public static function finishFastcgiRequest(): bool
    {
        return self::isFunctionAvailable('fastcgi_finish_request') && \fastcgi_finish_request();
    }

    /** Finish a LiteSpeed response, or false when this SAPI does not expose it. */
    public static function finishLitespeedRequest(): bool
    {
        return self::isFunctionAvailable('litespeed_finish_request') && \litespeed_finish_request();
    }

    /**
     * Which of the given plugin-owned functions are not callable here, sorted.
     *
     * Takes the names rather than reading its own list, so a caller can ask
     * about the union across every capability boundary without this class
     * having to depend on the other two. The support fingerprint does this
     * so diagnostics can report when the host removed the pcntl extension.
     *
     * Configuration directives are deliberately not consulted or exposed.
     *
     * @param array<int, string> $owned
     * @return array<int, string>
     */
    public static function disabledAmong(array $owned): array
    {
        $disabled = [];
        foreach ($owned as $name) {
            if (!self::isFunctionAvailable($name)) {
                $disabled[] = $name;
            }
        }
        sort($disabled, SORT_STRING);
        return $disabled;
    }
}
