<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The refusal wpdb::query() gives a write statement whose text its target
 * table cannot store, for statements wpdb itself cannot check.
 *
 * wpdb refuses a statement holding text its target table's character set
 * cannot store (a 4-byte character for a utf8mb3 table), because the server,
 * which WordPress runs without strict mode, would store it truncated or as
 * '?'. wpdb finds the target table in the statement's own text, so the check
 * falls back to the connection's character set for any statement that does
 * not start with the write itself: a write carried in a SET for PREPARE, or
 * one behind a leading comment. This applies wpdb's own check, through its
 * public methods, to the write statement as written.
 */
final class ABJ404_Solution_StatementTextCharsetCheck {

    /**
     * The table an INSERT, REPLACE, UPDATE or DELETE writes, matched the way
     * wpdb::get_table_from_query() matches it (WordPress 4.2 to current).
     */
    private const WRITTEN_TABLE = '/^\s*(?:'
        . 'INSERT(?:\s+LOW_PRIORITY|\s+DELAYED|\s+HIGH_PRIORITY)?(?:\s+IGNORE)?(?:\s+INTO)?'
        . '|REPLACE(?:\s+LOW_PRIORITY|\s+DELAYED)?(?:\s+INTO)?'
        . '|UPDATE(?:\s+LOW_PRIORITY)?(?:\s+IGNORE)?'
        . '|DELETE(?:\s+LOW_PRIORITY|\s+QUICK|\s+IGNORE)*(?:.+?FROM)?'
        . ')\s+((?:[0-9a-zA-Z$_.`-]|[\xC2-\xDF][\x80-\xBF])+)/is';

    /**
     * wpdb's refusal text for this statement, or null when wpdb would send it.
     *
     * Null as well for an all-ASCII statement, a statement whose written table
     * cannot be found (wpdb falls back to the connection's character set for
     * those too), a table wpdb reports as binary or not a string table, and
     * an envelope without wpdb's character-set methods, which has no such
     * check of its own.
     *
     * @param object $wpdb WordPress-compatible envelope.
     */
    public static function refusalFor(object $wpdb, string $sql): ?string {
        if (preg_match('/[^\x00-\x7F]/', $sql) !== 1
                || !is_callable(array($wpdb, 'get_col_charset'))
                || !is_callable(array($wpdb, 'strip_invalid_text_for_column'))) {
            return null;
        }
        $table = self::writtenTableOf($sql);
        if ($table === null) {
            return null;
        }
        // An empty column name is no column, for which wpdb answers with the
        // table's character set, the one its query check uses.
        $charset = $wpdb->get_col_charset($table, '');
        if ($charset === false || $charset === 'binary') {
            return null;
        }
        $stripped = is_string($charset) ? $wpdb->strip_invalid_text_for_column($table, '', $sql) : $charset;
        if ($stripped === $sql) {
            return null;
        }
        $reason = is_object($stripped) && method_exists($stripped, 'get_error_message')
            ? ' (' . (string)$stripped->get_error_message() . ')' : '';
        return 'Could not perform query because it contains invalid data: table ' . $table
            . ' cannot store some of its characters' . $reason . '.';
    }

    /** The table the statement writes, or null when it is not a recognisable write. */
    public static function writtenTableOf(string $sql): ?string {
        $query = ltrim(rtrim($sql, ';/-#'), "\r\n\t (");
        $query = (string)preg_replace('/\((?!\s*select)[^(]*?\)/is', '()', $query);
        if (preg_match(self::WRITTEN_TABLE, $query, $maybe) !== 1) {
            return null;
        }
        return str_replace('`', '', $maybe[1]);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_StatementTextCharsetCheck::class);
}
