<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * SQL for ascending-id pages of explicit and legacy manual regex candidates.
 *
 * The frontend reader and manual bulk reader use these statements through
 * ViewQueryBuilder. Live column metadata keeps the same reads available on
 * tables that have not finished upgrading.
 */
final class ABJ404_Solution_RegexRedirectQueries {

    private const REGEX_PREFIX_MATCH = "CAST(SUBSTRING_INDEX(`url`, '/', 2) AS BINARY) = CAST(%s AS BINARY)";

    // Keep every pattern fragment ASCII regardless of the connection collation or SQL escape mode.
    private const MANUAL_REGEX_PREDICATE = "`url` REGEXP CONCAT(_ascii'[*|^{}]|', CHAR(92 USING ascii), _ascii'[|', "
        . "CHAR(92 USING ascii), _ascii']|', CHAR(92 USING ascii), CHAR(92 USING ascii))";

    /**
     * Build the explicit regex candidate query and its executor options.
     *
     * @param array{after_id: int, limit: int|null, literal_prefix?: string|null} $page
     * @return array{sql: string, options: array{query_params?: list<string>}}
     */
    public static function buildExplicitRegexPage(array $page, ABJ404_Solution_RedirectsLiveColumnSet $redirectColumns): array {
        $afterId = max(0, (int)($page['after_id'] ?? 0));
        $limit = $page['limit'] ?? null;
        $literalPrefix = $page['literal_prefix'] ?? null;
        if ($literalPrefix !== null && $limit !== null && $redirectColumns->has('regex_scope')) {
            $fragment = self::buildExplicitRegexScopePage(
                array('after_id' => $afterId, 'limit' => $limit), $literalPrefix, $redirectColumns
            );
            $query = $fragment['sql'];
            $options = array('query_params' => $fragment['params']);
        } else {
            $query = self::buildCompleteRegexQuery($afterId, $limit, $literalPrefix, $redirectColumns);
            $options = $literalPrefix === null ? array() : array('query_params' => array($literalPrefix));
        }
        return array('sql' => $query, 'options' => $options);
    }

    /** Build the complete query, with the original URL predicate when the scope column is absent. */
    private static function buildCompleteRegexQuery(
        int $afterId, ?int $limit, ?string $literalPrefix, ABJ404_Solution_RedirectsLiveColumnSet $redirectColumns
    ): string {
        $query = "select {wp_abj404_redirects}.*, {wp_posts}.id as wp_post_id\n "
            . "from {wp_abj404_redirects}\n "
            . "  LEFT OUTER JOIN {wp_posts} \n "
            . "    on {wp_abj404_redirects}.final_dest = {wp_posts}.id \n "
            // final_dest is a post id only for a post redirect; a term id otherwise.
            . "    and {wp_abj404_redirects}.type = " . ABJ404_TYPE_POST . " \n "
            . "where status in (" . ABJ404_STATUS_REGEX . ") \n "
            . "     and disabled = 0\n"
            . "     and {wp_abj404_redirects}.id > " . $afterId
            . self::activationWindowClause('{wp_abj404_redirects}.', $redirectColumns);

        if ($literalPrefix !== null) {
            $query .= "\n     and " . self::legacyExplicitPrefixPredicate();
        }
        $query .= "\norder by {wp_abj404_redirects}.id ASC";
        if ($limit !== null) {
            $query .= "\nlimit " . max(1, intval($limit));
        }

        return $query;
    }

    private static function legacyExplicitPrefixPredicate(): string {
        // Only the exact ^/literal/(.*)$ shape has this mandatory prefix.
        // ASCII conversion makes all other segment characters fail the shape check.
        return "(LEFT(CAST(`url` AS BINARY), 2) <> '^/'"
            . " OR RIGHT(CAST(`url` AS BINARY), 6) <> '/(.*)$'"
            . " OR CHAR_LENGTH(`url`) <= 8"
            . " OR CONVERT(SUBSTRING(`url`, 3, CHAR_LENGTH(`url`) - 8) USING ascii) REGEXP '[^-A-Za-z0-9_]'"
            . " OR " . self::REGEX_PREFIX_MATCH . ")";
    }

