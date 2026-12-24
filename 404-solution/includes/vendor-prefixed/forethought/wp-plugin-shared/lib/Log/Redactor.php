<?php
/** Shared text and structured-context redaction for the local log. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

/** Apply the configured policy to everything the writer can store. */
final class Redactor
{
    public const DIAGNOSTIC = 'diagnostic';
    public const PRIVATE = 'private';

    private const MAX_DEPTH = 512;

    private PiiRedactor $text;
    private bool $redactIps;
    private bool $private;
    private string $marker;
    /** @var array<string, string> Exact values and their replacement text. */
    private array $secretMasks;

    /**
     * Configure text and context masking for this plugin.
     *
     * @param self::DIAGNOSTIC|self::PRIVATE $policy Validated by the log section at runtime boot.
     * @param list<non-empty-string> $secretValues Exact values to remove before pattern matching.
     * @param bool $redactAllAbsolutePaths Treat ambiguous root-relative text as filesystem paths in reports.
     */
    public function __construct(
        bool $redactIps = true,
        string $policy = self::DIAGNOSTIC,
        array $secretValues = [],
        bool $redactAllAbsolutePaths = false
    ) {
        $this->text = new PiiRedactor($redactAllAbsolutePaths);
        $this->redactIps = $redactIps;
        $this->private = $policy === self::PRIVATE;
        $this->marker = $this->private ? SensitiveValueMask::PRIVATE_MARKER : '[REDACTED]';
        $this->secretMasks = array_fill_keys($secretValues, $this->marker);
    }

    /** Mask request credentials and PII in one string. */
    public function redact(string $text): string
    {
        $text = strtr($text, $this->secretMasks);
        return $this->private
            ? $this->text->redactPrivate($text, $this->redactIps)
            : $this->text->redact($text, $this->redactIps);
    }

    /** Mask string keys and values while preserving the shape of a context array. */
    public function context(array $context): array
    {
        return $this->redactArray($context, 0);
    }

    private function redactArray(array $context, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            throw new RedactionError(
                'LOG_REDACTION_CONTEXT_DEPTH',
                'log.context',
                'The log context nesting is too deep to redact.',
                'Supply a shallow, acyclic context array.'
            );
        }
        $clean = [];
        foreach ($context as $key => $value) {
            $label = is_string($key) ? $this->redact($key) : $key;
            $clean[$label] = is_string($key) && RequestCredentialRedactor::isSensitiveKey($key, $this->private)
                ? $this->marker
                : $this->redactValue($value, $depth);
        }
        return $clean;
    }

    /** @param mixed $value */
    private function redactValue($value, int $depth)
    {
        if (is_array($value)) {
            return $this->redactArray($value, $depth + 1);
        }
        if (is_string($value)) {
            return $this->redact($value);
        }
        // Objects may implement JsonSerializable and emit data never seen here.
        if (is_object($value)) {
            return '[object]';
        }
        return is_resource($value) ? '[resource]' : $value;
    }
}
