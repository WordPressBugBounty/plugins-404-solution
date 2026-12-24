<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Decides whether a stored redirect can be written into a server rule file without
 * changing what that file means, and normalizes the destination so it is inert.
 *
 * A rule file is configuration or code that a web server runs. The source and destination of a
 * redirect are text that visitors and importers influenced, so writing them in verbatim lets a
 * value end its own directive and start another one: a space and a brace in a source adds an nginx
 * location block, a newline adds an Apache directive, and `${NAME}` or `$host` makes the server
 * substitute environment or request data into the Location header. This class is the one place that
 * rule is kept, so adding a format means adding its source check here and nowhere else.
 *
 * What it guarantees for a rule it admits (ABJ404_Solution_ServerRedirectRuleFormats renders only
 * admitted rules):
 *   - the source and destination are valid UTF-8 and the destination has no control character;
 *   - the destination is an absolute http or https URL with a plain authority, or a site-relative
 *     path starting with "/";
 *   - every character of the destination that a server or an HTML attribute would act on (space,
 *     quotes, angle brackets, backtick, backslash, braces, bar, caret, semicolon, square brackets in
 *     the path, a stray percent sign) is percent-encoded, which is the proper quoting for a URL and
 *     leaves the value pointing at the same place;
 *   - a dollar sign survives only where it is a capture reference ($1 to $9) of a regex rule in a
 *     format whose server expands it (htaccess, nginx); anywhere else it is encoded, so a
 *     destination cannot name a server variable;
 *   - the source cannot end its token or its line in the format that carries it (see the per-format
 *     checks below);
 *   - a regex rule is admitted only in a format that runs its source as a regex (htaccess, nginx), never
 *     written as a plain path in one that cannot.
 *
 * A rule that fails is not rendered. A 410 or 451 rule never sends the visitor anywhere, so it
 * loses an unusable destination instead of being dropped.
 *
 * Does NOT render any format (ABJ404_Solution_ServerRedirectRuleFormats does) and does NOT read
 * redirects. Syntax that belongs to one format, such as Apache's "\%" and NE flag or nginx's double
 * quotes around a regex that holds braces, is added by that format's renderer; the checks here admit
 * a value only when the renderer can write it that way.
 */
final class ABJ404_Solution_ServerRuleSafety {

    /**
     * What each server format needs to admit a rule, one entry per format. A format missing from this map is
     * refused rather than written unchecked.
     *
     * `check` names the private source check. `regex` says whether the format can run a regex rule's source as the
     * pattern it is: Apache and nginx can. Netlify's splat and placeholder syntax, Vercel's path-to-regexp and the
     * Cloudflare worker's exact-match map cannot reproduce the plugin's regex matching (a case-sensitive PCRE over
     * the request's subjects, with query modes and an origin guard on the captured destination), so a regex rule
     * written there as a path would never match or would match other URLs. Such a rule is refused for that format.
     *
     * @return array<string, array{check: string, regex: bool}> format key => its source check and regex support
     */
    private static function formats(): array {
        return array(
            'htaccess'   => array('check' => 'htaccessSourceFits', 'regex' => true),
            'nginx'      => array('check' => 'nginxSourceFits',    'regex' => true),
            'netlify'    => array('check' => 'netlifySourceFits',  'regex' => false),
            'cloudflare' => array('check' => 'jsonSourceFits',     'regex' => false),
            'vercel'     => array('check' => 'jsonSourceFits',     'regex' => false),
        );
    }

    /**
     * The rule with values that are safe to write in $format, or null when it cannot be written
     * safely there (or, for a regex rule, when the format cannot match it).
     *
     * @param string $format One of the server format keys.
     * @param array{source: string, dest: string, code: int, is_regex: bool} $rule
     * @return array{source: string, dest: string, code: int, is_regex: bool}|null
     */
    public static function admit(string $format, array $rule): ?array {
        $formats = self::formats();
        if (!array_key_exists($format, $formats)) {
            return null;
        }
        if ($rule['is_regex'] && !$formats[$format]['regex']) {
            return null;
        }
        $check = $formats[$format]['check'];
        $source = $rule['source'];
        if ($source === '' || preg_match('//u', $source) !== 1 || !self::$check($source, $rule['is_regex'])) {
            return null;
        }

        $dest = self::destination($format, $rule['dest'], $rule['is_regex']);
        if ($dest === null) {
            if (!ABJ404_Solution_RedirectCodePolicy::isTerminal($rule['code'])) {
                return null;
            }
            $dest = '';
        }

        $rule['dest'] = $dest;
        return $rule;
    }

