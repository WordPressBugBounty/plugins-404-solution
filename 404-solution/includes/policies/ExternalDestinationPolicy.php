<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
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
 * Which schemes a visitor may be redirected to (KD-588) is decided by {@see ABJ404_Solution_RedirectDestinationScheme}.
 */
class ABJ404_Solution_ExternalDestinationPolicy {

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @param ABJ404_Solution_Functions $f */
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
     * Whether a visitor may be sent to this destination. Only a 4.4.3 caller asks here; current code asks
     * ABJ404_Solution_RedirectDestinationScheme. Delete with 4.4.3 update support.
     */
    public static function permitsRedirectTo(string $destination): bool {
        return ABJ404_Solution_RedirectDestinationScheme::permits($destination);
    }

    /**
     * Why a destination may not be stored for a redirect of this type, or '' when it may. Only a 4.4.3 caller asks
     * here. Delete with 4.4.3 update support.
     *
     * @param mixed $type The redirect's destination type (ABJ404_TYPE_*), an int or its text form.
     */
    public static function storageRefusal($type, string $destination): string {
        return ABJ404_Solution_RedirectDestinationScheme::storageRefusal($type, $destination);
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
        $typed = trim(ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($destination, array('decode' => false)));
        if ($typed === '') {
            return array(
                'dest' => '',
                'message' => __('Error: You selected external URL but did not enter a URL.', '404-solution') . "<BR/>",
            );
        }
        // The scheme rule is read from the typed value itself, before sanitizing can reshape it.
        if (!ABJ404_Solution_RedirectDestinationScheme::permits($typed)) {
            return array('dest' => '', 'message' => self::schemeMessage());
        }
        // esc_url_raw() returns '' for a URL it refuses outright.
        $destination = esc_url_raw($typed, ABJ404_Solution_RedirectDestinationScheme::REDIRECT_SCHEMES);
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
        if (!in_array(ABJ404_Solution_RedirectDestinationScheme::schemeOf($destination), ABJ404_Solution_RedirectDestinationScheme::REDIRECT_SCHEMES, true)) {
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

    private static function schemeMessage(): string {
        return ABJ404_Solution_RedirectDestinationScheme::refusal() . "<BR/>";
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ExternalDestinationPolicy::class);
}
