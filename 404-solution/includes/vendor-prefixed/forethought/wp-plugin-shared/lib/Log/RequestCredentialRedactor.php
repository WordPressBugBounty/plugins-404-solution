<?php
/** Redaction policy ported from 404 Solution's RequestCredentialRedactor. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

/**
 * Masks the credential-bearing values that a request carries, in text that
 * names them: Authorization and API-key headers, cookie headers and
 * $_COOKIE assignments, sensitive form / JSON body fields, and WordPress
 * nonces.
 *
 * Every pattern here is anchored on a literal field name, so the value to
 * mask is never in doubt and the replacement is a constant. That is the whole
 * difference from PiiRedactor, which has to RECOGNIZE
 * unlabeled shapes (an address, an IP, a path) in free-form text and has
 * repeatedly over-matched ordinary diagnostics while doing it. Keeping the
 * two apart keeps the risky half small and lets a caller that only has a
 * request dump to scrub run this without the shape-recognition passes.
 *
 * Ordering note: run this BEFORE the shape-recognition passes. A masked
 * value is inert to them ('[REDACTED]' and 'nonce-a1b2c3d4' match nothing
 * downstream), whereas a header value left in the clear can be misread as
 * an address or a token.
 */
final class RequestCredentialRedactor {

    /**
     * Field names whose value is a credential wherever it appears -- as a
     * query/form pair, as a PHP superglobal assignment, or as a JSON member.
     */
    public const SENSITIVE_FIELD_NAMES = 'password|passwd|pwd|secret|credit_card|card_number|cvv|ssn'
        . '|api_key|private_key|access_token|refresh_token';

    /**
     * Link Rot Repair's privacy contract matches these fragments anywhere in a structured key. A message
     * authentication code is matched as "hmac" anywhere, or "mac"/"macs" as a word of its own: those three
     * letters also sit inside "machine" and "macro".
     */
    private const PRIVATE_FIELD_PARTS = 'secret|signing|signature|token|passwd|password|pwd|auth|credential'
        . '|cookie|session|api_key|apikey|license_key|licensekey|email|e-mail|e_mail|contact|challenge|verifier|nonce'
        . '|hmac|(?<![a-z])macs?(?![a-z])';

    /**
     * A double-quoted value, which may contain an escaped quote. One that was cut off before its closing quote
     * runs to the end of the line, so a truncated log entry does not show the part that is left.
     */
    private const DOUBLE_QUOTED = '"(?:(?s:[^"\\\\]++|\\\\.)*+"|[^\r\n]*)';

    /** The same in either kind of quote; the other kind is an ordinary character. */
    private const QUOTED_VALUE = '(?:' . self::DOUBLE_QUOTED . '|\'(?:(?s:[^\'\\\\]++|\\\\.)*+\'|[^\r\n]*))';

    /** A number as PHP or JSON writes it, a large card number in exponent form included. */
    private const NUMBER = '-?\d[\d.eE+-]*';

    /**
     * @param string $text
     * @return string the text with every labeled credential value replaced
     */
    public static function redact(string $text, bool $private = false): string {
        $text = self::redactAuthorizationHeaders($text, $private);
        $text = self::redactCookieValues($text, $private);
        $text = self::redactSensitiveFormFields($text, $private);

        return self::redactNonces($text);
    }

    /** Whether the policy treats a structured context field as sensitive. */
    public static function isSensitiveKey(string $key, bool $private = false): bool {
        $exact = '^(?:' . self::SENSITIVE_FIELD_NAMES
            . '|authorization|cookie|set-cookie|x-api-key|x-auth-token|x-access-token|_wpnonce)$';
        $pattern = $private ? $exact . '|' . self::PRIVATE_FIELD_PARTS : $exact;
        $matched = preg_match('/' . $pattern . '/iD', $key);
        if ($matched === false) {
            throw RedactionError::patternFailure();
        }
        return $matched === 1;
    }

