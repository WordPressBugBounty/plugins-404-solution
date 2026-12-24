<?php
/** Sanitized reads of array-shaped request fields. */

declare(strict_types=1);

// phpcs:disable WordPress.Security.NonceVerification -- a generic request reader cannot hold a nonce check; the Forethought RequestInputNonce sniff makes every caller that takes a POST, REQUEST or FILES source verify one

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input;

/**
 * The reads of a request field that holds an array: one entry, the keys, one cell of a row, a flat list.
 *
 * Each read names its superglobal by literal index, unslashes and sanitizes on the same line, the shape
 * WordPress-Coding-Standards' ValidatedSanitizedInput sniff accepts (docs/request-input-design.md, section 3.3).
 * This file stays in lib/Input/, the one path the plugins' phpcs ruleset exempts from the nonce sniffs.
 *
 * @internal Reached through RequestSource::entry(), members(), cell() and lines().
 */
final class ArrayFieldReader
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

    /**
     * One string entry of an array field, as line() reads it: `extras[id]` is entry('extras', 'id').
     * Null when the field is not an array or the entry is absent or not a string.
     */
    public function entry(string $name, string $key): ?string
    {
        switch ($this->source) {
            case Superglobal::QUERY:
                return isset($_GET[$name][$key]) && is_array($_GET[$name]) && is_string($_GET[$name][$key])
                    ? \sanitize_text_field(\wp_unslash($_GET[$name][$key])) : null;
            case Superglobal::POST:
                return isset($_POST[$name][$key]) && is_array($_POST[$name]) && is_string($_POST[$name][$key])
                    ? \sanitize_text_field(\wp_unslash($_POST[$name][$key])) : null;
            case Superglobal::REQUEST:
                return isset($_REQUEST[$name][$key]) && is_array($_REQUEST[$name]) && is_string($_REQUEST[$name][$key])
                    ? \sanitize_text_field(\wp_unslash($_REQUEST[$name][$key])) : null;
            case Superglobal::COOKIE:
                return isset($_COOKIE[$name][$key]) && is_array($_COOKIE[$name]) && is_string($_COOKIE[$name][$key])
                    ? \sanitize_text_field(\wp_unslash($_COOKIE[$name][$key])) : null;
            default:
                return isset($_SERVER[$name][$key]) && is_array($_SERVER[$name]) && is_string($_SERVER[$name][$key])
                    ? \sanitize_text_field(\wp_unslash($_SERVER[$name][$key])) : null;
        }
    }

    /**
     * The keys of an array field, in request order, each as a string (PHP turns a numeric key into an integer),
     * or null when the field is not an array. A form's repeated rows (`rows[0][a]`, `rows[1][a]`) are walked
     * through members() and cell(), so a caller can stop at its own cap before reading the rest.
     *
     * Each key is exactly the one the field holds, so passing it back to cell() or entry() finds its row. As with
     * names(), a key is request input and is not cleaned here: a caller that prints one escapes it first.
     * Nothing is unslashed from a key either, because wp_magic_quotes() slashes values and never keys.
     *
     * The line still unslashes and sanitizes the field, the shape the release sniff accepts: both calls keep every
     * key, and the cleaned values are dropped. map_deep() hands the sanitizer only leaves, because a row is an
     * array and WordPress 5.0 turns an array given to sanitize_text_field() into "Array" with a notice.
     *
     * @return list<string>|null
     */
    public function members(string $name): ?array
    {
        switch ($this->source) {
            case Superglobal::QUERY:
                return isset($_GET[$name]) && is_array($_GET[$name]) ? array_map('strval', array_keys(\map_deep(\wp_unslash($_GET[$name]), 'sanitize_text_field'))) : null;
            case Superglobal::POST:
                return isset($_POST[$name]) && is_array($_POST[$name]) ? array_map('strval', array_keys(\map_deep(\wp_unslash($_POST[$name]), 'sanitize_text_field'))) : null;
            case Superglobal::REQUEST:
                return isset($_REQUEST[$name]) && is_array($_REQUEST[$name]) ? array_map('strval', array_keys(\map_deep(\wp_unslash($_REQUEST[$name]), 'sanitize_text_field'))) : null;
            case Superglobal::COOKIE:
                return isset($_COOKIE[$name]) && is_array($_COOKIE[$name]) ? array_map('strval', array_keys(\map_deep(\wp_unslash($_COOKIE[$name]), 'sanitize_text_field'))) : null;
            default:
                return isset($_SERVER[$name]) && is_array($_SERVER[$name]) ? array_map('strval', array_keys(\map_deep(\wp_unslash($_SERVER[$name]), 'sanitize_text_field'))) : null;
        }
    }

    /**
     * One field of one row of an array-of-arrays field (`rows[$row][$field]`) as line(), or null when the row
     * is not an array or the field is not a string.
     */
    public function cell(string $name, string $row, string $field): ?string
    {
        switch ($this->source) {
            case Superglobal::QUERY:
                return isset($_GET[$name][$row][$field]) && is_array($_GET[$name]) && is_array($_GET[$name][$row]) && is_string($_GET[$name][$row][$field])
                    ? \sanitize_text_field(\wp_unslash($_GET[$name][$row][$field])) : null;
            case Superglobal::POST:
                return isset($_POST[$name][$row][$field]) && is_array($_POST[$name]) && is_array($_POST[$name][$row]) && is_string($_POST[$name][$row][$field])
                    ? \sanitize_text_field(\wp_unslash($_POST[$name][$row][$field])) : null;
            case Superglobal::REQUEST:
                return isset($_REQUEST[$name][$row][$field]) && is_array($_REQUEST[$name]) && is_array($_REQUEST[$name][$row]) && is_string($_REQUEST[$name][$row][$field])
                    ? \sanitize_text_field(\wp_unslash($_REQUEST[$name][$row][$field])) : null;
            case Superglobal::COOKIE:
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
            case Superglobal::QUERY:
                return isset($_GET[$name]) && is_array($_GET[$name]) && count($_GET[$name], COUNT_RECURSIVE) === count($_GET[$name])
                    ? array_values(array_map('sanitize_text_field', \wp_unslash($_GET[$name]))) : null;
            case Superglobal::POST:
                return isset($_POST[$name]) && is_array($_POST[$name]) && count($_POST[$name], COUNT_RECURSIVE) === count($_POST[$name])
                    ? array_values(array_map('sanitize_text_field', \wp_unslash($_POST[$name]))) : null;
            case Superglobal::REQUEST:
                return isset($_REQUEST[$name]) && is_array($_REQUEST[$name]) && count($_REQUEST[$name], COUNT_RECURSIVE) === count($_REQUEST[$name])
                    ? array_values(array_map('sanitize_text_field', \wp_unslash($_REQUEST[$name]))) : null;
            case Superglobal::COOKIE:
                return isset($_COOKIE[$name]) && is_array($_COOKIE[$name]) && count($_COOKIE[$name], COUNT_RECURSIVE) === count($_COOKIE[$name])
                    ? array_values(array_map('sanitize_text_field', \wp_unslash($_COOKIE[$name]))) : null;
            default:
                return isset($_SERVER[$name]) && is_array($_SERVER[$name]) && count($_SERVER[$name], COUNT_RECURSIVE) === count($_SERVER[$name])
                    ? array_values(array_map('sanitize_text_field', \wp_unslash($_SERVER[$name]))) : null;
        }
    }
}
