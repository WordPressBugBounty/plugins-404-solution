<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Decides when a submitted destination is "an external URL" and whether a
 * typed external URL may be stored.
 *
 * The Add/Edit Redirect forms and the custom 404 page setting share the same
 * destination picker, which posts "4|4" (ABJ404_TYPE_EXTERNAL twice) in its id
 * field when the admin chose to type a URL. Both forms must recognize that
 * choice and validate the typed URL the same way: a URL that cannot be stored
 * is refused with a message, never saved as an empty destination that sends
 * every visitor nowhere.
 *
 * It is also the one owner of which schemes a visitor may be redirected to (KD-588): the typed-URL form, every
 * writer of a stored destination and the redirect sinks all ask {@see self::permitsRedirectTo()}, so no second
 * copy of the rule can disagree about what `javascript:alert(1)//http` is.
 */
class ABJ_404_Solution_ExternalDestinationPolicy {

    /** The only schemes a visitor may be sent to. An address with no scheme is a site address and is allowed too. */
    private const REDIRECT_SCHEMES = array('http', 'https');

    /** @var ABJ_404_Solution_Functions */
    private $f;

    /** @param ABJ_404_Solution_Functions $f */
    public function __construct($f) {
        $this->f = $f;
    }

    /**
     * Whether the destination picker's id field selects "external URL".
     *
     * @param mixed $destinationFieldId The posted id field, or a stored dest404page value.
     */
    public static function isExternalChoice($destinationFieldId): bool {
        return is_scalar($destinationFieldId)
            && (string)$destinationFieldId === ABJ404_TYPE_EXTERNAL . '|' . ABJ404_TYPE_EXTERNAL;
    }

    /**
     * Whether a visitor may be sent to this destination: an http or https address, or one with no scheme at all (a
     * site path, a protocol-relative address, a fragment or a query). Anything else (javascript:, data:, vbscript:,
     * file:, mailto:, ftp:, a host:port) is code or a hand-off to another program, never a page.
     *
     * The scheme is read the way a browser reads a location, so it cannot hide behind letter case, leading
     * whitespace or a control byte inside the word. The answer never depends on a filter (esc_url_raw is
     * filterable), so a destination judged here is judged the same on every site.
     */
    public static function permitsRedirectTo(string $destination): bool {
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
        if (ABJ_404_Solution_ExactInteger::read($type, PHP_INT_MIN) !== (int)ABJ404_TYPE_EXTERNAL) {
            return '';
        }
        return self::permitsRedirectTo($destination) ? '' : self::schemeRefusal();
    }

    /**
     * The scheme of a location in lower case, or '' when it has none. Every byte at or below a space is ignored,
     * which is wider than a browser (it drops only leading ones and tabs and line breaks inside), so a value that
     * any parser might read as a scheme is read as one here.
     */
    private static function schemeOf(string $destination): string {
        $seen = preg_replace('/[\x00-\x20]+/', '', $destination);
        if (!is_string($seen)) {
            // Unreadable is never permitted: a name no scheme list holds.
            return 'unreadable';
        }
        return preg_match('/^([a-z][a-z0-9+.\-]*):/i', $seen, $found) === 1 ? strtolower($found[1]) : '';
    }

    /**
     * Validate an absolute external destination for storage. The URL is stored
     * and sent as typed, so it is normalized (invalid UTF-8 and control bytes
     * removed, never percent-decoded) and sanitized as a URL (esc_url_raw, http
     * and https only), never as text. Normalization happens here so every form
     * that stores an external destination gets the same rule.
     *
     * @param string $destination The URL as the admin typed it.
     * @return array{dest: string, message: string} message is '' when the URL may be stored.
     */
    public function validate(string $destination): array {
        $typed = trim(ABJ_404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($destination, array('decode' => false)));
        if ($typed === '') {
            return array(
                'dest' => '',
                'message' => __('Error: You selected external URL but did not enter a URL.', '404-solution') . "<BR/>",
            );
        }
        // The scheme rule is read from the typed value itself, before sanitizing can reshape it.
        if (!self::permitsRedirectTo($typed)) {
            return array('dest' => '', 'message' => self::schemeMessage());
        }
        // esc_url_raw() returns '' for a URL it refuses outright.
        $destination = esc_url_raw($typed, self::REDIRECT_SCHEMES);
        if ($destination === '') {
            return array('dest' => '', 'message' => self::schemeMessage());
        }
        if ($this->f->strlen($destination) < 8) {
            return array(
                'dest' => $destination,
                'message' => __('Error: External URL is too short.', '404-solution') . "<BR/>",
            );
        }
        if ($this->f->strpos($destination, "://") === false) {
            return array(
                'dest' => $destination,
                'message' => __("Error: External URL doesn't contain ://", '404-solution') . "<BR/>",
            );
        }

        // A typed external URL names its scheme: an address without one is a path, not an external URL.
        if (!in_array(self::schemeOf($destination), self::REDIRECT_SCHEMES, true)) {
            return array('dest' => $destination, 'message' => self::schemeMessage());
        }

        // A callback that returns false, a non-string, or a blank string (a
        // forgotten "return" yields null) has not given a URL to store.
        $validatedUrl = apply_filters('abj404_validate_external_redirect', $destination);
        if (!is_string($validatedUrl) || trim($validatedUrl) === '') {
            return array(
                'dest' => $destination,
                'message' => __('Error: Another plugin or your theme rejected this external URL.', '404-solution') . "<BR/>",
            );
        }

        return array('dest' => $validatedUrl, 'message' => '');
    }

    private static function schemeRefusal(): string {
        return __('Error: External URL must use http:// or https:// protocol only.', '404-solution');
    }

    private static function schemeMessage(): string {
        return self::schemeRefusal() . "<BR/>";
    }
}
