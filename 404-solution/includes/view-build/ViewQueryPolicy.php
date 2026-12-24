<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../database/DatabaseCollationHelper.php';
require_once __DIR__ . '/../database/SqlFragmentTemplate.php';

/**
 * Query policy for admin redirect and captured-url table reads.
 *
 * Owns safe status-filter resolution, score-range fragments, text-search
 * fragments, order-by allowlists, collation selection, and view-build labels.
 *
 * The text-search clause is a SqlFragment: the visitor's search text and the
 * post-type slugs it matches are BOUND (`%s` placeholders plus params), never
 * spliced into the SQL text. The query executor rewrites `{wp_...}` tokens across
 * the whole statement and only then binds `query_params`, so a value placed in the
 * text would be rewritten along with the template.
 *
 * @phpstan-import-type SqlFragment from ABJ404_Solution_DatabaseQueryBuilderInterface
 */
class ABJ404_Solution_ViewQueryPolicy {

    /**
     * @param array<string, mixed> $tableOptions
     * @param string $columnPrefix
     * @return string
     */
    public function buildScoreRangeClause(array $tableOptions, string $columnPrefix): string {
        $rawScoreRange = $tableOptions['score_range'] ?? 'all';
        $scoreRange = is_string($rawScoreRange) ? $rawScoreRange : 'all';
        $col = $columnPrefix . 'score';
        $high = (int) ABJ404_Solution_ScoreThresholds::HIGH;
        $medium = (int) ABJ404_Solution_ScoreThresholds::MEDIUM;
        switch ($scoreRange) {
            case ABJ404_Solution_ScoreThresholds::RANGE_HIGH:
                return 'AND ' . $col . ' >= ' . $high;
            case ABJ404_Solution_ScoreThresholds::RANGE_MEDIUM:
                return 'AND ' . $col . ' >= ' . $medium . ' AND ' . $col . ' < ' . $high;
            case ABJ404_Solution_ScoreThresholds::RANGE_LOW:
                return 'AND ' . $col . ' IS NOT NULL AND ' . $col . ' < ' . $medium;
            case ABJ404_Solution_ScoreThresholds::MANUAL:
                return 'AND ' . $col . ' IS NULL';
            default:
                return '';
        }
    }

    /**
     * @param string $sub
     * @param array<string, mixed> $tableOptions
     * @return string
     */
    public function resolveStatusTypeList(string $sub, array $tableOptions): string {
        global $abj404_redirect_types, $abj404_captured_types;
        $filter = $tableOptions['filter'] ?? 0;

        if ($filter == 0 || $filter == ABJ404_TRASH_FILTER) {
            if ($sub === 'abj404_redirects') {
                return $this->statusArrayToList(is_array($abj404_redirect_types) ? $abj404_redirect_types : array());
            }
            if ($sub === 'abj404_captured') {
                return $this->statusArrayToList(is_array($abj404_captured_types) ? $abj404_captured_types : array());
            }
            return '0';
        }
        if ($filter == ABJ404_STATUS_MANUAL) {
            return implode(', ', array(ABJ404_STATUS_MANUAL, ABJ404_STATUS_REGEX));
        }
        if ($filter == ABJ404_HANDLED_FILTER) {
            return implode(', ', array(ABJ404_STATUS_IGNORED, ABJ404_STATUS_LATER));
        }

        return $this->singleStatusFilter($filter);
    }

    /**
     * @param mixed $filter
     * @return string
     */
    private function singleStatusFilter($filter): string {
        if (!is_scalar($filter)) {
            return '0';
        }
        $raw = trim((string)$filter);
        if (!preg_match('/^\d+$/', $raw)) {
            return '0';
        }
        return (string)intval($raw);
    }

    /**
     * @param array<int, mixed> $types
     * @return string
     */
    private function statusArrayToList(array $types): string {
        $clean = array();
        foreach ($types as $type) {
            if (is_scalar($type)) {
                $clean[] = intval($type);
            }
        }
        return count($clean) > 0 ? implode(', ', $clean) : '0';
    }

    /** @param array<string, mixed> $tableOptions @return int */
    public function resolveTrashValue(array $tableOptions): int {
        return ($tableOptions['filter'] ?? 0) == ABJ404_TRASH_FILTER ? 1 : 0;
    }

