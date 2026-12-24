<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Request-scoped context object that replaces $_REQUEST[ABJ404_PP] as an
 * intra-request message bus.
 *
 * Holds debug traces, cached permalink results, timing data, and per-request
 * ignore flags: all state that was previously smuggled through the HTTP
 * superglobal.
 */
class ABJ404_Solution_RequestContext {

    /** @var ABJ404_Solution_RequestContext|null */
    private static $instance = null;

    /** @var string Debug breadcrumb for error handler context. */
    public $debug_info = '';

    /** @var string JSON-encoded permalink results (fast-path cache for shortcode). */
    public $permalinks_found = '';

    /**
     * @var string The ABJ404_Solution_SpellingMatchScope key permalinks_found was computed for. A copy is
     *             only an answer for a reader asking for the same scope, so it is never served without it.
     */
    public $permalinks_found_scope = '';

    /** @var string JSON-encoded kept permalinks (for debug logging). */
    public $permalinks_kept = '';

    /** @var float|null Process start time for benchmarking. */
    public $process_start_time = null;

    /** @var string|false Reason to ignore this request (do not process). */
    public $ignore_donotprocess = false;

    /** @var string|false Reason to ignore this request (process ok). */
    public $ignore_doprocess = false;

    /**
     * @var bool True when the request's user agent is on the "Internal Process User Agents - Do Not Log"
     *           list: the request is left alone and leaves no log row. The folder list and admin URLs
     *           also set ignore_donotprocess but keep their log row, so this is a separate fact.
     */
    public $ignore_donotlog = false;

    /** @var string The requested URL stored for the shortcode to read. */
    public $requested_url = '';

    /**
     * Runs $work and puts every field back as it was before, also when $work throws. A walk of the front end
     * for some other address than the request's own (a forecast, {@see ABJ404_Solution_RedirectForecast})
     * fills the context with that address's ignore flags and permalinks, which are not the request's.
     *
     * @template T
     * @param callable(): T $work
     * @return T What $work returns.
     */
    public function whileUnchanged(callable $work) {
        $before = get_object_vars($this);
        try {
            return $work();
        } finally {
            foreach ($before as $field => $value) {
                $this->$field = $value;
            }
        }
    }

    /** @return ABJ404_Solution_RequestContext */
    public static function getInstance(): ABJ404_Solution_RequestContext {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Container factory entry point. Materializes the singleton lazily and
     * returns it so the DI container path and the direct-class-accessor
     * path share the same per-process message bus instance.
     *
     * @return self
     */
    public static function resolveForContainer(): ABJ404_Solution_RequestContext {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /** Reset the singleton (for tests). */
    public static function reset(): void {
        self::$instance = null;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RequestContext::class);
}
