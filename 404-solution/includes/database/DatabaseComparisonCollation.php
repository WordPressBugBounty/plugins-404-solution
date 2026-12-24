<?php

if (!defined('ABSPATH')) {
    exit;
}

/** Charset and collation pairs for comparisons on the connected engine. */
final class ABJ404_Solution_DatabaseComparisonCollation {

    /** A comparison collation available on both floor engines. */
    private const DEFAULT_UTF8_COLLATION = 'utf8_unicode_ci';

    /**
     * The matching charset and collation for CONVERT and CAST expressions.
     * @param mixed $preferredCollation A site or column collation.
     * @param mixed $connection The wpdb to ask, or the global $wpdb when null.
     * @return array{charset: string, collation: string} Bare SQL identifiers.
     */
    public static function comparisonPair($preferredCollation, $connection = null): array {
        $charset = ABJ404_Solution_DatabaseEngineProfile::comparisonCharset($connection);
        if ($charset === 'utf8mb4') {
            $collation = ABJ404_Solution_DatabaseCollationHelper::utf8mb4CollationOrFallback($preferredCollation);
        } else {
            $name = ABJ404_Solution_DatabaseCollationHelper::sanitizeCollationName($preferredCollation);
            $collation = stripos($name, 'utf8_') === 0 ? $name : self::DEFAULT_UTF8_COLLATION;
        }
        return array('charset' => $charset, 'collation' => $collation);
    }

    /**
     * SQL template slots for a comparison in the site's collation where supported.
     * @return array<string,string>
     */
    public static function comparisonPlaceholders(): array {
        global $wpdb;
        $pair = self::comparisonPair($wpdb->collate ?? '');
        return array('{comparison_charset}' => $pair['charset'], '{comparison_collate}' => $pair['collation']);
    }
}
