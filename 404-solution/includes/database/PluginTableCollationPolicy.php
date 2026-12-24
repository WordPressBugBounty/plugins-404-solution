<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The charset and collation the plugin's own tables are created in and repaired to.
 *
 * The single owner of that choice, on every engine: the CREATE path
 * ({@see ABJ404_Solution_DatabaseTableDdlExecutor::applyPluginTableCharsetCollate()})
 * and the collation-drift repair
 * ({@see ABJ404_Solution_DatabaseUpgradeCollationDrift::correctCollations()})
 * both ask here, so a table cannot be created in one collation and then
 * converted to another by the next maintenance pass. An engine with utf8mb4 asks
 * {@see utf8mb4Collation()}; one without it (MySQL older than 5.5.3) asks
 * {@see connectionCharsetPair()}, and {@see engineLacksUtf8mb4()} says which.
 *
 * A redirect source matches a request in any letter case (owner decision,
 * KD-476). The visitor's lookup narrows by the url index and then keeps the
 * rows that differ only in letter case; the index can offer another
 * capitalization only when the column ignores letter case. So a site collation
 * that compares letter case (wp-config DB_COLLATE utf8mb4_bin, *_as_cs,
 * *_nopad_bin) is replaced by the default, and one that ignores it is kept, so
 * the site's own sort and comparison rules still apply (KD-492).
 *
 * Mixing stays safe: the plugin compares its own columns with each other (all
 * in this one collation), and a plugin column compared with a WordPress core
 * column in the site's *_bin collation resolves to the *_bin collation of the
 * shared charset rather than failing with "Illegal mix of collations".
 *
 * Recognising a table that is already in the chosen collation is the same
 * question as choosing it, so the name rules both need live here as well
 * ({@see isSameCollation()}, {@see charsetSpellings()}).
 */
final class ABJ404_Solution_PluginTableCollationPolicy {

    /**
     * The utf8mb4 collation for the plugin's tables on this site.
     *
     * @param mixed $siteCollation Typically $wpdb->collate (DB_COLLATE).
     * @return string A case-insensitive utf8mb4_* collation name, safe to interpolate.
     */
    public static function utf8mb4Collation($siteCollation): string {
        $collation = ABJ404_Solution_DatabaseCollationHelper::utf8mb4CollationOrFallback($siteCollation);
        return self::ignoresLetterCase($collation)
            ? $collation : ABJ404_Solution_DatabaseCollationHelper::DEFAULT_UTF8MB4_COLLATION;
    }

    /**
     * Whether the connection's engine has no utf8mb4 (MySQL older than 5.5.3, or a client library built
     * without it), the one case where {@see connectionCharsetPair()} replaces utf8mb4.
     *
     * @param mixed $connection Typically the global $wpdb. Anything that cannot answer has_cap() is
     *        treated as a utf8mb4 engine: the plugin's tables are utf8mb4 unless the engine says it cannot.
     * @return bool
     */
    public static function engineLacksUtf8mb4($connection): bool {
        return ABJ404_Solution_DatabaseEngineProfile::engineLacksUtf8mb4($connection);
    }

    /**
     * The charset and collation for the plugin's tables on an engine WITHOUT utf8mb4, as ONE pair (KD-597).
     *
     * Both halves are decided here, together, and the caller uses this pair for every place it names a
     * charset or a collation (column placeholders, table options), so a column can never be in a
     * collation the table default contradicts and the engine never sees a collation of another charset.
     *
     * The charset is the connection's own (utf8 when WordPress left it empty). The collation is, in
     * order: the site's DB_COLLATE when it belongs to that charset and ignores letter case, so the site's
     * own comparison rules apply as on a utf8mb4 engine (KD-492); otherwise the charset's own default
     * collation on this server, when that one ignores letter case. DB_COLLATE is routinely empty (the
     * WordPress default), case-sensitive (utf8_bin) or left over from another charset, and none of those
     * may reach a statement.
     *
     * When neither qualifies there is no honest pair and the answer is null; the caller must refuse to
     * create the table rather than put it in a collation nobody chose. A charset whose server default is
     * not case-insensitive (the binary pseudo charset) is the only way to get there on a working server;
     * an unreadable catalog is the other.
     *
     * @param mixed $charset Typically $wpdb->charset; empty means utf8.
     * @param mixed $siteCollation Typically $wpdb->collate (DB_COLLATE).
     * @param callable(string): string $serverDefaultCollation Reads a charset's default collation from the
     *        server catalog ({@see ABJ404_Solution_CharacterSetCatalog::defaultCollation()}). Called at most
     *        once, and only when the site collation cannot be used, so a site that names a good collation
     *        costs no query.
     * @return array{charset: string, collation: string}|null Bare identifiers, safe to interpolate, or null.
     */
    public static function connectionCharsetPair($charset, $siteCollation, callable $serverDefaultCollation): ?array {
        $charsetName = ABJ404_Solution_DatabaseCollationHelper::sanitizeCollationName($charset);
        if ($charsetName === '') {
            $charsetName = 'utf8';
        }
        $site = ABJ404_Solution_DatabaseCollationHelper::sanitizeCollationName($siteCollation);
        if (self::isCaselessCollationOfCharset($site, $charsetName)) {
            return array('charset' => $charsetName, 'collation' => $site);
        }
        $default = ABJ404_Solution_DatabaseCollationHelper::sanitizeCollationName($serverDefaultCollation($charsetName));
        if (self::isCaselessCollationOfCharset($default, $charsetName)) {
            return array('charset' => $charsetName, 'collation' => $default);
        }
        return null;
    }

