<?php
/** Typed, unslashed and sanitized reads of one request superglobal. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Input;

use InvalidArgumentException;

/**
 * The typed reads of one of `$_GET`, `$_POST`, `$_REQUEST`, `$_COOKIE` or `$_SERVER`.
 *
 * Get one from RequestInput::query(), post(), request(), cookie() or server().
 *
 * WordPress.org rule: every request value is unslashed and sanitized at the line that reads it, with the
 * most restrictive function that fits. Each primitive below therefore names its superglobal by literal
 * index in one of the shapes WordPress-Coding-Standards' ValidatedSanitizedInput sniff accepts, so the
 * release check sees the real line (see docs/request-input-design.md, section 3.3). The source is a
 * private integer and the same read is written once per superglobal, which is what keeps each line checkable.
 *
 * Every read returns null when the field is absent or has the wrong shape (an array where a string is
 * expected, or the reverse); the caller states its default with `??`. A string check comes first in every
 * scalar read because WordPress 5.0's sanitize_text_field() turns an array into "Array" with a notice.
 *
 * - key():      an identifier; lower-case a-z, 0-9, `_` and `-`.
 * - line():     one line of plain text; markup, line breaks and `%xx` octets removed.
 * - textarea(): several lines of plain text; markup removed, line breaks kept.
 * - text():     a written message or an encoded document; markup removed, line breaks, non-ASCII text and
 *               `%xx` octets kept as typed.
 * - literal(): a value matched against or stored exactly as sent (pattern, request URI, user agent, referrer);
 *               only control characters removed, markup kept, so never printed unescaped.
 * - url():      an address; `%xx` octets kept, a script scheme refused.
 * - email():    an address as sanitize_email() returns it, `''` when it is not valid.
 * - int():      an optional `-` and 1 to 18 decimal digits; the plugin applies its own bounds.
 * - flag():     a boolean spelling (`1`, `true`, `on`, `yes`).
 * - tick():     a checkbox or switch that counts only as the literal `1`.
 * - lines():    a flat list of plain-text lines.
 * - entry():    one string entry of an array field (`extras[id]`), read as line().
 * - json():     a JSON document under a byte ceiling; see JsonField for its field contract.
 * - names():    the field names the request carries, uncleaned, for a key-set check or a header scan.
 */
final class RequestSource
{
    /** @internal `$_GET` */
    public const QUERY = 1;
    /** @internal `$_POST` */
    public const POST = 2;
    /** @internal `$_REQUEST` (WordPress: GET merged with POST, POST wins) */
    public const REQUEST = 3;
    /** @internal `$_COOKIE` */
    public const COOKIE = 4;
    /** @internal `$_SERVER` */
    public const SERVER = 5;

    private int $source;

    /**
     * The id is checked here, so every `default:` branch below is the SERVER source.
     *
     * @internal Use RequestInput::query() and its siblings.
     * @param int $source One of the source constants.
     * @throws InvalidArgumentException When the id names no superglobal.
     */
    public function __construct(int $source)
    {
        if ($source < self::QUERY || $source > self::SERVER) {
            // The (int) cast is the escaping an integer needs when an exception message may be printed (WPCS EscapeOutput).
            throw new InvalidArgumentException('Unknown request source ' . (int) $source . '. Use RequestInput::query(), post(), request(), cookie() or server().');
        }
        $this->source = $source;
    }