    /** @param string $text @return string */
    private static function redactAuthorizationHeaders(string $text, bool $private): string {
        $marker = $private ? SensitiveValueMask::PRIVATE_MARKER : '[REDACTED]';
        if ($private) {
            $text = RedactionError::checked(preg_replace(
                '/\b(Authorization[ \t]*:)[^\r\n]*/i',
                '$1 ' . $marker,
                $text
            ));
            $text = RedactionError::checked(preg_replace(
                '#(\bBearer[ \t]+)[A-Za-z0-9\-._~+/]+=*#i',
                '$1' . $marker,
                $text
            ));
        } else {
            $text = RedactionError::checked(preg_replace(
                // Digest carries a list of parameters, so its credentials run to the end of the line.
                '/\b(Authorization:\s*)(?|(Digest)\s+\S[^\r\n]*|(Bearer|Basic|Token)\s+\S+)/i',
                '$1$2 ' . $marker,
                $text
            ));
        }

        return RedactionError::checked(preg_replace(
            '/\b(X-API-Key|X-Auth-Token|X-Access-Token):\s*\S+/i',
            '$1: ' . $marker,
            $text
        ));
    }

    /** @param string $text @return string */
    private static function redactCookieValues(string $text, bool $private): string {
        $marker = $private ? SensitiveValueMask::PRIVATE_MARKER : '[REDACTED]';
        $header = $private
            ? '/\b((?:Cookie|Set-Cookie)[ \t]*:)[^\r\n]*/i'
            : '/\b((?:Cookie|Set-Cookie):)\s*\S[^\r\n]*/i';
        $text = RedactionError::checked(preg_replace(
            $header,
            '$1 ' . $marker,
            $text
        ));

        return RedactionError::checked(preg_replace(
            '/(\$_COOKIE\s*\[\s*[\'"][^\'"]*[\'"]\s*\])\s*=\s*' . self::QUOTED_VALUE . '/i',
            '$1 = \'' . $marker . '\'',
            $text
        ));
    }

    /** @param string $text @return string */
    private static function redactSensitiveFormFields(string $text, bool $private): string {
        $sensitiveKeys = self::SENSITIVE_FIELD_NAMES;
        $marker = $private ? SensitiveValueMask::PRIVATE_MARKER : '[REDACTED]';
        // The private URL pass keeps each query key visible while masking its value.
        $unquotedValue = $private ? '[^&\s]+' : '\S+';

        $text = RedactionError::checked(preg_replace(
            '/\b(' . $sensitiveKeys . ')\s*=\s*(?:' . self::QUOTED_VALUE . '|' . $unquotedValue . ')/i',
            '$1=' . $marker,
            $text
        ));

        $text = RedactionError::checked(preg_replace(
            '/(\$_(?:POST|GET|REQUEST)\s*\[\s*[\'"](?:' . $sensitiveKeys . ')[\'"]\s*\])\s*(?:=\s*(?:' . self::QUOTED_VALUE . '|' . self::NUMBER . '))?/i',
            '$1=' . $marker,
            $text
        ));

        return RedactionError::checked(preg_replace(
            '/"(' . $sensitiveKeys . ')"\s*:\s*(?:' . self::DOUBLE_QUOTED . '|' . self::NUMBER . ')/i',
            '"$1":"' . $marker . '"',
            $text
        ));
    }

    /**
     * @param string $text @return string
     *
     * A nonce is hashed rather than blanked so that the same nonce can be
     * recognized across log lines (it is the key evidence in a "nonce
     * mismatch" report) without the value itself being reusable.
     */
    private static function redactNonces(string $text): string {
        return RedactionError::checked(preg_replace_callback(
            '/_wpnonce=([A-Za-z0-9]+)/',
            static function (array $matches): string {
                return '_wpnonce=nonce-' . substr(md5($matches[1]), 0, 8);
            },
            $text
        ));
    }
}
