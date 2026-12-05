<?php

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WordPress's main query for the request being answered, built the way core builds it for a visit.
 *
 * A visit's 404 walk reads that query: the canonical pagination redirect asks it which post the address
 * resolved to and which page of it was requested, the dispatcher reads the comment page, and the "?p=N"
 * step reads the query variables. On a real 404 core has already built it. A tool that asks what a visit to
 * an address would get ({@see ABJ_404_Solution_RedirectForecast}) runs inside some other request (a REST call,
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
 * carry that verdict or it answers for addresses a visit never walks. Core sends the status line (and the
 * no-cache headers) right after the verdict. The request that asked is not that visit and sends nothing: the
 * one listener this class puts on `status_header` throws once the verdict is on the query, which stops
 * `handle_404()` before it sends anything.
 *
 * Left out on purpose: `parse_request` and `pre_handle_404` listeners (they belong to a visit; plugins act on
 * them, some end the request: a payment gateway's callback address, or claim the address as a page of their
 * own), `WP::query_posts()` (it can redirect a random search and end the request) and the post globals. Every
 * hook is put back as it was, and the work runs with the listeners in place. The verdict is core's for a
 * request outside wp-admin (core never 404s there), so a caller must not run inside an admin screen's address.
 */
class ABJ_404_Solution_WordPressMainQuery {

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
     * `WP::handle_404()`: core's verdict on whether the address is a 404, left on the main query, with the
     * `pre_handle_404` listeners set aside and the status line held back (see the class comment). The global
     * filter runs are rolled back too: a throw out of `apply_filters()` leaves the hook's name on
     * `$wp_current_filter`, which would show a request that is not running a `status_header` filter as
     * running one, and the runs are counted in `$wp_filters` (what `did_filter()` reads).
     *
     * @param WP $wp The object that parsed the request: the verdict reads its `query_vars`.
     * @return void
     */
    private static function settleTheStatusWithoutSendingIt($wp): void {
        $current = $GLOBALS['wp_current_filter'] ?? array();
        $hadCounts = array_key_exists('wp_filters', $GLOBALS);
        $counts = $GLOBALS['wp_filters'] ?? null;

        $holdsTheLine = new WP_Hook();
        $holdsTheLine->add_filter('status_header', static function (): void {
            throw new ABJ_404_Solution_ForecastStatusLineHeld();
        }, 0, 4);

        try {
            self::whileListenersOf('pre_handle_404', null, static function () use ($wp, $holdsTheLine): void {
                self::whileListenersOf('status_header', $holdsTheLine, static function () use ($wp): void {
                    $wp->handle_404();
                });
            });
        } catch (ABJ_404_Solution_ForecastStatusLineHeld $held) { // allow-silent-catch: the listener's deliberate stop once core has settled the verdict (see ForecastStatusLineHeld); it carries no failure
            // The verdict is on the query and nothing was sent: this is the stop the listener exists for.
            return;
        } finally {
            $GLOBALS['wp_current_filter'] = $current;
            if ($hadCounts) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- $wp_filters is WordPress core's own filter-run counter (wp-includes/plugin.php), put back as it was; the coding standard's list of core globals does not name it.
                $GLOBALS['wp_filters'] = $counts;
            } else {
                unset($GLOBALS['wp_filters']);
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