    /** Whether the field is set, whatever its shape or value. */
    public function has(string $name): bool
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name]);
            case self::POST:
                return isset($_POST[$name]);
            case self::REQUEST:
                return isset($_REQUEST[$name]);
            case self::COOKIE:
                return isset($_COOKIE[$name]);
            default:
                return isset($_SERVER[$name]);
        }
    }

    /**
     * The names of every field the request carries, in request order, each as a string (PHP turns a numeric
     * name into an integer key). Names are request input too: they are not cleaned here, so a caller that
     * wants a value passes the name back to a typed read, and one that prints a name escapes it first. This
     * is for the two jobs that need the whole key set: a contract validator that rejects unexpected fields,
     * and a diagnostic that scans `HTTP_*` server variables.
     *
     * @return list<string>
     */
    public function names(): array
    {
        switch ($this->source) {
            case self::QUERY:
                return array_map('strval', array_keys($_GET));
            case self::POST:
                return array_map('strval', array_keys($_POST));
            case self::REQUEST:
                return array_map('strval', array_keys($_REQUEST));
            case self::COOKIE:
                return array_map('strval', array_keys($_COOKIE));
            default:
                return array_map('strval', array_keys($_SERVER));
        }
    }

    /** An identifier (verbs, hashes, cursors, request ids), or null. */
    public function key(string $name): ?string
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name]) && is_string($_GET[$name]) ? \sanitize_key(\wp_unslash($_GET[$name])) : null;
            case self::POST:
                return isset($_POST[$name]) && is_string($_POST[$name]) ? \sanitize_key(\wp_unslash($_POST[$name])) : null;
            case self::REQUEST:
                return isset($_REQUEST[$name]) && is_string($_REQUEST[$name]) ? \sanitize_key(\wp_unslash($_REQUEST[$name])) : null;
            case self::COOKIE:
                return isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? \sanitize_key(\wp_unslash($_COOKIE[$name])) : null;
            default:
                return isset($_SERVER[$name]) && is_string($_SERVER[$name]) ? \sanitize_key(\wp_unslash($_SERVER[$name])) : null;
        }
    }

    /** One line of plain text, or null. Tokens and nonces pass unchanged: they hold none of the characters removed. */
    public function line(string $name): ?string
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name]) && is_string($_GET[$name]) ? \sanitize_text_field(\wp_unslash($_GET[$name])) : null;
            case self::POST:
                return isset($_POST[$name]) && is_string($_POST[$name]) ? \sanitize_text_field(\wp_unslash($_POST[$name])) : null;
            case self::REQUEST:
                return isset($_REQUEST[$name]) && is_string($_REQUEST[$name]) ? \sanitize_text_field(\wp_unslash($_REQUEST[$name])) : null;
            case self::COOKIE:
                return isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? \sanitize_text_field(\wp_unslash($_COOKIE[$name])) : null;
            default:
                return isset($_SERVER[$name]) && is_string($_SERVER[$name]) ? \sanitize_text_field(\wp_unslash($_SERVER[$name])) : null;
        }
    }

    /** Several lines of plain text, or null. */
    public function textarea(string $name): ?string
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name]) && is_string($_GET[$name]) ? \sanitize_textarea_field(\wp_unslash($_GET[$name])) : null;
            case self::POST:
                return isset($_POST[$name]) && is_string($_POST[$name]) ? \sanitize_textarea_field(\wp_unslash($_POST[$name])) : null;
            case self::REQUEST:
                return isset($_REQUEST[$name]) && is_string($_REQUEST[$name]) ? \sanitize_textarea_field(\wp_unslash($_REQUEST[$name])) : null;
            case self::COOKIE:
                return isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? \sanitize_textarea_field(\wp_unslash($_COOKIE[$name])) : null;
            default:
                return isset($_SERVER[$name]) && is_string($_SERVER[$name]) ? \sanitize_textarea_field(\wp_unslash($_SERVER[$name])) : null;
        }
    }

    /** A written message or an encoded document with markup removed and everything else kept, or null. */
    public function text(string $name): ?string
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name]) && is_string($_GET[$name]) ? \wp_strip_all_tags(\wp_unslash($_GET[$name])) : null;
            case self::POST:
                return isset($_POST[$name]) && is_string($_POST[$name]) ? \wp_strip_all_tags(\wp_unslash($_POST[$name])) : null;
            case self::REQUEST:
                return isset($_REQUEST[$name]) && is_string($_REQUEST[$name]) ? \wp_strip_all_tags(\wp_unslash($_REQUEST[$name])) : null;
            case self::COOKIE:
                return isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? \wp_strip_all_tags(\wp_unslash($_COOKIE[$name])) : null;
            default:
                return isset($_SERVER[$name]) && is_string($_SERVER[$name]) ? \wp_strip_all_tags(\wp_unslash($_SERVER[$name])) : null;
        }
    }

    /**
     * A value that is matched against, compared or stored exactly as sent, or null: control characters are
     * removed and nothing else is changed. Markup, `%xx` octets, quotes, backslashes and regular-expression
     * syntax (`(?<year>\d+)`, a lookbehind) all survive, which is why this is the read for a redirect
     * pattern, a request URI, a user agent or a referrer, where line(), text() and url() would alter the very
     * bytes the plugin compares. Because markup is kept, the value is never printed unescaped.
     */
    public function literal(string $name): ?string
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name]) && is_string($_GET[$name])
                    ? self::literalOf(filter_var(\wp_unslash($_GET[$name]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            case self::POST:
                return isset($_POST[$name]) && is_string($_POST[$name])
                    ? self::literalOf(filter_var(\wp_unslash($_POST[$name]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            case self::REQUEST:
                return isset($_REQUEST[$name]) && is_string($_REQUEST[$name])
                    ? self::literalOf(filter_var(\wp_unslash($_REQUEST[$name]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            case self::COOKIE:
                return isset($_COOKIE[$name]) && is_string($_COOKIE[$name])
                    ? self::literalOf(filter_var(\wp_unslash($_COOKIE[$name]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            default:
                return isset($_SERVER[$name]) && is_string($_SERVER[$name])
                    ? self::literalOf(filter_var(\wp_unslash($_SERVER[$name]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
        }
    }

    /** filter_var() returns false for input it cannot filter; a string read is always a string or null. */
    private static function literalOf($filtered): ?string
    {
        return is_string($filtered) ? $filtered : null;
    }

    /** An address with `%xx` octets kept and a script scheme refused, or null. */
    public function url(string $name): ?string
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name]) && is_string($_GET[$name]) ? \esc_url_raw(\wp_unslash($_GET[$name])) : null;
            case self::POST:
                return isset($_POST[$name]) && is_string($_POST[$name]) ? \esc_url_raw(\wp_unslash($_POST[$name])) : null;
            case self::REQUEST:
                return isset($_REQUEST[$name]) && is_string($_REQUEST[$name]) ? \esc_url_raw(\wp_unslash($_REQUEST[$name])) : null;
            case self::COOKIE:
                return isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? \esc_url_raw(\wp_unslash($_COOKIE[$name])) : null;
            default:
                return isset($_SERVER[$name]) && is_string($_SERVER[$name]) ? \esc_url_raw(\wp_unslash($_SERVER[$name])) : null;
        }
    }

    /** An email address, `''` when the field holds an invalid one (as core returns), or null when absent. */
    public function email(string $name): ?string
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name]) && is_string($_GET[$name]) ? \sanitize_email(\wp_unslash($_GET[$name])) : null;
            case self::POST:
                return isset($_POST[$name]) && is_string($_POST[$name]) ? \sanitize_email(\wp_unslash($_POST[$name])) : null;
            case self::REQUEST:
                return isset($_REQUEST[$name]) && is_string($_REQUEST[$name]) ? \sanitize_email(\wp_unslash($_REQUEST[$name])) : null;
            case self::COOKIE:
                return isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? \sanitize_email(\wp_unslash($_COOKIE[$name])) : null;
            default:
                return isset($_SERVER[$name]) && is_string($_SERVER[$name]) ? \sanitize_email(\wp_unslash($_SERVER[$name])) : null;
        }
    }

    /**
     * One string entry of an array field, as line() reads it: `extras[id]` is entry('extras', 'id').
     * Null when the field is not an array or the entry is absent or not a string.
     */
    public function entry(string $name, string $key): ?string
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name][$key]) && is_array($_GET[$name]) && is_string($_GET[$name][$key])
                    ? \sanitize_text_field(\wp_unslash($_GET[$name][$key])) : null;
            case self::POST:
                return isset($_POST[$name][$key]) && is_array($_POST[$name]) && is_string($_POST[$name][$key])
                    ? \sanitize_text_field(\wp_unslash($_POST[$name][$key])) : null;
            case self::REQUEST:
                return isset($_REQUEST[$name][$key]) && is_array($_REQUEST[$name]) && is_string($_REQUEST[$name][$key])
                    ? \sanitize_text_field(\wp_unslash($_REQUEST[$name][$key])) : null;
            case self::COOKIE:
                return isset($_COOKIE[$name][$key]) && is_array($_COOKIE[$name]) && is_string($_COOKIE[$name][$key])
                    ? \sanitize_text_field(\wp_unslash($_COOKIE[$name][$key])) : null;
            default:
                return isset($_SERVER[$name][$key]) && is_array($_SERVER[$name]) && is_string($_SERVER[$name][$key])
                    ? \sanitize_text_field(\wp_unslash($_SERVER[$name][$key])) : null;
        }
    }

    /**
     * An integer: an optional `-` and 1 to 18 decimal digits, otherwise null. More than 18 digits is null
     * rather than PHP's silent saturation at PHP_INT_MAX. Bounds are the plugin's.
     */
    public function int(string $name): ?int
    {
        $line = $this->line($name);
        return $line !== null && preg_match('/\A-?[0-9]{1,18}\z/', $line) === 1 ? (int) $line : null;
    }

    /**
     * A finite number, or null. Takes what the SAPI itself supplies as well as a numeric string: PHP records
     * `REQUEST_TIME_FLOAT` and `REQUEST_TIME` in `$_SERVER` as a float and an int, which every string read
     * refuses. Anything that is not numeric, an array included, is null.
     */
    public function float(string $name): ?float
    {
        switch ($this->source) {
            case self::QUERY:
                $number = isset($_GET[$name]) && is_numeric($_GET[$name]) ? \floatval($_GET[$name]) : null;
                break;
            case self::POST:
                $number = isset($_POST[$name]) && is_numeric($_POST[$name]) ? \floatval($_POST[$name]) : null;
                break;
            case self::REQUEST:
                $number = isset($_REQUEST[$name]) && is_numeric($_REQUEST[$name]) ? \floatval($_REQUEST[$name]) : null;
                break;
            case self::COOKIE:
                $number = isset($_COOKIE[$name]) && is_numeric($_COOKIE[$name]) ? \floatval($_COOKIE[$name]) : null;
                break;
            default:
                $number = isset($_SERVER[$name]) && is_numeric($_SERVER[$name]) ? \floatval($_SERVER[$name]) : null;
        }
        return $number !== null && is_finite($number) ? $number : null;
    }

    /** A boolean spelling (`1`, `true`, `on`, `yes`) as true, anything else present as false, null when absent. */
    public function flag(string $name): ?bool
    {
        $key = $this->key($name);
        return $key === null ? null : filter_var($key, FILTER_VALIDATE_BOOLEAN);
    }

    /** True only for the literal `1` (`yes`, `on` and `true` are not ticks), false for any other value, null when absent. */
    public function tick(string $name): ?bool
    {
        $line = $this->line($name);
        return $line === null ? null : $line === '1';
    }

    /**
     * The keys of an array field, in request order, or null when the field is not an array. A form's repeated
     * rows (`rows[0][a]`, `rows[1][a]`) are walked through members() and cell(), so a caller can stop at its own
     * cap before reading the rest. The field is cleaned leaf by leaf with map_deep(), so a nested row never reaches
     * sanitize_text_field() as an array (WordPress 5.0 turns one into "Array" with a notice), and the keys are read
     * from the cleaned field.
     *
     * @return list<string>|null
     */
    public function members(string $name): ?array
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name]) && is_array($_GET[$name]) ? self::cleanKeys(array_keys(\map_deep(\wp_unslash($_GET[$name]), 'sanitize_text_field'))) : null;
            case self::POST:
                return isset($_POST[$name]) && is_array($_POST[$name]) ? self::cleanKeys(array_keys(\map_deep(\wp_unslash($_POST[$name]), 'sanitize_text_field'))) : null;
            case self::REQUEST:
                return isset($_REQUEST[$name]) && is_array($_REQUEST[$name]) ? self::cleanKeys(array_keys(\map_deep(\wp_unslash($_REQUEST[$name]), 'sanitize_text_field'))) : null;
            case self::COOKIE:
                return isset($_COOKIE[$name]) && is_array($_COOKIE[$name]) ? self::cleanKeys(array_keys(\map_deep(\wp_unslash($_COOKIE[$name]), 'sanitize_text_field'))) : null;
            default:
                return isset($_SERVER[$name]) && is_array($_SERVER[$name]) ? self::cleanKeys(array_keys(\map_deep(\wp_unslash($_SERVER[$name]), 'sanitize_text_field'))) : null;
        }
    }

    /**
     * Array keys as plain-text strings: keys are not unslashed by wp_unslash() on a value array, and an
     * integer key becomes its decimal string.
     *
     * @param array<int|string> $keys
     * @return list<string>
     */
    private static function cleanKeys(array $keys): array
    {
        $clean = array();
        foreach ($keys as $key) {
            $clean[] = \sanitize_text_field(\wp_unslash((string) $key));
        }
        return $clean;
    }

    /**
     * One field of one row of an array-of-arrays field (`rows[$row][$field]`) as line(), or null when the row
     * is not an array or the field is not a string.
     */
    public function cell(string $name, string $row, string $field): ?string
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name][$row][$field]) && is_array($_GET[$name]) && is_array($_GET[$name][$row]) && is_string($_GET[$name][$row][$field])
                    ? \sanitize_text_field(\wp_unslash($_GET[$name][$row][$field])) : null;
            case self::POST:
                return isset($_POST[$name][$row][$field]) && is_array($_POST[$name]) && is_array($_POST[$name][$row]) && is_string($_POST[$name][$row][$field])
                    ? \sanitize_text_field(\wp_unslash($_POST[$name][$row][$field])) : null;
            case self::REQUEST:
                return isset($_REQUEST[$name][$row][$field]) && is_array($_REQUEST[$name]) && is_array($_REQUEST[$name][$row]) && is_string($_REQUEST[$name][$row][$field])
                    ? \sanitize_text_field(\wp_unslash($_REQUEST[$name][$row][$field])) : null;
            case self::COOKIE:
                return isset($_COOKIE[$name][$row][$field]) && is_array($_COOKIE[$name]) && is_array($_COOKIE[$name][$row]) && is_string($_COOKIE[$name][$row][$field])
                    ? \sanitize_text_field(\wp_unslash($_COOKIE[$name][$row][$field])) : null;
            default:
                return isset($_SERVER[$name][$row][$field]) && is_array($_SERVER[$name]) && is_array($_SERVER[$name][$row]) && is_string($_SERVER[$name][$row][$field])
                    ? \sanitize_text_field(\wp_unslash($_SERVER[$name][$row][$field])) : null;
        }
    }

    /**
     * A flat list of plain-text lines, order kept and keys dropped. Null unless the field is an array of
     * strings: a nested array is refused before WordPress 5.0 can turn it into "Array" with a notice.
     *
     * @return list<string>|null
     */
    public function lines(string $name): ?array
    {
        switch ($this->source) {
            case self::QUERY:
                return isset($_GET[$name]) && is_array($_GET[$name]) && count($_GET[$name], COUNT_RECURSIVE) === count($_GET[$name])
                    ? array_values(array_map('sanitize_text_field', \wp_unslash($_GET[$name]))) : null;
            case self::POST:
                return isset($_POST[$name]) && is_array($_POST[$name]) && count($_POST[$name], COUNT_RECURSIVE) === count($_POST[$name])
                    ? array_values(array_map('sanitize_text_field', \wp_unslash($_POST[$name]))) : null;
            case self::REQUEST:
                return isset($_REQUEST[$name]) && is_array($_REQUEST[$name]) && count($_REQUEST[$name], COUNT_RECURSIVE) === count($_REQUEST[$name])
                    ? array_values(array_map('sanitize_text_field', \wp_unslash($_REQUEST[$name]))) : null;
            case self::COOKIE:
                return isset($_COOKIE[$name]) && is_array($_COOKIE[$name]) && count($_COOKIE[$name], COUNT_RECURSIVE) === count($_COOKIE[$name])
                    ? array_values(array_map('sanitize_text_field', \wp_unslash($_COOKIE[$name]))) : null;
            default:
                return isset($_SERVER[$name]) && is_array($_SERVER[$name]) && count($_SERVER[$name], COUNT_RECURSIVE) === count($_SERVER[$name])
                    ? array_values(array_map('sanitize_text_field', \wp_unslash($_SERVER[$name]))) : null;
        }
    }

    /**
     * The named fields that are present as strings, each read as line(); fields that were not named are
     * never returned.
     *
     * @param list<string> $names
     * @return array<string, string>
     */
    public function fields(array $names): array
    {
        $fields = [];
        foreach ($names as $name) {
            $value = $this->line($name);
            if ($value !== null) {
                $fields[$name] = $value;
            }
        }
        return $fields;
    }

    /**
     * A JSON document under a byte ceiling.
     *
     * The ceiling is applied before any per-byte work. A raw field longer than twice `$maxBytes` is refused
     * by one offset test, because slashing at most doubles a string, so the document could not have fit
     * anyway; a smaller one is unslashed, stripped of tags and measured exactly. Codes and the field
     * contract (no raw `<`) are on JsonField.
     *
     * @param int $maxBytes The ceiling; a value below 1 is read as 1.
     */
    public function json(string $name, int $maxBytes): JsonField
    {
        $max = max(1, $maxBytes);
        switch ($this->source) {
            case self::QUERY:
                if (!isset($_GET[$name]) || !is_string($_GET[$name])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_MISSING, 0, $max);
                }
                if (isset($_GET[$name][2 * $max])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_TRUNCATED, null, $max);
                }
                return self::decode(\wp_strip_all_tags(\wp_unslash($_GET[$name])), $max);
            case self::POST:
                if (!isset($_POST[$name]) || !is_string($_POST[$name])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_MISSING, 0, $max);
                }
                if (isset($_POST[$name][2 * $max])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_TRUNCATED, null, $max);
                }
                return self::decode(\wp_strip_all_tags(\wp_unslash($_POST[$name])), $max);
            case self::REQUEST:
                if (!isset($_REQUEST[$name]) || !is_string($_REQUEST[$name])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_MISSING, 0, $max);
                }
                if (isset($_REQUEST[$name][2 * $max])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_TRUNCATED, null, $max);
                }
                return self::decode(\wp_strip_all_tags(\wp_unslash($_REQUEST[$name])), $max);
            case self::COOKIE:
                if (!isset($_COOKIE[$name]) || !is_string($_COOKIE[$name])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_MISSING, 0, $max);
                }
                if (isset($_COOKIE[$name][2 * $max])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_TRUNCATED, null, $max);
                }
                return self::decode(\wp_strip_all_tags(\wp_unslash($_COOKIE[$name])), $max);
            default:
                if (!isset($_SERVER[$name]) || !is_string($_SERVER[$name])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_MISSING, 0, $max);
                }
                if (isset($_SERVER[$name][2 * $max])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_TRUNCATED, null, $max);
                }
                return self::decode(\wp_strip_all_tags(\wp_unslash($_SERVER[$name])), $max);
        }
    }

    /** Measure the read document against the ceiling, then decode it, as 404 Solution's bounded decoder did. */
    private static function decode(string $document, int $max): JsonField
    {
        $bytes = strlen($document);
        if ($bytes === 0) {
            return JsonField::unavailable(JsonField::PAYLOAD_MISSING, 0, $max);
        }
        if ($bytes > $max) {
            return JsonField::unavailable(JsonField::PAYLOAD_TRUNCATED, $bytes, $max);
        }
        $decoded = json_decode($document, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return JsonField::unavailable(JsonField::INVALID_JSON, $bytes, $max, json_last_error_msg());
        }
        if (!is_array($decoded)) {
            return JsonField::unavailable(JsonField::INVALID_SHAPE, $bytes, $max);
        }
        return JsonField::available($decoded, $bytes, $max);
    }
}
