<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The one definition of "this redirect is inside its Active From / Active Until
 * window right now", as SQL.
 *
 * `start_ts` and `end_ts` are UTC epochs written by the schedule form (see
 * ABJ404_Solution_RedirectScheduleTimezone). NULL means unbounded on that side,
 * the start is inclusive and the end is exclusive, and "now" is the database
 * clock (`UNIX_TIMESTAMP()`), the same clock for every reader.
 *
 * Every query that selects redirect rows to SERVE a visitor uses this predicate:
 * the exact-path lookup (`sql/getPermalinkFromURLExactMatch.sql` and
 * `sql/getPermalinkFromURL.sql` carry the same text, which
 * RedirectActivationWindowTest holds equal to {@see sqlPredicate()} with the
 * `r.` qualifier) and the regex-rule reads in ViewQueryBuilder. A new reader of
 * rows that are about to be served takes this predicate instead of writing its
 * own, so a rule that is outside its window cannot be served by one path while
 * another path correctly ignores it.
 *
 * The two columns were added after the first release. A table that never
 * finished its upgrade lacks them, and naming a missing column fails the whole
 * statement, so a reader asks {@see isAvailable()} first and omits the predicate
 * when the live table cannot evaluate it (schema-drift tolerance: serving a rule
 * that has no schedule yet is correct, losing every redirect to an SQL error is not).
 */
final class ABJ404_Solution_RedirectActivationWindow {

    /**
     * @param string $columnPrefix Text placed before each column name, e.g. 'r.' or
     *        '{wp_abj404_redirects}.'; empty for a single-table query.
     * @return string A boolean SQL expression, safe to AND into a WHERE clause.
     */
    public static function sqlPredicate(string $columnPrefix = ''): string {
        return '(' . $columnPrefix . 'start_ts IS NULL OR ' . $columnPrefix . 'start_ts <= UNIX_TIMESTAMP())'
            . ' AND (' . $columnPrefix . 'end_ts IS NULL OR ' . $columnPrefix . 'end_ts > UNIX_TIMESTAMP())';
    }

    /**
     * @param ABJ404_Solution_RedirectsLiveColumnSet $columns The live redirects table's columns.
     * @return bool True only when the live table positively reports both window columns.
     */
    public static function isAvailable(ABJ404_Solution_RedirectsLiveColumnSet $columns): bool {
        return $columns->has('start_ts') && $columns->has('end_ts');
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectActivationWindow::class);
}