    /**
     * Whether a collation compares letters without regard to case.
     *
     * MySQL and MariaDB name every case-insensitive collation with a `_ci`
     * suffix (utf8mb4_unicode_ci, utf8mb4_0900_ai_ci, utf8mb4_0900_as_ci,
     * utf8mb4_uca1400_nopad_ai_ci); `_bin`, `_cs` and `_as_cs` all compare
     * letter case.
     *
     * @param mixed $collation Raw identifier from wpdb, information_schema or DDL.
     * @return bool
     */
    public static function ignoresLetterCase($collation): bool {
        $sanitized = strtolower(ABJ404_Solution_DatabaseCollationHelper::sanitizeCollationName($collation));
        return strlen($sanitized) > 3 && substr($sanitized, -3) === '_ci';
    }

    /**
     * Whether two collation names are the same collation.
     *
     * A table the plugin created in `utf8_general_ci` is reported by MySQL 8.0 and MariaDB 10.6 or newer as
     * `utf8mb3_general_ci`: the engine accepts `utf8` in DDL but names the charset utf8mb3 in its catalog.
     * Comparing the two spellings as different strings makes every table read as drifted forever, so the
     * drift repair would convert it on every pass. Case and spelling of that one charset prefix are the only
     * differences ignored; the rest of the name is compared as written.
     *
     * @param mixed $a Raw collation name.
     * @param mixed $b Raw collation name.
     * @return bool False when either is not a usable name.
     */
    public static function isSameCollation($a, $b): bool {
        $nameOfA = self::foldUtf8Spelling($a);
        return $nameOfA !== '' && $nameOfA === self::foldUtf8Spelling($b);
    }

    /**
     * Every name the engine may give one charset, lower-cased and sanitized.
     *
     * The three-byte unicode charset is `utf8` to WordPress and to every engine older than MySQL 8.0 /
     * MariaDB 10.6, and `utf8mb3` in the catalog of every newer one, so a catalog lookup that knows one
     * spelling finds nothing on the other kind of server. The list always has two entries so a caller can
     * bind both into one IN (...) without a variable placeholder count.
     *
     * @param mixed $charset Raw charset name.
     * @return array<int, string> Two spellings (equal when the charset has one), or none for an unusable name.
     */
    public static function charsetSpellings($charset): array {
        $name = strtolower(ABJ404_Solution_DatabaseCollationHelper::sanitizeCollationName($charset));
        if ($name === '') {
            return array();
        }
        return in_array($name, array('utf8', 'utf8mb3'), true) ? array('utf8', 'utf8mb3') : array($name, $name);
    }

    /**
     * Whether a collation belongs to a charset and ignores letter case.
     *
     * @param string $collation Sanitized collation name.
     * @param string $charset Sanitized charset name.
     * @return bool
     */
    private static function isCaselessCollationOfCharset(string $collation, string $charset): bool {
        if (!self::ignoresLetterCase($collation)) {
            return false;
        }
        // MySQL collation names are `<charset>_<...>`: the charset is the segment before the first underscore.
        $charsetOfCollation = self::charsetSpellings(explode('_', $collation, 2)[0]);
        return $charsetOfCollation !== array() && in_array($charsetOfCollation[0], self::charsetSpellings($charset), true);
    }

    /**
     * A collation name in the one spelling used to compare names: lower case, utf8mb3 written as utf8.
     *
     * @param mixed $collation Raw collation name.
     * @return string '' when the input is not a usable name.
     */
    private static function foldUtf8Spelling($collation): string {
        $name = strtolower(ABJ404_Solution_DatabaseCollationHelper::sanitizeCollationName($collation));
        return (string)preg_replace('/^utf8mb3(?=_|$)/', 'utf8', $name);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PluginTableCollationPolicy::class);
}
