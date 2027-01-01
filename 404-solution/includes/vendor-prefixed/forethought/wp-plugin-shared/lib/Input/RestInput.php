<?php

/** The one place shipped code reads a REST request. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input;

/**
 * The one place the plugin reads a REST request.
 *
 * WordPress.org rule: input is sanitized at the line it is read. RequestInput
 * does that for the PHP superglobals; this class does it for `WP_REST_Request`,
 * so no route handler takes a header, a URL or query parameter or a form field
 * from the request directly (enforcer rule S14 in forethought/wp-plugin-shared
 * fails the check if it does, see docs/request-input-design.md).
 *
 * Every string read here goes through `sanitize_text_field()`; arrays are cleaned
 * leaf by leaf and any other scalar (an integer or boolean from a JSON body) is
 * returned as it came. Nothing is passed through `wp_unslash()`: WordPress core
 * unslashes the query values, the form values and the headers before it builds
 * the request object (`WP_REST_Server::serve_request()` calls
 * `wp_unslash( $_GET )`, `wp_unslash( $_POST )` and `wp_unslash( $_SERVER )`;
 * read in WordPress 7.1.5, wp-includes/rest-api/class-wp-rest-server.php), a JSON
 * body is never slashed and `$_FILES` is never slashed, so a second unslash
 * would remove legitimate backslashes.
 *
 * Two reads are deliberate exceptions, both stated on the method:
 * - json(): a JSON body is structured data whose every field the receiving
 *   service validates against a closed contract (types, patterns, lengths,
 *   unknown keys refused) and rejects rather than rewrites, so no free-text
 *   cleaner is applied to the whole tree. Rewriting free text (a multi-line email
 *   template, a button description) with a single function would silently change
 *   what the merchant saved.
 * - rawBody(): the exact bytes of a signed webhook.
 */
final class RestInput
{
    /** A request header, such as `Origin` or `X-WP-Nonce`; null when the request has none. */
    public static function header(\WP_REST_Request $request, string $name): ?string
    {
        $value = $request->get_header($name);
        return is_string($value) ? sanitize_text_field($value) : null;
    }

    /**
     * One named parameter from the URL, the query string or a form or JSON body (core's order for a request with a body: a JSON body, a form body, the query string, then the URL pattern; the first that holds the key wins).
     *
     * @return mixed strings cleaned, arrays cleaned leaf by leaf, other scalars unchanged, null when absent
     */
    public static function param(\WP_REST_Request $request, string $key)
    {
        return self::clean($request->get_param($key));
    }

    /**
     * One named parameter exactly as sent, or null when it is absent or not a string: control characters are
     * removed and nothing else is changed (core has already unslashed REST values). Markup, `%xx` octets and
     * regular-expression syntax survive, so this is the read for a redirect pattern or a URL that is stored or
     * compared as typed, where param() would alter the bytes. Because markup is kept, the value is never
     * printed unescaped. The same read RequestSource::literal() is for the superglobals.
     */
    public static function literal(\WP_REST_Request $request, string $key): ?string
    {
        $value = $request->get_param($key);
        if (!is_string($value)) {
            return null;
        }
        $filtered = filter_var($value, FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW);
        return is_string($filtered) ? $filtered : null;
    }

    /**
     * One named parameter that holds a message a person typed, or null when it is absent or not a string: line breaks,
     * `%xx` octets and a lone `<` survive. The same read RequestSource::freeText() is for the superglobals.
     */
    public static function freeText(\WP_REST_Request $request, string $key): ?string
    {
        $value = $request->get_param($key);
        return is_string($value) ? FreeText::clean($value) : null;
    }

    /**
     * Every parameter of the request, cleaned as param() does.
     *
     * @return array<array-key, mixed>
     */
    public static function params(\WP_REST_Request $request): array
    {
        /** @var array<array-key, mixed> $clean */
        $clean = self::clean($request->get_params());
        return $clean;
    }

    /** One value captured by the route's own URL pattern, such as `mode` in `/stripe/(?P<mode>test|live)`; null when absent. */
    public static function urlParam(\WP_REST_Request $request, string $key): ?string
    {
        $value = $request->get_url_params()[$key] ?? null;
        return is_string($value) ? sanitize_text_field($value) : null;
    }

    /**
     * The whole query string, cleaned as param() does.
     *
     * @return array<array-key, mixed>
     */
    public static function queryParams(\WP_REST_Request $request): array
    {
        /** @var array<array-key, mixed> $clean */
        $clean = self::clean($request->get_query_params());
        return $clean;
    }

    /**
     * A form-encoded body, cleaned as param() does.
     *
     * @return array<array-key, mixed>
     */
    public static function formParams(\WP_REST_Request $request): array
    {
        /** @var array<array-key, mixed> $clean */
        $clean = self::clean($request->get_body_params());
        return $clean;
    }

    /**
     * A JSON body as decoded by core: an array, or null when the body is empty or not JSON.
     *
     * Not rewritten here, deliberately: every receiving service validates the
     * decoded fields against a closed contract schema and refuses what it does
     * not recognise (see the class comment for why a blanket cleaner is wrong).
     *
     * @return mixed
     */
    public static function json(\WP_REST_Request $request)
    {
        return $request->get_json_params();
    }

    /**
     * The exact bytes of the request body, for a signature check or a strict JSON decode.
     *
     * The Stripe webhook is verified over these bytes, so they must not be altered; the
     * caller sanitizes every field it takes out of the verified body. A request core built without a body
     * (an internal `rest_do_request()` dispatch never calls `set_body()`, and `get_body()` then returns null)
     * has no bytes: the result is an empty string, which fails any signature check.
     */
    public static function rawBody(\WP_REST_Request $request): string
    {
        return (string) $request->get_body();
    }

    /**
     * One uploaded file as PHP reported it, with each field cleaned for its type: the
     * name by `sanitize_file_name()`, the type by `sanitize_mime_type()`, the size and the
     * error code as integers and the temporary path as text. Null when the field was not uploaded.
     *
     * @return array{name:string,type:string,tmp_name:string,size:int,error:int}|null
     */
    public static function file(\WP_REST_Request $request, string $field): ?array
    {
        $file = $request->get_file_params()[$field] ?? null;
        if (!is_array($file)) {
            return null;
        }
        return [
            'name' => is_string($file['name'] ?? null) ? sanitize_file_name($file['name']) : '',
            'type' => is_string($file['type'] ?? null) ? sanitize_mime_type($file['type']) : '',
            'tmp_name' => is_string($file['tmp_name'] ?? null) ? sanitize_text_field($file['tmp_name']) : '',
            'size' => is_int($file['size'] ?? null) ? absint($file['size']) : 0,
            'error' => is_int($file['error'] ?? null) ? absint($file['error']) : UPLOAD_ERR_NO_FILE,
        ];
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function clean($value)
    {
        if (is_string($value)) {
            return sanitize_text_field($value);
        }
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $key => $item) {
                $clean[$key] = self::clean($item);
            }
            return $clean;
        }
        return $value;
    }
}
