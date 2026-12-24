<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * WordPress's main query for the request being answered, built the way core builds it for a visit.
 *
 * A visit's 404 walk reads that query: the canonical pagination redirect asks it which post the address
 * resolved to and which page of it was requested, the dispatcher reads the comment page, and the "?p=N"
 * step reads the query variables. On a real 404 core has already built it. A tool that asks what a visit to
 * an address would get ({@see ABJ404_Solution_RedirectForecast}) runs inside some other request (a REST call,
 * a WP-CLI command), where the main query describes that request, not the address. For the length of the
 * work the main query is the one for the address in REQUEST_URI, and the one that was there is put back
 * afterwards, also when the work throws.
 *
 * Built from core's own steps, `WP::parse_request()`, a `WP_Query` run on its variables, then `WP::handle_404()`.
 * The address's own query string is handed to `parse_request()` as the extra query variables core gives
 * precedence to, so the calling request's `$_GET` never reaches the query.
 *
 * `handle_404()` is what decides whether a visit is a 404 at all: it marks the query a 404 when the address
 * found nothing (or asked for a page of a post past its last one) and leaves it as it is when WordPress has
 * an answer, a published page or post, a term archive or the home page. The front end's listener
 * ({@see abj404_404listener()}) runs the 404 walk only on a query core marked a 404, so a forecast must
 * carry that verdict or it answers for addresses a visit never walks. Core sets the status line and the
 * no-cache headers as part of the decision. Temporary filters suppress those writes during the forecast;
 * the caller keeps its own headers.
 *
 * Left out on purpose: `parse_request` and `pre_handle_404` listeners (they belong to a visit; plugins act on
 * them, some end the request: a payment gateway's callback address, or claim the address as a page of their
 * own), `WP::query_posts()` (it can redirect a random search and end the request) and the post globals. Every
 * hook is put back as it was, and the work runs with the listeners in place. The verdict is core's for a
 * request outside wp-admin (core never 404s there), so a caller must not run inside an admin screen's address.
 */
class ABJ404_Solution_WordPressMainQuery {

    /**
     * @template T
     * @param callable(): T $work
     * @return T What $work returns.
     */
    public static function whileBuiltForThisRequest(callable $work) {
        if (!class_exists('WP') || !class_exists('WP_Query')) {
            return $work();
        }
        $hadQuery = array_key_exists('wp_query', $GLOBALS);
        $query = $GLOBALS['wp_query'] ?? null;
        $hadTheQuery = array_key_exists('wp_the_query', $GLOBALS);
        $theQuery = $GLOBALS['wp_the_query'] ?? null;
        try {
            $wp = new WP();
            self::parseWithoutListeners($wp);
            // Core makes the main query the global before it runs it, so is_main_query() is true while the
            // query runs and the listeners that narrow "the main query" see this one.
            $mainQuery = new WP_Query();
            $GLOBALS['wp_the_query'] = $mainQuery;
            $GLOBALS['wp_query'] = $mainQuery;
            $mainQuery->query($wp->query_vars);
            self::settleTheStatusWithoutSendingIt($wp);
            return $work();
        } finally {
            if ($hadQuery) {
                $GLOBALS['wp_query'] = $query;
            } else {
                unset($GLOBALS['wp_query']);
            }
            if ($hadTheQuery) {
                $GLOBALS['wp_the_query'] = $theQuery;
            } else {
                unset($GLOBALS['wp_the_query']);
            }
        }
    }

    /**
     * `WP::parse_request()` for the address in REQUEST_URI with the `parse_request` listeners set aside, then
     * put back.
     *
     * @param WP $wp
     * @return void
     */
    private static function parseWithoutListeners($wp): void {
        $requestUri = RequestInput::server()->literal('REQUEST_URI') ?? '';
        $query = parse_url($requestUri, PHP_URL_QUERY);
        $variables = array();
        parse_str(is_string($query) ? $query : '', $variables);

        self::whileListenersOf('parse_request', null, static function () use ($wp, $variables): void {
            $wp->parse_request($variables);
        });
    }