    /**
     * A destination that is inert in every format, or null when it is not an http(s) URL or a
     * site-relative path, is not valid text, or holds a control character.
     *
     * @param string $format The server format key; decides whether "$" may be left as it is.
     * @param string $dest The stored destination.
     * @param bool $isRegex Whether the rule's source is a regular expression.
     * @return string|null
     */
    private static function destination(string $format, string $dest, bool $isRegex): ?string {
        if ($dest === '' || preg_match('//u', $dest) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $dest) === 1) {
            return null;
        }

        if ($dest[0] === '/') {
            return self::percentEncodeUnsafe($format, $dest, $isRegex);
        }

        // Scheme, then authority up to the first path, query or fragment delimiter, then the rest.
        if (preg_match('~\A(https?://)([^/?#]*)(.*)\z~isu', $dest, $parts) !== 1) {
            return null;
        }
        // Userinfo, host (including a bracketed IPv6 literal and non-ASCII names) and port only.
        if (preg_match('/\A[A-Za-z0-9._~\-:@\[\]!&()*+,=\x{80}-\x{10FFFF}]+\z/u', $parts[2]) !== 1) {
            return null;
        }
        $rest = self::percentEncodeUnsafe($format, $parts[3], $isRegex);
        return $rest === null ? null : $parts[1] . $parts[2] . $rest;
    }

    /**
     * Percent-encode the characters of a URL tail that a rule file or an HTML attribute would act
     * on. Existing percent escapes are kept; a percent sign that starts none becomes %25.
     *
     * @param string $format The server format key.
     * @param string $tail The path, query and fragment part of a destination.
     * @param bool $isRegex Whether the rule's source is a regular expression.
     * @return string|null Null when the text could not be processed.
     */
    private static function percentEncodeUnsafe(string $format, string $tail, bool $isRegex): ?string {
        $unsafe = '%(?![0-9A-Fa-f]{2})|[\x20"\'<>`\\\\{}|^;\[\]]';
        if (in_array($format, array('htaccess', 'nginx'), true)) {
            // These servers expand "$1" in a destination and "$name" as a variable.
            $unsafe .= $isRegex ? '|\$(?![1-9])' : '|\$';
        }

        $encoded = preg_replace_callback(
            '/' . $unsafe . '/',
            static function (array $match): string {
                return sprintf('%%%02X', ord($match[0]));
            },
            $tail
        );
        return is_string($encoded) ? $encoded : null;
    }

    /**
     * Apache: whitespace or a control character ends the pattern argument, and "${NAME}" is
     * replaced with the environment variable of that name when the file is read.
     *
     * @param string $source
     * @param bool $isRegex
     */
    private static function htaccessSourceFits(string $source, bool $isRegex): bool {
        return !self::hasSpaceOrControl($source) && strpos($source, '${') === false;
    }

    /**
     * nginx: whitespace separates tokens; ";" ends the directive; "{" and "}" open and close a
     * block unless the whole token is double-quoted; a leading quote starts a quoted token; and a
     * trailing backslash escapes the space that follows the token, so the rule silently stops
     * matching. A regex that holds braces (a "{2}" quantifier) is written inside double quotes by
     * the renderer, which is only possible when it holds no double quote and no doubled backslash,
     * because nginx unescapes both inside quotes.
     *
     * @param string $source
     * @param bool $isRegex
     */
    private static function nginxSourceFits(string $source, bool $isRegex): bool {
        if (self::hasSpaceOrControl($source) || strpos($source, ';') !== false) {
            return false;
        }
        if ($source[0] === '"' || $source[0] === "'" || substr($source, -1) === '\\') {
            return false;
        }
        if (strpbrk($source, '{}') === false) {
            return true;
        }
        return $isRegex && strpos($source, '"') === false && strpos($source, '\\\\') === false;
    }

    /**
     * Netlify: whitespace separates the from, to and status columns, and a column that starts with
     * "#" begins a comment.
     *
     * @param string $source
     * @param bool $isRegex
     */
    private static function netlifySourceFits(string $source, bool $isRegex): bool {
        return !self::hasSpaceOrControl($source) && $source[0] !== '#';
    }

    /**
     * Cloudflare Worker and Vercel: the source is written as a JSON string, which encodes every
     * character that could end it, so only valid text (checked by the caller) is required.
     *
     * @param string $source
     * @param bool $isRegex
     */
    private static function jsonSourceFits(string $source, bool $isRegex): bool {
        return true;
    }

    private static function hasSpaceOrControl(string $value): bool {
        return preg_match('/[\x00-\x20\x7F]/', $value) === 1;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ServerRuleSafety::class);
}