    /**
     * @param array{after_id: int, limit: int} $page
     * @return array{sql:string,params:list<string>}
     */
    private static function buildExplicitRegexScopePage(
        array $page, string $literalPrefix, ABJ404_Solution_RedirectsLiveColumnSet $redirectColumns
    ): array {
        $predicates = array(
            'regex_scope IS NULL AND ' . self::legacyExplicitPrefixPredicate(),
            "regex_scope = ''",
            "regex_scope = '*'",
        );
        $params = array($literalPrefix);
        if ($literalPrefix !== '') {
            $keyWidth = ABJ404_Solution_RegexScopeKey::BYTES;
            $key = substr($literalPrefix, 0, $keyWidth);
            $params[] = $key;
            $prefixPredicate = 'regex_scope = %s';
            if (strlen($key) === $keyWidth) {
                // Both an exact-width key and a truncated key can share this bucket.
                $prefixPredicate .= ' AND ' . self::REGEX_PREFIX_MATCH;
                $params[] = $literalPrefix;
            }
            $predicates[] = $prefixPredicate;
        }
        $query = self::buildJoinedRegexPage(array(
            'status' => (int)ABJ404_STATUS_REGEX, 'after_id' => $page['after_id'],
            'limit' => $page['limit'], 'predicates' => $predicates,
        ), $redirectColumns);
        return array('sql' => $query, 'params' => $params);
    }

    /**
     * Build one subject-independent page of legacy MANUAL regex candidates.
     * @param array{after_id: int, limit: int} $page
     */
    public static function buildManualRegexPage(array $page, ABJ404_Solution_RedirectsLiveColumnSet $redirectColumns): string {
        $predicates = $redirectColumns->has('regex_scope')
            ? array('regex_scope IS NULL AND ' . self::MANUAL_REGEX_PREDICATE, "regex_scope >= '*'")
            : array(self::MANUAL_REGEX_PREDICATE);
        return self::buildJoinedRegexPage(array(
            'status' => (int)ABJ404_STATUS_MANUAL, 'predicates' => $predicates,
        ) + $page, $redirectColumns);
    }

    /**
     * Bound each disjoint branch in id order before merging the page and joining posts.
     * @param array{status:int,after_id:int,limit:int,predicates:non-empty-list<string>} $page
     */
    private static function buildJoinedRegexPage(array $page, ABJ404_Solution_RedirectsLiveColumnSet $redirectColumns): string {
        // allow-unbounded-select: every branch appends the same ordered per-page LIMIT before the union.
        $base = 'SELECT * FROM {wp_abj404_redirects} WHERE status = ' . $page['status']
            . ' AND disabled = 0 AND id > ' . max(0, $page['after_id'])
            . self::activationWindowClause('', $redirectColumns);
        $bound = ' ORDER BY id ASC LIMIT ' . max(1, $page['limit']);
        $branches = array();
        foreach ($page['predicates'] as $predicate) {
            $branches[] = $base . ' AND ' . $predicate . $bound;
        }
        $merged = count($branches) === 1 ? $branches[0] : '(' . implode(")\nUNION ALL\n(", $branches) . ')' . $bound;

        // allow-unbounded-select: the merged page is limited before joining the unique WordPress post ID.
        return 'SELECT regex_page.*, {wp_posts}.id AS wp_post_id FROM (' . $merged . ') AS regex_page'
            // final_dest is a post id only for a post redirect; a term id otherwise.
            . ' LEFT OUTER JOIN {wp_posts} ON regex_page.final_dest = {wp_posts}.id AND regex_page.type = '
            . ABJ404_TYPE_POST . ' ORDER BY regex_page.id ASC';
    }

    /**
     * Restrict a regex candidate read to rules inside their Active From / Active Until window,
     * through the same predicate the exact-path lookup applies. Empty when the live table lacks
     * the schedule columns (an upgrade that never finished): such a rule has no schedule to honor,
     * and naming a missing column would fail the read and lose every regex rule.
     *
     * @param string $columnPrefix Text before each column name ('' for a single-table read).
     * @return string An " AND ..." clause, or ''.
     */
    private static function activationWindowClause(
        string $columnPrefix, ABJ404_Solution_RedirectsLiveColumnSet $redirectColumns
    ): string {
        if (!ABJ404_Solution_RedirectActivationWindow::isAvailable($redirectColumns)) {
            return '';
        }
        return ' AND ' . ABJ404_Solution_RedirectActivationWindow::sqlPredicate($columnPrefix);
    }
}
