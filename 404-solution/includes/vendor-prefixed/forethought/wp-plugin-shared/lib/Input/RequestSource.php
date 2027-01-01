<?php
/** Typed, unslashed and sanitized reads of one request superglobal. */

declare(strict_types=1);

// phpcs:disable WordPress.Security.NonceVerification -- a generic request reader cannot hold a nonce check; the Forethought RequestInputNonce sniff makes every caller that takes a POST, REQUEST or FILES source verify one

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input;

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
 * The scalar sanitizer reads are written here; the reads that return a field as sent (has, names, literal,
 * float), the array-shaped reads (entry, members, cell, lines), the free-text read and the JSON read are written in
 * AsSentReader, ArrayFieldReader, FreeText and JsonFieldReader, which this class builds and calls, and which never refer back to it.
 *
 * Every read returns null when the field is absent or has the wrong shape (an array where a string is
 * expected, or the reverse); the caller states its default with `??`. A string check comes first in every
 * scalar read because WordPress 5.0's sanitize_text_field() turns an array into "Array" with a notice.
 *
 * - key():      an identifier; lower-case a-z, 0-9, `_` and `-`.
 * - line():     one line of plain text; markup, line breaks and `%xx` octets removed.
 * - textarea(): several lines of plain text; markup and `%xx` octets removed, line breaks kept.
 * - freeText(): a message a person typed; complete tags removed, line breaks, `%xx` octets and a lone `<` kept.
 * - text():     an encoded document or an address; markup removed, and everything after a lone `<` with it; line
 *               breaks, non-ASCII text and `%xx` octets kept as typed.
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
    public const QUERY = Superglobal::QUERY;
    /** @internal `$_POST` */
    public const POST = Superglobal::POST;
    /** @internal `$_REQUEST` (WordPress: GET merged with POST, POST wins) */
    public const REQUEST = Superglobal::REQUEST;
    /** @internal `$_COOKIE` */
    public const COOKIE = Superglobal::COOKIE;
    /** @internal `$_SERVER` */
    public const SERVER = Superglobal::SERVER;

    private int $source;
    private AsSentReader $asSent;
    private ArrayFieldReader $arrays;
    private FreeText $freeText;
    private JsonFieldReader $json;

    /**
     * The id is checked here, so every `default:` branch below is the SERVER source.
     *
     * @internal Use RequestInput::query() and its siblings.
     * @param int $source One of the source constants.
     * @throws InvalidArgumentException When the id names no superglobal.
     */
    public function __construct(int $source)
    {
        if (!Superglobal::isKnown($source)) {
            // The (int) cast is the escaping an integer needs when an exception message may be printed (WPCS EscapeOutput).
            throw new InvalidArgumentException('Unknown request source ' . (int) $source . '. Use RequestInput::query(), post(), request(), cookie() or server().');
        }
        $this->source = $source;
        $this->asSent = new AsSentReader($source);
        $this->arrays = new ArrayFieldReader($source);
        $this->freeText = new FreeText($source);
        $this->json = new JsonFieldReader($source);
    }

    /** Whether the field is set, whatever its shape or value. */
    public function has(string $name): bool
    {
        return $this->asSent->has($name);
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
        return $this->asSent->names();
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

    /** A message a person typed, with nothing they wrote lost but complete tags, or null. See FreeText for why it is safe. */
    public function freeText(string $name): ?string
    {
        return $this->freeText->read($name);
    }

    /** An encoded document or an address with markup removed and everything else kept, or null. */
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
        return $this->asSent->literal($name);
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
        return $this->arrays->entry($name, $key);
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
        return $this->asSent->float($name);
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
        return $this->arrays->members($name);
    }

    /**
     * One field of one row of an array-of-arrays field (`rows[$row][$field]`) as line(), or null when the row
     * is not an array or the field is not a string.
     */
    public function cell(string $name, string $row, string $field): ?string
    {
        return $this->arrays->cell($name, $row, $field);
    }

    /** The same field as literal(): the read for a pattern or an address in a row, which cell() would alter. */
    public function literalCell(string $name, string $row, string $field): ?string
    {
        return $this->asSent->literalCell($name, $row, $field);
    }

    /**
     * A flat list of plain-text lines, order kept and keys dropped. Null unless the field is an array of
     * strings: a nested array is refused before WordPress 5.0 can turn it into "Array" with a notice.
     *
     * @return list<string>|null
     */
    public function lines(string $name): ?array
    {
        return $this->arrays->lines($name);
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
        return $this->json->read($name, $maxBytes);
    }
}