    /**
     * @param array<string, mixed> $tableOptions
     * @return string
     */
    public function resolveOrderByColumn(array $tableOptions): string {
        $rawOrderBy = $tableOptions['orderby'] ?? '';
        $orderBy = strtolower(is_string($rawOrderBy) ? $rawOrderBy : '');
        $allowed = array('url', 'status', 'type', 'code', 'score', 'timestamp',
            'logshits', 'last_used', 'final_dest', 'dest', 'id');
        if ($orderBy === 'dest' || $orderBy === 'final_dest') {
            return "CASE WHEN dest_for_view IS NULL OR dest_for_view = '' THEN 1 ELSE 0 END ASC, dest_for_view";
        }
        if (!in_array($orderBy, $allowed, true)) {
            return 'url';
        }
        return $orderBy;
    }

    /**
     * @param array<string, mixed> $tableOptions
     * @return string
     */
    public function resolveOrderDirection(array $tableOptions): string {
        $rawOrderVal = $tableOptions['order'] ?? '';
        $rawOrderValStr = is_string($rawOrderVal) ? $rawOrderVal : '';
        $order = strtoupper((string)preg_replace('/[^a-zA-Z]/', '', trim($rawOrderValStr)));
        return $order === 'DESC' ? 'DESC' : 'ASC';
    }

    /**
     * @param string $sub
     * @param array<string, mixed> $tableOptions
     * @param bool $singleTable When true, the post-type label predicate resolves
     *   the matching destination posts via a {wp_posts} subquery on final_dest
     *   rather than a wp_post_type column reference, because the single-table
     *   redirects read (Denorm Step 3b) has no denormalized wp_post_type column.
     * @param bool $destColumnAvailable When false, the destination-title match
     *   drops the dest_for_view column from the search expression (schema-drift
     *   tolerance: an old redirects table may lack it). The search then matches
     *   url/code/labels only.
     * @return SqlFragment An `AND ...` clause, or an empty fragment when there is no
     *   search text. Its params are in placeholder order: post-type slugs first, the
     *   search needle last.
     */
    public function buildFilterTextClause(string $sub, array $tableOptions, bool $singleTable = false, bool $destColumnAvailable = true): array {
        $rawFilterText = $tableOptions['filterText'] ?? '';
        $rawFilterText = is_string($rawFilterText) ? $rawFilterText : '';
        if ($rawFilterText === '') {
            return ABJ404_Solution_SqlFragmentTemplate::none();
        }

        $filterText = $this->sanitizeFilterText($rawFilterText);
        $comparison = $this->resolveComparisonPair($tableOptions);
        $needleSql = $this->normalizedSearchExpression('%s', $comparison);
        $needleParams = array('%' . $filterText . '%');
        if ($sub === 'abj404_redirects') {
            $predicates = $this->labelPredicatesForFilterText($filterText, $singleTable);
            $searchConcat = $destColumnAvailable
                ? "CONCAT(url, '////', dest_for_view, '////', code)"
                : "CONCAT(url, '////', code)";
            $predicates[] = array(
                'sql' => $this->normalizedSearchExpression($searchConcat, $comparison) . " LIKE " . $needleSql,
                'params' => $needleParams,
            );
            return ABJ404_Solution_SqlFragmentTemplate::fill(
                'AND ({predicates})',
                array('predicates' => ABJ404_Solution_SqlFragmentTemplate::join(' OR ', $predicates))
            );
        }
        if ($sub === 'abj404_captured') {
            return array(
                'sql' => "AND " . $this->normalizedSearchExpression('url', $comparison) . " LIKE " . $needleSql,
                'params' => $needleParams,
            );
        }
        return array('sql' => 'AND 0 = 1', 'params' => array());
    }

    /**
     * @param string $sqlExpression
     * @param array{charset: string, collation: string} $comparison
     * @return string
     */
    private function normalizedSearchExpression(string $sqlExpression, array $comparison): string {
        return "REPLACE(LOWER(CONVERT(" . $sqlExpression . " USING " . $comparison['charset']
            . ") COLLATE " . $comparison['collation'] . "), ' ', '')";
    }

