<?php
/** Request reads that return a field as sent: presence, names, verbatim text and SAPI numbers. */

declare(strict_types=1);

// phpcs:disable WordPress.Security.NonceVerification -- a generic request reader cannot hold a nonce check; the Forethought RequestInputNonce sniff makes every caller that takes a POST, REQUEST or FILES source verify one

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input;

/**
 * The reads that do not pass a value through a text sanitizer: whether a field is set, the field names, a
 * verbatim value with only control characters removed, and a finite number the SAPI supplied.
 *
 * Each read names its superglobal by literal index (docs/request-input-design.md, section 3.3). This file
 * stays in lib/Input/, the one path the plugins' phpcs ruleset exempts from the nonce sniffs.
 *
 * @internal Reached through RequestSource::has(), names(), literal() and float().
 */
final class AsSentReader
{
    private int $source;

    /**
     * @internal Built by RequestSource, which has checked the id; every `default:` branch is the SERVER source.
     * @param int $source One of the Superglobal constants.
     */
    public function __construct(int $source)
    {
        $this->source = $source;
    }

    /** Whether the field is set, whatever its shape or value. */
    public function has(string $name): bool
    {
        switch ($this->source) {
            case Superglobal::QUERY:
                return isset($_GET[$name]);
            case Superglobal::POST:
                return isset($_POST[$name]);
            case Superglobal::REQUEST:
                return isset($_REQUEST[$name]);
            case Superglobal::COOKIE:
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
            case Superglobal::QUERY:
                return array_map('strval', array_keys($_GET));
            case Superglobal::POST:
                return array_map('strval', array_keys($_POST));
            case Superglobal::REQUEST:
                return array_map('strval', array_keys($_REQUEST));
            case Superglobal::COOKIE:
                return array_map('strval', array_keys($_COOKIE));
            default:
                return array_map('strval', array_keys($_SERVER));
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
            case Superglobal::QUERY:
                return isset($_GET[$name]) && is_string($_GET[$name])
                    ? self::literalOf(filter_var(\wp_unslash($_GET[$name]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            case Superglobal::POST:
                return isset($_POST[$name]) && is_string($_POST[$name])
                    ? self::literalOf(filter_var(\wp_unslash($_POST[$name]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            case Superglobal::REQUEST:
                return isset($_REQUEST[$name]) && is_string($_REQUEST[$name])
                    ? self::literalOf(filter_var(\wp_unslash($_REQUEST[$name]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            case Superglobal::COOKIE:
                return isset($_COOKIE[$name]) && is_string($_COOKIE[$name])
                    ? self::literalOf(filter_var(\wp_unslash($_COOKIE[$name]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            default:
                return isset($_SERVER[$name]) && is_string($_SERVER[$name])
                    ? self::literalOf(filter_var(\wp_unslash($_SERVER[$name]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
        }
    }

    /** One field of one row of an array-of-arrays field (`rows[$row][$field]`) as literal(), or null as cell() is. */
    public function literalCell(string $name, string $row, string $field): ?string
    {
        switch ($this->source) {
            case Superglobal::QUERY:
                return isset($_GET[$name][$row][$field]) && is_array($_GET[$name]) && is_array($_GET[$name][$row]) && is_string($_GET[$name][$row][$field])
                    ? self::literalOf(filter_var(\wp_unslash($_GET[$name][$row][$field]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            case Superglobal::POST:
                return isset($_POST[$name][$row][$field]) && is_array($_POST[$name]) && is_array($_POST[$name][$row]) && is_string($_POST[$name][$row][$field])
                    ? self::literalOf(filter_var(\wp_unslash($_POST[$name][$row][$field]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            case Superglobal::REQUEST:
                return isset($_REQUEST[$name][$row][$field]) && is_array($_REQUEST[$name]) && is_array($_REQUEST[$name][$row]) && is_string($_REQUEST[$name][$row][$field])
                    ? self::literalOf(filter_var(\wp_unslash($_REQUEST[$name][$row][$field]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            case Superglobal::COOKIE:
                return isset($_COOKIE[$name][$row][$field]) && is_array($_COOKIE[$name]) && is_array($_COOKIE[$name][$row]) && is_string($_COOKIE[$name][$row][$field])
                    ? self::literalOf(filter_var(\wp_unslash($_COOKIE[$name][$row][$field]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
            default:
                return isset($_SERVER[$name][$row][$field]) && is_array($_SERVER[$name]) && is_array($_SERVER[$name][$row]) && is_string($_SERVER[$name][$row][$field])
                    ? self::literalOf(filter_var(\wp_unslash($_SERVER[$name][$row][$field]), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW)) : null;
        }
    }

    /** filter_var() returns false for input it cannot filter; a string read is always a string or null. */
    private static function literalOf($filtered): ?string
    {
        return is_string($filtered) ? $filtered : null;
    }

    /**
     * A finite number, or null. Takes what the SAPI itself supplies as well as a numeric string: PHP records
     * `REQUEST_TIME_FLOAT` and `REQUEST_TIME` in `$_SERVER` as a float and an int, which every string read
     * refuses. Anything that is not numeric, an array included, is null.
     */
    public function float(string $name): ?float
    {
        switch ($this->source) {
            case Superglobal::QUERY:
                $number = isset($_GET[$name]) && is_numeric($_GET[$name]) ? \floatval($_GET[$name]) : null;
                break;
            case Superglobal::POST:
                $number = isset($_POST[$name]) && is_numeric($_POST[$name]) ? \floatval($_POST[$name]) : null;
                break;
            case Superglobal::REQUEST:
                $number = isset($_REQUEST[$name]) && is_numeric($_REQUEST[$name]) ? \floatval($_REQUEST[$name]) : null;
                break;
            case Superglobal::COOKIE:
                $number = isset($_COOKIE[$name]) && is_numeric($_COOKIE[$name]) ? \floatval($_COOKIE[$name]) : null;
                break;
            default:
                $number = isset($_SERVER[$name]) && is_numeric($_SERVER[$name]) ? \floatval($_SERVER[$name]) : null;
        }
        return $number !== null && is_finite($number) ? $number : null;
    }
}
