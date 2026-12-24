<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The one owner of which schemes a visitor may be redirected to (KD-588): the typed-URL form, every writer of a stored
 * destination and the redirect sinks all ask {@see self::permits()}, so no second copy of the rule can disagree about
 * what `javascript:alert(1)//http` is.
 *
 * It is a class of its own, not a pair of methods on ExternalDestinationPolicy, because that policy shipped before
 * 4.4.3 did: a request that began on 4.4.2 keeps that release's policy in memory after an update and would be asked
 * for methods it does not declare. This class is always the new one. Delete with 4.4.3 update support.
 */
final class ABJ404_Solution_RedirectDestinationScheme {

    /** The only schemes a visitor may be sent to. An address with no scheme is a site address and is allowed too. */
    public const REDIRECT_SCHEMES = array('http', 'https');

    /**
     * Whether a visitor may be sent to this destination: an http or https address, or one with no scheme at all (a
     * site path, a protocol-relative address, a fragment or a query). Anything else (javascript:, data:, vbscript:,
     * file:, mailto:, ftp:, a host:port) is code or a hand-off to another program, never a page.
     *
     * The scheme is read the way a browser reads a location, so it cannot hide behind letter case, leading
     * whitespace or a control byte inside the word. The answer never depends on a filter (esc_url_raw is
     * filterable), so a destination judged here is judged the same on every site.
     */
    public static function permits(string $destination): bool {
        $scheme = self::schemeOf($destination);
        return $scheme === '' || in_array($scheme, self::REDIRECT_SCHEMES, true);
    }

    /**
     * Why a destination may not be stored for a redirect of this type, or '' when it may. Only a typed external URL
     * carries an address; a post, term or home destination is an id.
     *
     * @param mixed $type The redirect's destination type (ABJ404_TYPE_*), an int or its text form.
     */
    public static function storageRefusal($type, string $destination): string {
        if (ABJ404_Solution_ExactInteger::read($type, PHP_INT_MIN) !== (int)ABJ404_TYPE_EXTERNAL) {
            return '';
        }
        return self::permits($destination) ? '' : self::refusal();
    }

    /** The error shown when a typed destination uses another scheme. */
    public static function refusal(): string {
        return __('Error: External URL must use http:// or https:// protocol only.', '404-solution');
    }

    /**
     * The scheme of a location in lower case, or '' when it has none. Every byte at or below a space is ignored,
     * which is wider than a browser (it drops only leading ones and tabs and line breaks inside), so a value that
     * any parser might read as a scheme is read as one here.
     */
    public static function schemeOf(string $destination): string {
        $seen = preg_replace('/[\x00-\x20]+/', '', $destination);
        if (!is_string($seen)) {
            // Unreadable is never permitted: a name no scheme list holds.
            return 'unreadable';
        }
        return preg_match('/^([a-z][a-z0-9+.\-]*):/i', $seen, $found) === 1 ? strtolower($found[1]) : '';
    }
}