    /**
     * Leave core's verdict on the main query and put back the caller's hooks, filter stack and headers.
     *
     * @param WP $wp The object that parsed the request: the verdict reads its `query_vars`.
     * @return void
     */
    private static function settleTheStatusWithoutSendingIt($wp): void {
        $current = $GLOBALS['wp_current_filter'] ?? array();
        $headers = self::preservedResponseHeaders();

        $holdsTheLine = new WP_Hook();
        // PHP ignores an empty header line, including its response code argument.
        $holdsTheLine->add_filter('status_header', static function (): string {
            return '';
        }, 0, 0);
        $holdsNoCache = new WP_Hook();
        $holdsNoCache->add_filter('nocache_headers', static function (): array {
            return array();
        }, 0, 0);

        try {
            self::whileListenersOf('pre_handle_404', null, static function () use ($wp, $holdsTheLine, $holdsNoCache): void {
                self::whileListenersOf('status_header', $holdsTheLine, static function () use ($wp, $holdsNoCache): void {
                    self::whileListenersOf('nocache_headers', $holdsNoCache, array($wp, 'handle_404'));
                });
            });
        } finally {
            $GLOBALS['wp_current_filter'] = $current;
            self::restoreResponseHeaders($headers);
        }
    }

    /**
     * Core's nocache_headers() removes Last-Modified even with an empty filter result.
     * Older core also sets X-Pingback in handle_404() when a resolved post allows pings.
     *
     * @return array<string, list<string>>
     */
    private static function preservedResponseHeaders(): array {
        $headers = array('last-modified' => array(), 'x-pingback' => array());
        foreach (headers_list() as $line) {
            $name = strtolower(explode(':', $line, 2)[0]);
            if (isset($headers[$name])) {
                $headers[$name][] = $line;
            }
        }
        return $headers;
    }

    /** @param array<string, list<string>> $original The caller's pending headers before core ran. */
    private static function restoreResponseHeaders(array $original): void {
        if (headers_sent()) {
            return;
        }
        $pending = self::preservedResponseHeaders();
        foreach ($original as $name => $lines) {
            if ($pending[$name] === $lines) {
                continue;
            }
            header_remove($name);
            foreach ($lines as $line) {
                header($line, false);
            }
        }
    }

    /**
     * Run $work with the listeners of one hook set aside (and, when given, another set of listeners in their
     * place), then put the hook back as it was, also when $work throws.
     *
     * @template T
     * @param string $hook The hook's name.
     * @param object|null $replacement A WP_Hook to stand in for the hook while $work runs, or null for none.
     * @param callable(): T $work
     * @return T What $work returns.
     */
    private static function whileListenersOf(string $hook, $replacement, callable $work) {
        $filters = self::registeredFilters();
        $hadListeners = array_key_exists($hook, $filters);
        $listeners = $hadListeners ? $filters[$hook] : null;
        $changes = $hadListeners || $replacement !== null;
        if ($changes) {
            unset($filters[$hook]);
            if ($replacement !== null) {
                $filters[$hook] = $replacement;
            }
            $GLOBALS['wp_filter'] = $filters;
        }
        try {
            return $work();
        } finally {
            if ($changes) {
                // The table as it is now (code that ran meanwhile may have registered other hooks), with this
                // hook's listeners back in it, or with the hook gone when the site had none.
                $now = self::registeredFilters();
                if ($hadListeners) {
                    $now[$hook] = $listeners;
                } else {
                    unset($now[$hook]);
                }
                $GLOBALS['wp_filter'] = $now;
            }
        }
    }

    /** @return array<string, mixed> WordPress's table of hooks and their listeners, empty when it has none. */
    private static function registeredFilters(): array {
        $filters = $GLOBALS['wp_filter'] ?? null;
        return is_array($filters) ? $filters : array();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_WordPressMainQuery::class);
}
