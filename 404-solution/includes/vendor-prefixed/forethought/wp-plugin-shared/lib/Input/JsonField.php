<?php
/** Result of reading one JSON request field under a byte ceiling. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Input;

/**
 * A bounded JSON read: the decoded array, or the reason there is none.
 *
 * The codes are the strings 404 Solution already records, so an adopting plugin
 * keeps its stored values. The class carries codes and byte counts, never a
 * message: the plugin composes its own (translated) text from the code.
 *
 * Field contract: the document never contains a raw `<`. The reader strips tags
 * with wp_strip_all_tags() so that WordPress.org's input rule is met at the
 * line that reads the field, and that call would remove everything from a `<`
 * to the next `>`. A producer therefore encodes `<` as the JSON escape
 * `\u003c` (one replace on the output of JSON.stringify or json_encode), and
 * decoding restores the character. A producer that does not is a defect, and
 * the reader cannot repair what it has already stripped.
 */
final class JsonField
{
    /** The field was absent, not a string, or empty after tags were stripped. */
    public const PAYLOAD_MISSING = 'payload_missing';
    /** The raw field was refused by the ceiling, or the read document is longer than it. */
    public const PAYLOAD_TRUNCATED = 'payload_truncated';
    /** The document is not valid JSON; detail() holds PHP's own text. */
    public const INVALID_JSON = 'invalid_json';
    /** The document is valid JSON that does not decode to an array. */
    public const INVALID_SHAPE = 'invalid_shape';

    private ?array $value;
    private ?string $code;
    private ?string $detail;
    private ?int $payloadBytes;
    private int $maxBytes;

    private function __construct(?array $value, ?string $code, ?string $detail, ?int $payloadBytes, int $maxBytes)
    {
        $this->value = $value;
        $this->code = $code;
        $this->detail = $detail;
        $this->payloadBytes = $payloadBytes;
        $this->maxBytes = $maxBytes;
    }

    /** A decoded document of `$payloadBytes` bytes read under the ceiling `$maxBytes`. */
    public static function available(array $value, int $payloadBytes, int $maxBytes): self
    {
        return new self($value, null, null, $payloadBytes, $maxBytes);
    }

    /**
     * A refusal. `$payloadBytes` is null when the raw input was refused by the bound and never read.
     * `$detail` is PHP's `json_last_error_msg()` for INVALID_JSON and null for every other code.
     */
    public static function unavailable(string $code, ?int $payloadBytes, int $maxBytes, ?string $detail = null): self
    {
        return new self(null, $code, $detail, $payloadBytes, $maxBytes);
    }

    /** Whether the field decoded to an array. */
    public function isAvailable(): bool
    {
        return $this->code === null;
    }

    /** The decoded document, or null when there is none. */
    public function value(): ?array
    {
        return $this->value;
    }

    /** One of the code constants, or null when the field is available. */
    public function code(): ?string
    {
        return $this->code;
    }

    /** PHP's own JSON error text for INVALID_JSON, otherwise null. It is not a translatable message. */
    public function detail(): ?string
    {
        return $this->detail;
    }

    /** Length of the read document in bytes; 0 for a missing field; null when the bound refused the raw input unread. */
    public function payloadBytes(): ?int
    {
        return $this->payloadBytes;
    }

    /** The ceiling the read was held to (at least 1). */
    public function maxBytes(): int
    {
        return $this->maxBytes;
    }
}
