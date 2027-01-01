<?php
/** Pseudonymization of IPv4 and IPv6 addresses in log text. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

/**
 * Recognizes network addresses in free-form text and masks them through SensitiveValueMask.
 *
 * PiiRedactor runs this pass first when the redaction policy includes IP addresses. Both shapes are
 * matched by pattern alone, so the guards that keep ordinary dotted or colon-separated text intact live here.
 */
final class IpAddressRedactor {

    /** Mask every IPv4 and IPv6 address in the text. */
    public static function redact(string $text): string {
        return self::redactIpv6(self::redactIpv4($text));
    }

    /**
     * @param string $text @return string
     *
     * Two constraints keep this from matching ordinary dotted runs that are
     * not network data. Each octet is range-checked (0-255), so a decimal
     * sequence like "1024.768.900.640" is not an address; and the match may
     * not be adjacent to another dotted-number segment, so "1.2.3.4.5" is
     * left whole instead of having its fourth segment hashed. The trailing
     * guard deliberately still allows a plain sentence period, so
     * "blocked 203.0.113.42." is redacted normally.
     *
     * The octet accepts leading zeros ("010.000.000.001") because some
     * proxies and legacy access logs zero-pad. Narrowing the range must
     * never cost a redaction that used to happen: over-redaction is
     * fail-safe here, under-redaction leaks an address.
     */
    private static function redactIpv4(string $text): string {
        $octet = '(?:25[0-5]|2[0-4]\d|[01]?\d?\d)';

        return RedactionError::checked(preg_replace_callback(
            '/(?<![\w.])(?:' . $octet . '\.){3}' . $octet . '(?!\w)(?!\.\d)/',
            static function (array $matches): string {
                return SensitiveValueMask::maskIp($matches[0]);
            },
            $text
        ));
    }

    /**
     * @param string $text @return string
     *
     * A bare '::' is the unspecified address and identifies nobody. The
     * alternation skips it, and the guards protect identifiers such as
     * 'ABJ_404_Solution_ErrorHandler::processFatalError' in stack traces.
     *
     * A letters-only label can introduce an address when a letter outside
     * a-f rules it out as an address group. \K keeps the label and its
     * colon outside the match. A trailing colon is a delimiter at the
     * end of the string or before a character other than a colon or hex digit.
     *
     * isStaticMemberReference() protects hex-letter PHP names such as
     * 'Db::fee()', which have the characters of a compressed address.
     */
    private static function redactIpv6(string $text): string {
        $group = '[0-9a-fA-F]{1,4}';

        $address =
            '(?:' . $group . ':){7}' . $group
            . '|(?:' . $group . ':){1,7}:'
            . '|(?:' . $group . ':){1,6}:' . $group
            . '|(?:' . $group . ':){1,5}(?::' . $group . '){1,2}'
            . '|(?:' . $group . ':){1,4}(?::' . $group . '){1,3}'
            . '|(?:' . $group . ':){1,3}(?::' . $group . '){1,4}'
            . '|(?:' . $group . ':){1,2}(?::' . $group . '){1,5}'
            . '|' . $group . ':(?::' . $group . '){1,6}'
            . '|:(?::' . $group . '){1,7}';

        $label = '[a-fA-F]*[g-zG-Z][a-zA-Z]*:';
        $leftBoundary = '(?<![0-9A-Za-z_])(?:(?<!:)|' . $label . '\K)';
        $rightBoundary = '(?![0-9A-Za-z_]|:[0-9a-fA-F:])';

        return RedactionError::checked(preg_replace_callback(
            '/' . $leftBoundary . '(?:' . $address . ')' . $rightBoundary . '/',
            static function (array $matches): string {
                return self::isStaticMemberReference($matches[0])
                    ? $matches[0]
                    : SensitiveValueMask::maskIp($matches[0]);
            },
            $text
        ));
    }

    /**
     * Whether an address-shaped match is PHP's 'Class::member' syntax.
     *
     * A PHP name begins with a letter. An assigned IPv6 address whose first
     * written group begins with a letter has four digits there, in unique
     * local (fc00 to fdff), link local (fe80 to febf) or multicast and
     * '::ffff' mapped (ff00 to ffff) space. A single name on either side of
     * '::' that begins with a letter and is in none of them names no host.
     */
    private static function isStaticMemberReference(string $candidate): bool {
        $name = '(?:[a-f][0-9a-f]{0,3})?';
        $assigned = '(?:f[cdf][0-9a-f]|fe[89ab])[0-9a-f]';

        return preg_match('/^(?!:*' . $assigned . '(?::|$))' . $name . '::' . $name . '$/i', $candidate) === 1;
    }
}
