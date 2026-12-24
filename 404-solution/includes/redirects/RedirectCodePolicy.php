<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The one owner of which HTTP codes a redirect rule may carry.
 *
 * The set is what the Add Redirect form offers and the front end can serve: four codes that answer with a Location
 * header (301, 302, 307, 308), two that the page answers itself and so need no destination (410 Gone, 451 Unavailable
 * For Legal Reasons), and 0, the meta-refresh page. Anything else (999, "abc", -1) cannot be sent to a visitor as a
 * redirect, so a rule holding it would be stored and then fail on the first request that matched it.
 *
 * Before this class the question was answered in four places that disagreed: the Add and Edit forms accepted any
 * text, WP-CLI and the REST routes rewrote an unknown code to 301, and the default-redirect setting kept its own list
 * of four. A caller now asks here, and the write itself (RedirectWriteService) refuses what is not allowed, so a
 * writer that forgets to check still cannot store a code nobody can serve.
 *
 * Rows that no person authored are not governed here: a captured 404 or an ignored URL carries no meaningful code,
 * and an automatic redirect takes the default-redirect setting, which only accepts the location codes.
 */
final class ABJ404_Solution_RedirectCodePolicy {

    /** Codes that answer with a Location header. */
    private const LOCATION_CODES = array(301, 302, 307, 308);

    /** Codes the page answers itself; the rule needs no destination. */
    private const TERMINAL_CODES = array(410, 451);

    /** The meta-refresh page instead of an HTTP redirect. */
    private const META_REFRESH = 0;

    /** Longest stretch of a refused value repeated back in a message. */
    private const SHOWN_LENGTH = 20;

    /** @return array<int, int> The codes that answer with a Location header (the default-redirect choices). */
    public static function locationCodes(): array {
        return self::LOCATION_CODES;
    }

    /** @return array<int, int> The codes the page answers itself. */
    public static function terminalCodes(): array {
        return self::TERMINAL_CODES;
    }

    /** @return array<int, int> Every code a rule may carry. */
    public static function allowedCodes(): array {
        return array_merge(self::LOCATION_CODES, self::TERMINAL_CODES, array(self::META_REFRESH));
    }

    /**
     * The code this value spells exactly, or null when it is not one a rule may carry.
     *
     * Read from the text, never from the number it converts to: "301abc", "+301", "0301", "1.5" and "0x12D" each
     * convert to some number, and accepting the conversion would store a code the administrator did not choose.
     * Surrounding whitespace is ignored because a typed field and a spreadsheet cell both pad.
     *
     * @param mixed $value
     */
    public static function read($value): ?int {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $text = trim((string)$value);
        $code = ABJ404_Solution_ExactInteger::read($text, 0);
        if ($code === null || (string)$code !== $text) {
            return null;
        }
        return in_array($code, self::allowedCodes(), true) ? $code : null;
    }

    /**
     * Whether the value is one of the codes the page answers itself, so the rule needs no destination.
     *
     * @param mixed $value
     */
    public static function isTerminal($value): bool {
        $code = self::read($value);
        return $code !== null && in_array($code, self::TERMINAL_CODES, true);
    }

    /**
     * Why a rule may not carry this code, in words for the administrator.
     *
     * @param mixed $value
     * @return string Empty when the code is allowed.
     */
    public static function refusal($value): string {
        if (self::read($value) !== null) {
            return '';
        }
        $shown = is_scalar($value) ? substr(trim((string)$value), 0, self::SHOWN_LENGTH) : '';
        return sprintf(
            /* translators: 1: the redirect code that was refused. 2: the allowed redirect codes, comma separated. */
            __('Redirect code "%1$s" is not supported. Use one of: %2$s.', '404-solution'),
            $shown,
            implode(', ', self::allowedCodes())
        );
    }

    /**
     * Why a NEW row with this status may not carry this code.
     *
     * Only rows a person writes are checked: manual and regex rules. A captured, ignored or later row has no code
     * that means anything, and an automatic rule takes the default-redirect setting.
     *
     * @param int|null $status The row's status, or null when it is not a whole number.
     * @param mixed $code
     * @return string Empty when the row may be inserted with this code.
     */
    public static function insertRefusal(?int $status, $code): string {
        if ($status !== ABJ404_STATUS_MANUAL && $status !== ABJ404_STATUS_REGEX) {
            return '';
        }
        return self::refusal($code);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectCodePolicy::class);
}