    /**
     * Preserve literal URL search text while escaping SQL LIKE controls. The
     * result is a LIKE operand, NOT SQL text: it is not quote-escaped, because
     * it is bound as a query parameter (quoting is the binder's job, and a
     * second quote-escape here would be applied on top of it).
     *
     * @param string $rawFilterText
     * @return string
     */
    public function sanitizeFilterText(string $rawFilterText): string {
        global $wpdb;
        $sanitized = $rawFilterText;
        if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'esc_like')) {
            /** @var wpdb $wpdb */
            $sanitized = $wpdb->esc_like($sanitized);
        } else {
            $sanitized = addcslashes($sanitized, '_%\\');
        }
        return $sanitized;
    }

    /**
     * @param array<string, mixed> $tableOptions
     * @return string
     */
    public function resolveCollation(array $tableOptions): string {
        return $this->resolveComparisonPair($tableOptions)['collation'];
    }

    /**
     * @param array<string, mixed> $tableOptions
     * @return array{charset: string, collation: string}
     */
    private function resolveComparisonPair(array $tableOptions): array {
        global $wpdb;
        $rawCollate = '';
        if (array_key_exists('forceCollate', $tableOptions) && !empty($tableOptions['forceCollate'])) {
            $rawForceCollateVal = $tableOptions['forceCollate'];
            $rawCollate = is_string($rawForceCollateVal) ? $rawForceCollateVal : '';
        }
        if ($rawCollate === '' && isset($wpdb) && isset($wpdb->collate) && is_scalar($wpdb->collate)) {
            $rawCollate = (string)$wpdb->collate;
        }

        return ABJ404_Solution_DatabaseComparisonCollation::comparisonPair($rawCollate);
    }

    /**
     * @param string $filterText
     * @param bool $singleTable
     * @return array<int, SqlFragment>
     */
    private function labelPredicatesForFilterText(string $filterText, bool $singleTable = false): array {
        $normalized = $this->normalizeSearchLabel($filterText);
        if ($normalized === '') {
            return array();
        }

        $statusMatches = $this->matchingLabelCodes($normalized, $this->statusSearchLabels());
        $typeMatches = $this->matchingLabelCodes($normalized, $this->typeSearchLabels());
        $predicates = array();
        if (count($statusMatches) > 0) {
            $predicates[] = array('sql' => 'status IN (' . implode(', ', $statusMatches) . ')', 'params' => array());
        }
        if (count($typeMatches) > 0) {
            $predicates[] = array('sql' => 'type IN (' . implode(', ', $typeMatches) . ')', 'params' => array());
        }
        $predicates = array_merge($predicates, $this->postTypeLabelPredicates($normalized, $singleTable));
        return $predicates;
    }

    /**
     * @param array<int, array<int, string>> $labelsByCode
     * @return array<int, int>
     */
    private function matchingLabelCodes(string $normalized, array $labelsByCode): array {
        $matches = array();
        foreach ($labelsByCode as $code => $labels) {
            foreach ($labels as $label) {
                if ($this->normalizeSearchLabel($label) === $normalized) {
                    $matches[] = (int)$code;
                    break;
                }
            }
        }
        return $matches;
    }

    /** @return array<int, array<int, string>> */
    private function statusSearchLabels(): array {
        return array(
            ABJ404_STATUS_MANUAL => array(__('Manual', '404-solution')),
            ABJ404_STATUS_AUTO => array(__('Auto', '404-solution'), __('Automatic', '404-solution')),
            ABJ404_STATUS_REGEX => array(__('Regex', '404-solution')),
        );
    }

    /** @return array<int, array<int, string>> */
    private function typeSearchLabels(): array {
        return array(
            ABJ404_TYPE_EXTERNAL => array(__('External', '404-solution')),
            ABJ404_TYPE_CAT => array(__('Category', '404-solution')),
            ABJ404_TYPE_TAG => array(__('Tag', '404-solution')),
            ABJ404_TYPE_HOME => array(__('Home', '404-solution')),
            ABJ404_TYPE_404_DISPLAYED => array(__('(404 page)', '404-solution')),
        );
    }

    /**
     * @param string $normalized
     * @param bool $singleTable When true, match the destination post type via a
     *   {wp_posts} subquery on final_dest instead of the denormalized
     *   wp_post_type column (which the single-table redirects read lacks).
     * @return array<int, SqlFragment> Slugs are bound (`%s`), never spliced.
     */
    private function postTypeLabelPredicates(string $normalized, bool $singleTable = false): array {
        $matchingSlugs = $this->matchingPostTypeSlugs($normalized);
        if (count($matchingSlugs) === 0) {
            return array();
        }

        $safeSlugs = array();
        foreach ($matchingSlugs as $slug) {
            // Post-type slugs are validated by register_post_type() to be
            // lowercase ASCII word/dash characters. Strip anything outside
            // that whitelist defensively so a misregistered (or
            // scanner-injected) slug with invalid UTF-8 cannot reach SQL.
            $safeSlug = preg_replace('/[^a-zA-Z0-9_-]/', '', $slug);
            if ($safeSlug === null || $safeSlug === '') {
                continue;
            }
            $safeSlugs[] = $safeSlug;
        }
        if (count($safeSlugs) === 0) {
            return array();
        }
        $slugList = ABJ404_Solution_SqlFragmentTemplate::inList($safeSlugs);
        if ($singleTable) {
            // No wp_post_type column on wp_abj404_redirects: resolve the matching
            // destination posts by id. final_dest holds the numeric post id as a
            // string for POST-typed rows. The subquery only appears for a (rare)
            // post-type-label search, so it never affects the no-filter
            // single-table EXPLAIN plan asserted by the scale test.
            // allow-unbounded-select: wp_posts SELECT is a subquery consumed DB-side inside a final_dest IN (...) predicate; never read into PHP
            return array(array(
                'sql' => '(type = ' . (int)ABJ404_TYPE_POST
                    . ' AND final_dest IN (SELECT ID FROM {wp_posts} WHERE post_type IN ('
                    . $slugList['sql'] . ')))',
                'params' => $slugList['params'],
            ));
        }
        return array(array(
            'sql' => '(type = ' . (int)ABJ404_TYPE_POST . ' AND wp_post_type IN (' . $slugList['sql'] . '))',
            'params' => $slugList['params'],
        ));
    }

    /** @return array<int, string> */
    private function matchingPostTypeSlugs(string $normalized): array {
        $postTypes = $this->currentPostTypeSearchLabels();
        $matchingSlugs = array();
        foreach ($postTypes as $slug => $labels) {
            foreach ($labels as $label) {
                if ($this->normalizeSearchLabel($label) === $normalized) {
                    $matchingSlugs[] = (string)$slug;
                    break;
                }
            }
        }
        return array_values(array_unique($matchingSlugs));
    }

    /** @return array<string, array<int, string>> */
    private function currentPostTypeSearchLabels(): array {
        $labelsBySlug = array(
            'post' => array(__('Post', '404-solution'), 'Post'),
            'page' => array(__('Page', '404-solution'), 'Page'),
        );
        if (!function_exists('get_post_types')) {
            return $labelsBySlug;
        }

        $postTypes = get_post_types(array(), 'objects');
        if (!is_array($postTypes)) {
            return $labelsBySlug;
        }
        foreach ($postTypes as $slug => $postType) {
            $slugString = (string)$slug;
            if ($slugString === '' && is_object($postType) && property_exists($postType, 'name')
                && is_scalar($postType->name)) {
                $slugString = (string)$postType->name;
            }
            if ($slugString === '') {
                continue;
            }
            $labels = array(ucfirst(strtolower($slugString)));
            if (is_object($postType) && property_exists($postType, 'labels') && is_object($postType->labels)
                && property_exists($postType->labels, 'singular_name') && is_scalar($postType->labels->singular_name)) {
                $singular = trim((string)$postType->labels->singular_name);
                if ($singular !== '') {
                    $labels[] = $singular;
                }
            }
            $labelsBySlug[$slugString] = array_values(array_unique(array_merge(
                $labelsBySlug[$slugString] ?? array(),
                $labels
            )));
        }
        return $labelsBySlug;
    }

    private function normalizeSearchLabel(string $label): string {
        $clean = str_replace(array('*', '/', '$'), '', $label);
        return strtolower(str_replace(' ', '', trim($clean)));
    }

    /**
     * The shared WHERE body for the single-table read and count: status filter,
     * trash (disabled) filter, score range, and the dest_for_view-aware
     * filterText search. Identical between read and count so a filtered count
     * always equals the unpaginated row set (i457 invariant). The filterText
     * destination-title match drops to url/label matching when the dest_for_view
     * column is absent (schema-drift tolerance).
     *
     * Only a 4.4.3 caller asks here; ViewQueryBuilder assembles this itself. Delete with 4.4.3 update support.
     *
     * @param string $sub
     * @param array<string, mixed> $tableOptions
     * @param bool $derivedPresent
     * @return SqlFragment
     */
    public function buildSingleTableWhere(string $sub, array $tableOptions, bool $derivedPresent = true): array {
        $statusTypes = $this->resolveStatusTypeList($sub, $tableOptions);
        $trashClause = 'AND disabled = ' . intval($this->resolveTrashValue($tableOptions));
        $scoreRangeClause = $this->buildScoreRangeClause($tableOptions, '');
        $filterTextClause = $this->buildFilterTextClause($sub, $tableOptions, true, $derivedPresent);

        return array(
            'sql' => "WHERE status IN (" . $statusTypes . ")\n"
                . " " . $trashClause . "\n"
                . " " . $scoreRangeClause . "\n"
                . " " . $filterTextClause['sql'] . "\n",
            'params' => $filterTextClause['params'],
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ViewQueryPolicy::class);
}
