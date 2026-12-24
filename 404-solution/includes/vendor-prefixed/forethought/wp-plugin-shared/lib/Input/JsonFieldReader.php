<?php
/** The bounded JSON read of one request field. */

declare(strict_types=1);

// phpcs:disable WordPress.Security.NonceVerification -- a generic request reader cannot hold a nonce check; the Forethought RequestInputNonce sniff makes every caller that takes a POST, REQUEST or FILES source verify one

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input;

/**
 * Reads a JSON document out of a request field under a byte ceiling and returns it as a JsonField.
 *
 * @internal Reached through RequestSource::json().
 */
final class JsonFieldReader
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
     * A JSON document under a byte ceiling.
     *
     * The ceiling is applied before any per-byte work. A raw field longer than twice `$maxBytes` is refused
     * by one offset test, because slashing at most doubles a string, so the document could not have fit
     * anyway; a smaller one is unslashed, stripped of tags and measured exactly. Codes and the field
     * contract (no raw `<`) are on JsonField.
     *
     * @param int $maxBytes The ceiling; a value below 1 is read as 1.
     */
    public function read(string $name, int $maxBytes): JsonField
    {
        $max = max(1, $maxBytes);
        switch ($this->source) {
            case Superglobal::QUERY:
                if (!isset($_GET[$name]) || !is_string($_GET[$name])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_MISSING, 0, $max);
                }
                if (isset($_GET[$name][2 * $max])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_TRUNCATED, null, $max);
                }
                return self::decode(\wp_strip_all_tags(\wp_unslash($_GET[$name])), $max);
            case Superglobal::POST:
                if (!isset($_POST[$name]) || !is_string($_POST[$name])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_MISSING, 0, $max);
                }
                if (isset($_POST[$name][2 * $max])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_TRUNCATED, null, $max);
                }
                return self::decode(\wp_strip_all_tags(\wp_unslash($_POST[$name])), $max);
            case Superglobal::REQUEST:
                if (!isset($_REQUEST[$name]) || !is_string($_REQUEST[$name])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_MISSING, 0, $max);
                }
                if (isset($_REQUEST[$name][2 * $max])) {
                    return JsonField::unavailable(JsonField::PAYLOAD_TRUNCATED, null, $max);
                }
                return self::decode(\wp_strip_all_tags(\wp_unslash($_REQUEST[$name])), $max);
            case Superglobal::COOKIE:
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
