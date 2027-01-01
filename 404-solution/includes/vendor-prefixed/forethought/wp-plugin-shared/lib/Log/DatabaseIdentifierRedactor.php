<?php
/** Masking of this site's own database name and table prefix in log text. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

/**
 * Replaces the live database name and table prefix with the placeholders `dbname` and `wp_`.
 *
 * The values come from the global $wpdb, or the DB_NAME constant before $wpdb exists. PiiRedactor runs
 * this pass after the absolute-path pass.
 */
final class DatabaseIdentifierRedactor {

    /**
     * Replace the database name and table prefix wherever they appear as identifiers.
     *
     * Both lookbehinds exclude a preceding '/' (in addition to identifier
     * characters) so a DB name or table prefix that happens to also be a
     * substring of a file path is not redacted -- e.g. this plugin's own
     * dev environment sets DB_NAME to '404-solution', identical to its
     * slug, so without the '/' exclusion "/plugins/404-solution/
     * 404-solution.php" was redacted to ".../dbname.php", destroying the
     * actual filename in stack traces and log lines.
     *
     * Each name is also matched in lower case, which is how a server that
     * folds table names reports it. Any other casing is left alone, so a
     * constant such as SIDDUR_CODE survives the prefix 'Siddur_'.
     */
    public static function redact(string $text): string {
        $dbname = self::actualDatabaseName();
        if ($dbname !== '' && strlen($dbname) >= 3 && $dbname !== 'dbname') {
            $text = RedactionError::checked(preg_replace(
                '/(?<![A-Za-z0-9_\/-])' . self::spellings($dbname) . '(?=[.`])/',
                'dbname',
                $text
            ));
        }

        $prefix = self::actualPrefix();
        if ($prefix !== '' && strlen($prefix) >= 3 && $prefix !== 'wp_') {
            $text = RedactionError::checked(preg_replace(
                '/(?<![A-Za-z0-9_\/-])' . self::spellings($prefix) . '(?=[A-Za-z])/',
                'wp_',
                $text
            ));
        }

        return $text;
    }

    /** A pattern for the name as configured and as a server that folds names reports it. */
    private static function spellings(string $name): string {
        return '(?:' . preg_quote($name, '/') . '|' . preg_quote(strtolower($name), '/') . ')';
    }

    /** @return string */
    private static function actualPrefix(): string {
        global $wpdb;
        if (isset($wpdb) && is_object($wpdb) && isset($wpdb->prefix) && is_string($wpdb->prefix)) {
            return $wpdb->prefix;
        }
        return '';
    }

    /** @return string */
    private static function actualDatabaseName(): string {
        global $wpdb;
        if (isset($wpdb) && is_object($wpdb) && isset($wpdb->dbname) && is_string($wpdb->dbname)) {
            return $wpdb->dbname;
        }
        if (defined('DB_NAME')) {
            $name = constant('DB_NAME');
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }
        return '';
    }
}
