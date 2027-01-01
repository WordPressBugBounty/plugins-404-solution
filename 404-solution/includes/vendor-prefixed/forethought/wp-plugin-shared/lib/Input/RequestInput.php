<?php
/** The one place shipped code reads request superglobals. */

declare(strict_types=1);

// phpcs:disable WordPress.Security.NonceVerification -- a generic request reader cannot hold a nonce check; the Forethought RequestInputNonce sniff makes every caller that takes a POST, REQUEST or FILES source verify one

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input;

/**
 * The one place the plugin reads request input.
 *
 * WordPress.org rule: every `$_GET`, `$_POST`, `$_REQUEST`, `$_COOKIE`, `$_SERVER` and `$_FILES` value is
 * unslashed and sanitized at the line it is read, even when it is validated later. Each source below hands
 * out RequestSource, whose typed reads check that the key exists and holds the expected shape, then return
 * the value unslashed once and sanitized for its type; an absent key or a value of the wrong shape (an array
 * in `?x[]=1`) is null. Nothing else in shipped code touches a request superglobal (enforcer rule S14 in
 * forethought/wp-plugin-shared fails the check if it does, see docs/request-input-design.md), so a new
 * reader cannot skip the sanitizing.
 *
 * Callers that need the exact bytes of a value (a signed token, a nonce) get them unchanged: tokens and
 * nonces contain none of the characters `sanitize_text_field()` removes (angle brackets, percent octets,
 * control characters, runs of whitespace). A signed REST body is not read here: RestInput::rawBody() returns
 * its exact bytes for verification.
 *
 * Uploaded files are read by file(), which never unslashes: PHP does not slash `$_FILES`, and core's
 * wp_magic_quotes() does not touch it.
 *
 * The class also owns the four writes to request state that shipped code needs. rememberCookie() makes a new
 * cookie readable, withRoute() sets the route a core list table renders under, followRoute() sets the screen
 * a refused redirect keeps rendering, and renameAjaxAction() sets the current name for released AJAX dispatch.
 */
final class RequestInput
{
    /** `$_GET`: the query string. */
    public static function query(): RequestSource
    {
        return new RequestSource(RequestSource::QUERY);
    }

    /** `$_POST`: a form post. */
    public static function post(): RequestSource
    {
        return new RequestSource(RequestSource::POST);
    }

    /** `$_REQUEST`: WordPress sets it to GET merged with POST, so a POST value wins. */
    public static function request(): RequestSource
    {
        return new RequestSource(RequestSource::REQUEST);
    }

    /**
     * One request value read only to classify the request, never to act on it: the admin-ajax action a
     * logger labels a record with, a correlation id a diagnostic echoes. It reads `$_REQUEST` as line() does
     * and returns a single string or null. It exists because such a read happens before any nonce can
     * exist and changes nothing, which request() (a nonce-sniff warning) cannot express. A value that is
     * stored, matched against data, or that selects what the request changes is read through a source in a
     * function that verifies a nonce.
     */
    public static function observe(string $name): ?string
    {
        return (new RequestSource(RequestSource::REQUEST))->line($name);
    }

    /** `$_COOKIE`: what the browser sent. */
    public static function cookie(): RequestSource
    {
        return new RequestSource(RequestSource::COOKIE);
    }

    /** `$_SERVER`: server and request-header variables such as `HTTP_ORIGIN`. */
    public static function server(): RequestSource
    {
        return new RequestSource(RequestSource::SERVER);
    }

    /** The HTTP method in upper case; GET when the server reports none (a CLI or cron request). */
    public static function method(): string
    {
        return strtoupper(self::server()->line('REQUEST_METHOD') ?? 'GET');
    }

    /**
     * One uploaded file as PHP reported it, each field cleaned for its type: the name by
     * `sanitize_file_name()`, the type by `sanitize_mime_type()`, the temporary path as text, the size and the
     * error code as integers. Null when the field was not uploaded or is not a single upload (a multiple
     * upload posts arrays). `$_FILES` is never unslashed.
     *
     * @return array{name:string,type:string,tmp_name:string,error:int,size:int}|null
     */
    public static function file(string $field): ?array
    {
        if (!isset($_FILES[$field]['name']) || !is_string($_FILES[$field]['name'])) {
            return null;
        }
        return [
            'name' => \sanitize_file_name($_FILES[$field]['name']),
            'type' => isset($_FILES[$field]['type']) && is_string($_FILES[$field]['type'])
                ? \sanitize_mime_type($_FILES[$field]['type']) : '',
            'tmp_name' => isset($_FILES[$field]['tmp_name']) && is_string($_FILES[$field]['tmp_name'])
                ? \sanitize_text_field($_FILES[$field]['tmp_name']) : '',
            'error' => isset($_FILES[$field]['error']) && is_int($_FILES[$field]['error'])
                ? \absint($_FILES[$field]['error']) : UPLOAD_ERR_NO_FILE,
            'size' => isset($_FILES[$field]['size']) && is_int($_FILES[$field]['size'])
                ? \absint($_FILES[$field]['size']) : 0,
        ];
    }

    /**
     * Makes a cookie the plugin just sent readable for the rest of this request, as the browser will send it on
     * the next one. WordPress slashes `$_COOKIE` at boot, so the value is written slashed: a later
     * cookie()->line() unslashes it back to `$value`, backslashes included.
     */
    public static function rememberCookie(string $name, string $value): void
    {
        $_COOKIE[$name] = \wp_slash($value);
    }

