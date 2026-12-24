<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\OptionRow;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The value stored in place of a visitor's IP address while "Log raw IPs" is off.
 *
 * The keyed hash stores no part of the address. Its key lives in the site's own options table, separate from the log
 * rows. It survives authentication salt rotation and differs across subsites, so the same address remains findable
 * and counts as one visitor on that site.
 *
 * The hash is taken over the stand-in that earlier releases stored (first three IPv4 octets in clear plus a hash of
 * the last; for IPv6 the leading groups), not over the raw address. That keeps every address distinct that was distinct
 * before, and lets maintenance convert a stored old stand-in in place to the value a new visit gets.
 */
final class ABJ404_Solution_VisitorIpPseudonym {

    /**
     * Matches an old stand-in: a "." or ":" separator followed by the 12-character base-32 hash at the end. A raw address
     * never ends in a 12-character part, and the current stand-in has no separator. Usable as a MySQL REGEXP and, wrapped
     * in delimiters, as a PCRE.
     */
    public const OLD_STORED_PATTERN = '[.:][0-9a-v]{12}$';

    /** Hex characters kept from the keyed hash: 64 bits, far beyond any site's distinct visitors. */
    private const LENGTH = 16;
    private const KEY_OPTION = 'abj404_visitor_ip_key';

    /**
     * The stand-in for a visitor address.
     *
     * @param string $address The address as the request reported it.
     * @return string '' for an empty address or when the site key is unavailable.
     */
    public static function forAddress(string $address): string {
        if (trim($address) === '') {
            return '';
        }
        return self::keyedForWrite(self::oldStandIn($address));
    }

    /**
     * Convert a value an older release stored. Null means the value needs no conversion. An empty string means
     * the key is unavailable and maintenance must retry this row.
     */
    public static function fromOldStoredValue(string $stored): ?string {
        if (preg_match('/' . self::OLD_STORED_PATTERN . '/D', $stored) !== 1 || filter_var($stored, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        return self::keyedForWrite($stored);
    }

    /**
     * @return list<string> Stored representations of a valid address for a site operator's privacy request.
     * @throws RuntimeException If the key cannot be read or is invalid.
     */
    public static function lookupValues(string $address): array {
        $address = trim($address);
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return array();
        }
        $old = self::oldStandIn($address);
        $values = array($address, $old);
        $key = self::readSiteKey();
        if ($key !== null) {
            $values[] = self::keyed($old, $key);
        }
        return $values;
    }

    private static function keyed(string $oldStandIn, string $key): string {
        return substr(hash_hmac('sha256', $oldStandIn, $key), 0, self::LENGTH);
    }

    private static function keyedForWrite(string $oldStandIn): string {
        try {
            $key = self::readSiteKey();
            if ($key === null) {
                // Concurrent first visits must all use the key that won the insert.
                $key = self::requireValidKey(self::keyRow()->update(
                    static fn(?string $stored): string => $stored ?? bin2hex(random_bytes(32))
                ));
            }
            return self::keyed($oldStandIn, $key);
        } catch (Throwable $failure) {
            abj404_logPhpFallback('early-boot', '[VISITOR_IP_KEY_UNAVAILABLE] Could not load the visitor IP key ('
                . get_class($failure) . ' code ' . $failure->getCode() . ').');
            return '';
        }
    }

    /** Return null only when the option's absence is confirmed by the database. */
    private static function readSiteKey(): ?string {
        if (!function_exists('get_option')) {
            throw new RuntimeException('WordPress options are unavailable.');
        }
        $key = ABJ404_Solution_OptionShapeRead::scalar(self::KEY_OPTION);
        if ($key === false) {
            // WordPress can cache a failed read as missing. Confirm the result before omitting keyed rows.
            $row = self::keyRow()->read();
            if ($row === null) {
                return null;
            }
            $key = $row['exact'] ? $row['option_value'] : null;
        }
        return self::requireValidKey($key);
    }

    private static function keyRow(): OptionRow {
        $runtime = ABJ404_Solution_SharedRuntime::get();
        if ($runtime === null) {
            throw new RuntimeException('The visitor IP key storage is unavailable.');
        }
        return $runtime->database()->optionRow(self::KEY_OPTION);
    }

    /** @param mixed $key */
    private static function requireValidKey($key): string {
        if (!is_string($key) || preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1) {
            throw new RuntimeException('The stored visitor IP key is invalid.');
        }
        return $key;
    }

    /**
     * The stand-in earlier releases stored: the address with its last IPv4 octet (or, for IPv6, everything from the
     * fourth group on) replaced by a 12-character base-32 prefix of the md5 of the first replaced part.
     */
    private static function oldStandIn(string $address): string {
        $partsToStrip = 1;
        $separator = '.';
        $parts = explode('.', $address);
        if (count($parts) === 1) {
            $parts = explode(':', $address);
            if (count($parts) > 1) {
                $partsToStrip = max(count($parts) - 3, 1);
                $separator = ':';
            }
        }
        $kept = implode($separator, array_slice($parts, 0, count($parts) - $partsToStrip));
        return $kept . $separator . self::oldHashPrefix($parts[count($parts) - $partsToStrip]);
    }

    /** The old base-32 md5 prefix, computed without base_convert's precision warnings on PHP 8.4+. */
    private static function oldHashPrefix(string $value): string {
        $digest = md5($value);
        $number = 0;
        foreach (str_split($digest) as $digit) {
            // PHP promotes to float at integer overflow, as base_convert did.
            $number = $number * 16 + hexdec($digit);
        }
        if (is_int($number)) {
            return substr(base_convert($digest, 16, 32), 0, 12);
        }

        $digits = '0123456789abcdefghijklmnopqrstuv';
        $base32 = '';
        do {
            $base32 = $digits[(int)fmod($number, 32)] . $base32;
            $number /= 32;
        } while ($number >= 1);
        return strlen($base32) > 12 ? substr($base32, 0, 12) : $base32;
    }
}
