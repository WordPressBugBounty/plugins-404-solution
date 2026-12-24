<?php
/** The checked SQL fragments every uninstall storage operation builds its statements from. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\ServerInteger;

/** @internal */
final class CheckedSql
{
    /** The Runner option that reads from the primary server, so a replica's lag cannot hide a remaining row. */
    public const PRIMARY = ['primary' => true];

    /**
     * Find candidates using the column's collation, or compare validated ASCII table identifiers.
     * Names travel as `_utf8mb4 X'..'` literals: a literal is coercible and takes the column's collation, while a
     * CAST(.. AS CHAR) result carries the connection collation and fails with error 1267 on MariaDB 11.4 and later
     * when that differs from the table's (utf8mb4_uca1400_ai_ci against utf8mb4_unicode_ci).
     * Keep the prepared statements and placeholder lists literal for WordPress 5.0 and the release SQL check.
     */
    public static function inList(string $column, array $values): string
    {
        global $wpdb;
        switch ($column) {
            case 'option_name':
                return self::forServer($wpdb->prepare('option_name IN ('
                    . implode(', ', array_fill(0, count($values), '_utf8mb4 X%s')) . ')', array_map('bin2hex', $values)));
            case 'meta_key':
                return self::forServer($wpdb->prepare('meta_key IN ('
                    . implode(', ', array_fill(0, count($values), '_utf8mb4 X%s')) . ')', array_map('bin2hex', $values)));
            case 'TABLE_NAME':
                return $wpdb->prepare('TABLE_NAME IN (' . implode(', ', array_fill(0, count($values), '%s')) . ')', $values);
        }
        throw UninstallFailure::storageRefused('sql.column');
    }

    /** Compare text byte for byte after converting both operands to the same charset. */
    public static function exactInList(string $column, array $values): string
    {
        global $wpdb;
        // ASCII transport avoids wpdb's table-level text check changing a literal on mixed-charset tables.
        $hex = array_map('bin2hex', $values);
        switch ($column) {
            case 'option_name':
                return self::forServer($wpdb->prepare('CAST(CONVERT(option_name USING utf8mb4) AS BINARY) IN ('
                    . implode(', ', array_fill(0, count($hex), 'CAST(CONVERT(CAST(UNHEX(%s) AS CHAR) USING utf8mb4) AS BINARY)')) . ')', $hex));
            case 'meta_key':
                return self::forServer($wpdb->prepare('CAST(CONVERT(meta_key USING utf8mb4) AS BINARY) IN ('
                    . implode(', ', array_fill(0, count($hex), 'CAST(CONVERT(CAST(UNHEX(%s) AS CHAR) USING utf8mb4) AS BINARY)')) . ')', $hex));
            case 'meta_value':
                return self::forServer($wpdb->prepare('CAST(CONVERT(meta_value USING utf8mb4) AS BINARY) IN ('
                    . implode(', ', array_fill(0, count($hex), 'CAST(CONVERT(CAST(UNHEX(%s) AS CHAR) USING utf8mb4) AS BINARY)')) . ')', $hex));
            case 'post_type':
                return self::forServer($wpdb->prepare('CAST(CONVERT(post_type USING utf8mb4) AS BINARY) IN ('
                    . implode(', ', array_fill(0, count($hex), 'CAST(CONVERT(CAST(UNHEX(%s) AS CHAR) USING utf8mb4) AS BINARY)')) . ')', $hex));
        }
        throw UninstallFailure::storageRefused('sql.column');
    }

    /** Match an option name column against a LIKE pattern, with one fixed statement per column. */
    public static function nameLike(string $column, string $pattern): string
    {
        global $wpdb;
        switch ($column) {
            case 'option_name':
                return self::forServer($wpdb->prepare('option_name LIKE _utf8mb4 X%s', bin2hex($pattern)));
            case 'meta_key':
                return self::forServer($wpdb->prepare('meta_key LIKE _utf8mb4 X%s', bin2hex($pattern)));
        }
        throw UninstallFailure::storageRefused('sql.column');
    }

    /** Page past the stored bytes without interpreting them as connection text. */
    public static function nameAfter(string $column, string $cursor): string
    {
        global $wpdb;
        switch ($column) {
            case 'option_name':
                return $wpdb->prepare('CAST(option_name AS BINARY) > UNHEX(%s)', bin2hex($cursor));
            case 'meta_key':
                return $wpdb->prepare('CAST(meta_key AS BINARY) > UNHEX(%s)', bin2hex($cursor));
        }
        throw UninstallFailure::storageRefused('sql.column');
    }

    /**
     * The statement as the connected server can run it. The statements here name utf8mb4, the widest character set WordPress
     * stores text in; a server that has none (MySQL before 5.5.3, MariaDB 5.1) holds the same columns in utf8, which compares
     * the same bytes. WordPress answers the capability from the server version, as it does for its own table charset.
     */
    public static function forServer(string $sql): string
    {
        global $wpdb;
        $hasUtf8mb4 = !method_exists($wpdb, 'has_cap') || $wpdb->has_cap('utf8mb4');
        return $hasUtf8mb4 ? $sql : str_replace('utf8mb4', 'utf8', $sql);
    }

    /** A WordPress core table's quoted name, refused unless it is a plain identifier. */
    public static function coreTable(string $property): string
    {
        global $wpdb;
        return self::identifier((string) $wpdb->{$property});
    }

    /** A table name quoted for DDL, refused unless it is a plain identifier. */
    public static function identifier(string $table): string
    {
        if (preg_match('~\A[A-Za-z0-9_]+\z~', $table) !== 1) {
            throw UninstallFailure::storageRefused('tables.identifier');
        }
        return chr(96) . $table . chr(96);
    }

    /**
     * Whether a remaining-row count is MySQL's own zero. A cast would read a float 0.0 as zero and report rows the
     * database never counted as cleared.
     */
    public static function noneRemain(?array $row): bool
    {
        return ServerInteger::exact($row['remaining'] ?? null) === '0';
    }
}