    /**
     * Makes the request carry the named query arguments of a destination the plugin meant to redirect to and
     * was not allowed to, so the page that keeps rendering shows that destination's screen. This is the
     * package's third write to request state, and it serves one job: a redirect-loop guard refused
     * `$destination`, the handler returns instead of redirecting, and the screen code later in the same request
     * reads its route (`subpage`) from the query string. Only the listed `$keys` are taken, and only those
     * that are a single string in the destination's query; each is written to `$_GET` slashed, as WordPress
     * slashes `$_GET` at boot, so a later query()->key() or line() reads it back unchanged. Unlike withRoute()
     * nothing is restored: the request is the page that keeps rendering.
     *
     * `$destination` is a URL the plugin built, not request input, and `$keys` are the plugin's own names.
     * Never pass a request value as either.
     *
     * @param string $destination The refused destination URL.
     * @param list<string> $keys The query arguments to adopt.
     */
    public static function followRoute(string $destination, array $keys): void
    {
        $query = \wp_parse_url($destination, PHP_URL_QUERY);
        if (!is_string($query)) {
            return;
        }
        $parts = [];
        parse_str($query, $parts);
        foreach ($keys as $key) {
            if (isset($parts[$key]) && is_string($parts[$key])) {
                $_GET[$key] = \wp_slash($parts[$key]);
            }
        }
    }

    /**
     * Lets admin-ajax dispatch, under its current name, an action that a page served by an earlier release still
     * sends. The package's fourth write to request state, with one job: WordPress reads the request action right
     * after admin_init (wp-admin/admin-ajax.php) and offers no filter. The sent action is compared exactly, as
     * WordPress dispatches, with each released name; on a match the request action becomes the current name. Query
     * and body arrays and every other key are left as they were, and nothing is restored: the request is the
     * dispatch that follows. The handler that runs still checks its own capability and nonce. Pass the plugin's own
     * constants, never request values.
     *
     * @param array<string, string> $renamed Released action name => current action name.
     * @return string|null The released name that was replaced, or null when the request sent none of them.
     */
    public static function renameAjaxAction(array $renamed): ?string
    {
        foreach ($renamed as $released => $current) {
            if (isset($_REQUEST['action']) && $released === $_REQUEST['action']) {
                $_REQUEST['action'] = $current;
                return $released;
            }
        }
        return null;
    }

    /**
     * Runs `$render` while `$_GET`, `$_REQUEST` and `$_SERVER['REQUEST_URI']` describe the plugin's own route,
     * and returns what `$render` returns. This is the package's second write to request state, after
     * rememberCookie(), and it serves one job: a core list table (`WP_List_Table`) reads the request directly
     * (`pagination()` and `print_column_headers()` build every link from `$_SERVER['REQUEST_URI']`,
     * `print_column_headers()` reads `$_GET['orderby']` and `$_GET['order']`, `get_pagenum()` reads
     * `$_REQUEST['paged']`), so a table drawn from an admin-ajax request (a screen verb or Heartbeat refresh)
     * would link back to admin-ajax.php. Drawn under the route, it links to the screen the plugin means.
     *
     * `$_GET` and `$_REQUEST` are set to `$query` and `REQUEST_URI` to `$requestUri`, and `PATH_INFO` is set
     * aside: core's `WP::parse_request()` reads it ahead of `REQUEST_URI`, and it describes the real request.
     * `$_POST`, `$_COOKIE` and every other `$_SERVER` key stay as they were. All are restored in a `finally`, so the
     * request is back as it was after a normal return, after an exception (which propagates) and for a nested
     * call (the inner call restores before the outer one). Only the `REQUEST_URI` and `PATH_INFO` keys are
     * restored, never the whole `$_SERVER`, and a key that was absent is absent again.
     *
     * `$query` and `$requestUri` are the plugin's own route, built from constants and values it has already
     * sanitized. They are not request input and are never cleaned, unslashed or slashed here. A caller must
     * not pass request values through this method: that would hand an unsanitized value to core's reads.
     * `$requestUri` is a path and query string, as the server reports it (`/wp-admin/tools.php?page=x&paged=2`).
     *
     * @template T
     * @param array<string, mixed> $query The route's query arguments, as `$_GET` should hold them.
     * @param string $requestUri The route's path and query string.
     * @param callable(): T $render Draws whatever reads the request; called with no arguments.
     * @return T What `$render` returned.
     */
    public static function withRoute(array $query, string $requestUri, callable $render)
    {
        $get = $_GET;
        $request = $_REQUEST;
        $server = $_SERVER;
        $_GET = $query;
        $_REQUEST = $query;
        $_SERVER['REQUEST_URI'] = $requestUri;
        unset($_SERVER['PATH_INFO']);
        try {
            return $render();
        } finally {
            $_GET = $get;
            $_REQUEST = $request;
            if (array_key_exists('REQUEST_URI', $server)) {
                $_SERVER['REQUEST_URI'] = $server['REQUEST_URI'];
            } else {
                unset($_SERVER['REQUEST_URI']);
            }
            if (array_key_exists('PATH_INFO', $server)) {
                $_SERVER['PATH_INFO'] = $server['PATH_INFO'];
            }
        }
    }
}
