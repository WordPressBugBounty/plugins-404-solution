<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Admin view query construction for the redirect/captured lists.
 *
 * Builds the SQL for the admin redirect/captured lists: high-impact captured
 * count, optimized count, and the single-table read/count
 * against wp_abj404_redirects (Denorm Step 3b). The staged view_done read path
 * that used to live here was removed when the denorm chain dropped the
 * wp_abj404_view_done table (Step 3e-D / i467); admin reads now serve straight
 * off the redirects row. This class also runs the explicit regex lookup and
 * exposes the manual candidate page used by the bulk reader.
 *
 * The single-table read and count are SqlFragments: the search text and the
 * post-type slugs it matches are BOUND (`%s` placeholders plus params), never
 * spliced into the SQL text, because the query executor rewrites `{wp_...}` tokens
 * across the whole statement before it binds `query_params`.
 *
 * @phpstan-import-type SqlFragment from ABJ404_Solution_DatabaseQueryBuilderInterface
 */
class ABJ404_Solution_ViewQueryBuilder {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_ViewQueryPolicy */
    private $policy;

    /** @var ABJ404_Solution_ViewSortResolver */
    private $sortResolver;

    /** @var ABJ404_Solution_RedirectsLiveColumnSet|null */
    private $redirectColumns;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     */
    public function __construct(ABJ404_Solution_DatabaseCore $dbCore) {
        $this->dbCore = $dbCore;
        $this->policy = new ABJ404_Solution_ViewQueryPolicy();
        $this->sortResolver = new ABJ404_Solution_ViewSortResolver($this->policy);
    }

    /** Build the bounded background aggregate or the interactive fallback query. */
    public function buildHighImpactCapturedCountQuery(bool $windowed = false): string {
        // Plain equality gives the optimizer an indexable requested_url probe;
        // the BINARY predicate keeps exact-match URL semantics.
        $logsHitsTable = $this->dbCore->doTableNameReplacements('{wp_abj404_logs_hits}');
        $canonicalRedirectUrl = "COALESCE(r.canonical_url, CONCAT('/', TRIM(BOTH '/' FROM r.url)))";
        $comparableRedirectUrl = $this->dbCore->collationHelper()->coerceExpressionToColumnCollation(
            $canonicalRedirectUrl,
            array('table' => $logsHitsTable, 'column' => 'requested_url')
        );
        $match = 'h.requested_url = ' . $comparableRedirectUrl
            . " AND BINARY h.requested_url = BINARY\n " . $canonicalRedirectUrl;
        $eligible = 'r.status = ' . ABJ404_STATUS_CAPTURED . ' AND r.disabled = 0 AND h.logshits >= 3';
        if ($windowed) {
            // Count joined hits as before, and count distinct source IDs for the cursor.
            // allow-unbounded-select: the next fragment limits the source to the current primary-key window.
            $query = 'SELECT COUNT(h.requested_url) AS cnt, COUNT(DISTINCT r.id) AS window_rows, MAX(r.id) AS window_last_id'
                . ' FROM (SELECT id, status, disabled, url, canonical_url FROM {wp_abj404_redirects} FORCE INDEX (PRIMARY)'
                . ' WHERE id > %d ORDER BY id LIMIT %d) r'
                . ' LEFT JOIN {wp_abj404_logs_hits} h ON ' . $match . ' AND ' . $eligible;
        } else {
            // allow-unbounded-select: COUNT(*) aggregate; returns a single row
            $query = 'SELECT COUNT(*) AS cnt FROM {wp_abj404_redirects} r'
                . ' INNER JOIN {wp_abj404_logs_hits} h ON ' . $match . ' WHERE ' . $eligible;
        }
        return $this->dbCore->doTableNameReplacements($query);
    }

    /**
     * @param int|null $limit
     * @return array<int, array<string, mixed>>
     */
    public function queryRegexRedirects(?int $limit = null) {
        return $this->queryRegexRedirectsPage(array(
            'after_id' => 0,
            'limit' => $limit,
        ));
    }

    /**
     * Read one ascending-id page of active regex redirects.
     *
     * @param array{after_id: int, limit: int|null, literal_prefix?: string|null} $page
     * @return array<int, array<string, mixed>>
     */
    public function queryRegexRedirectsPage(array $page): array {
        $statement = ABJ404_Solution_RegexRedirectQueries::buildExplicitRegexPage($page, $this->liveRedirectColumns());
        $results = $this->dbCore->queryAndGetResults($statement['sql'], $statement['options']);
        $rows = $this->normalizeReadResult($results, 'regex redirect lookup', true);
        /** @var array<int, array<string, mixed>> $rows */
        return $rows;
    }

    /**
     * Build one subject-independent page of legacy MANUAL regex candidates.
     * @param array{after_id: int, limit: int} $page
     */
    public function buildManualRegexPage(array $page): string {
        return ABJ404_Solution_RegexRedirectQueries::buildManualRegexPage($page, $this->liveRedirectColumns());
    }

    private function liveRedirectColumns(): ABJ404_Solution_RedirectsLiveColumnSet {
        $this->redirectColumns ??= new ABJ404_Solution_RedirectsLiveColumnSet(array(
            'tableMetadata' => $this->dbCore->tableNameResolver(), 'logger' => ABJ404_Solution_ServiceLocator::get('logging'),
        ));
        return $this->redirectColumns;
    }

    /**
     * @param string $sub
     * @param array<string, mixed> $tableOptions
     * @return string
     */
    public function getOptimizedRedirectsForViewCountQuery(string $sub, array $tableOptions): string {
        $statusTypes = $this->policy->resolveStatusTypeList($sub, $tableOptions);
        $trashValue = $this->policy->resolveTrashValue($tableOptions);
        $scoreRangeClause = $this->policy->buildScoreRangeClause($tableOptions, 'wp_abj404_redirects.'); // allow-prefix-literal: SQL alias bound by FROM clause

        $query = "SELECT COUNT(*) AS count\n"
            . "FROM {wp_abj404_redirects} wp_abj404_redirects\n" // allow-prefix-literal: second token is the SQL alias name, not a table reference
            . "WHERE 1 and status IN (" . $statusTypes . ") AND disabled = " . intval($trashValue) . "\n"
            . $scoreRangeClause;

        return $this->dbCore->doTableNameReplacements($query);
    }

    /**
     * Execute the single-table redirects read for one page (Denorm Step 3b).
     *
     * Serves rows straight off wp_abj404_redirects, where every sortable column
     * (url, status, type, code, timestamp, score, logshits, last_used,
     * dest_for_view) is a real column -> a single-table filesort over at most one
     * page of rows, no temp-table materialize, no join. The four derived columns
     * are refreshed live per visible row by RedirectsViewLiveResolver after this
     * read; this method only fetches the ordered/filtered page.
     *
     * @param string $sub
     * @param array<string, mixed> $tableOptions
     * @param bool $derivedPresent Whether the four denorm columns exist on the
     *   redirects table (schema-drift tolerance: false selects base columns only
     *   and the live resolver fills the derived values).
     * @return array<int, array<string, mixed>>
     * @throws ABJ404_Solution_ViewQueryFailureException When the database adapter reports a failed read.
     */
    public function readRedirectsSingleTable(string $sub, array $tableOptions, bool $derivedPresent = true): array {
        $query = $this->buildRedirectsSingleTableReadQuery($sub, $tableOptions, $derivedPresent);
        if (!empty($tableOptions['_abj404_allow_degraded_read'])) {
            $fallbackOptions = array_replace($tableOptions, array(
                'paged' => 1, 'perpage' => min(ABJ404_Solution_AdminTableReadRepository::PAGE_LIMIT,
                    ABJ404_Solution_ExactInteger::readOr($tableOptions['perpage'] ?? null, 1, 25)),
                'orderby' => 'id', 'order' => 'DESC', '_abj404_bounded_first_page' => true,
            ));
            return ABJ404_Solution_ServiceLocator::get('admin_table_reader')->read(array(
                'statement' => $query,
                'fallback' => $this->buildRedirectsSingleTableReadQuery($sub, $fallbackOptions, $derivedPresent),
                'subpage' => $sub, 'tableOptions' => $tableOptions,
                'sortPending' => $this->sortResolver->wideColumnSortPendingBackfill($tableOptions),
                // The same WHERE the pagination counts: few matches keep an unordered plan exact.
                'matchCount' => $this->buildRedirectsSingleTableCountQuery($sub, $tableOptions, $derivedPresent),
            ));
        }
        $result = $this->dbCore->queryAndGetResults(
            $query['sql'],
            array_merge($this->resolveReadTimeoutOptions($tableOptions), array('query_params' => $query['params']))
        );
        $rows = $this->normalizeReadResult($result, 'redirect row query');
        /** @var array<int, array<string, mixed>> $rows */
        return $rows;
    }

    /**
     * Build the queryAndGetResults options for the single-table read/count from
     * the optional per-request timeout, with a level-9-safe numeric guard.
     *
     * @param array<string, mixed> $tableOptions
     * @return array{timeout?:ABJ404_Solution_StatementTimeout}
     */
    private function resolveReadTimeoutOptions(array $tableOptions): array {
        $raw = $tableOptions['_abj404_query_timeout'] ?? null;
        if (!is_numeric($raw)) {
            return array();
        }
        $timeout = (int)$raw;
        return $timeout > 0 ? array('timeout' => ABJ404_Solution_StatementTimeout::interactiveRead(
            $timeout, 'The calling view preserves its current rows or marks the read incomplete')) : array();
    }

    /**
     * Execute the single-table filtered count against wp_abj404_redirects.
     *
     * @param string $sub
     * @param array<string, mixed> $tableOptions
     * @param bool $derivedPresent
     * @return int
     * @throws ABJ404_Solution_ViewQueryFailureException When the aggregate is unavailable or malformed.
     */
    public function countRedirectsSingleTable(string $sub, array $tableOptions, bool $derivedPresent = true): int {
        $query = $this->buildRedirectsSingleTableCountQuery($sub, $tableOptions, $derivedPresent);
        if (!empty($tableOptions['_abj404_allow_degraded_read'])) {
            return ABJ404_Solution_ServiceLocator::get('admin_table_reader')->count(array(
                'statement' => $query, 'subpage' => $sub, 'tableOptions' => $tableOptions,
                'operation' => 'getRedirectsForViewCount',
            ));
        }
        $result = $this->dbCore->queryAndGetResults(
            $query['sql'],
            array_merge($this->resolveReadTimeoutOptions($tableOptions), array('query_params' => $query['params']))
        );
        $rows = $this->normalizeReadResult($result, 'filtered redirect count query');
        if (empty($rows) || !is_array($rows[0])) {
            throw new ABJ404_Solution_ViewQueryFailureException(
                'Filtered redirect count query returned no aggregate row.'
            );
        }
        $raw = $rows[0]['cnt'] ?? reset($rows[0]);
        if (!is_numeric($raw)) {
            throw new ABJ404_Solution_ViewQueryFailureException(
                'Filtered redirect count query returned a nonnumeric aggregate.'
            );
        }
        return intval($raw);
    }

    /**
     * Keep failed or malformed read envelopes from becoming an empty result.
     * Empty rows are valid only after the executor has explicitly reported a
     * successful query; callers then decide whether an empty page/count is
     * meaningful for their operation.
     *
     * @param mixed $result
     * @param string $operation
     * @return array<int, mixed>
     * @param bool $includeDiagnostics Preserve the regex reader's structured
     *   operation marker; single-table callers let their coordinator collect
     *   the full view diagnostics envelope.
     * @throws ABJ404_Solution_ViewQueryFailureException
     */
    private function normalizeReadResult($result, string $operation, bool $includeDiagnostics = false): array {
        // The validator owns what makes a read envelope trustworthy; this
        // method owns only how a refusal is delivered here: a typed exception.
        $confirmed = ABJ404_Solution_DatabaseReadResultValidator::confirm($result, ucfirst($operation));
        if ($confirmed['last_error'] !== '') {
            // Keep the existing machine-readable operation slug stable for
            // callers/log consumers while allowing human-readable failure text.
            $exception = new ABJ404_Solution_ViewQueryFailureException(
                $confirmed['last_error'],
                $includeDiagnostics ? array('operation' => str_replace(' ', '_', $operation)) : array()
            );
            throw $exception;
        }
        return $confirmed['rows'];
    }

    /**
     * @param string $sub
     * @param array<string, mixed> $tableOptions
     * @param bool $derivedPresent
     * @return SqlFragment The statement text and the values to bind, in placeholder order.
     */
    public function buildRedirectsSingleTableReadQuery(string $sub, array $tableOptions, bool $derivedPresent = true): array {
        $effectiveSort = $this->sortResolver->resolveEffectiveSort($tableOptions, $derivedPresent);
        $orderBy = $effectiveSort['orderby'];
        $order = $effectiveSort['order'];

        $rawPaged = $tableOptions['paged'] ?? 1;
        $paged = max(1, is_scalar($rawPaged) ? intval($rawPaged) : 1);
        $rawPerpage = $tableOptions['perpage'] ?? ABJ404_OPTION_DEFAULT_PERPAGE;
        $perpage = max(1, is_scalar($rawPerpage) ? intval($rawPerpage) : (int)ABJ404_OPTION_DEFAULT_PERPAGE);
        $limitStart = ($paged - 1) * $perpage;

        // The derived columns are projected only when they exist, purely so the
        // live resolver can dedupe its write-back against the stored values; the
        // rendered values come from the live resolution either way. On a
        // schema-drifted table without them, the base-column projection still
        // renders a complete page.
        $derivedProjection = $derivedPresent
            ? ",\n       dest_for_view, published_status, logshits, last_used" : "";

        // Tie-break on the PK id in the sort direction (not on url): url is
        // varchar(2048) and only prefix-indexable, so an `ORDER BY <col>, url`
        // can never be index-ordered and always filesorts. With `id <dir>` a
        // single ascending composite index (disabled, <col>, id) serves both
        // ASC and DESC scans, so the Hits / Last Used sorts stop after one page
        // instead of sorting the whole active-redirect set. See
        // RedirectsDerivedSortExplainPlanTest. id is unique, so the ordering is
        // still fully deterministic for pagination.
        // The Status sort is the exception: its ties break on `timestamp, id`
        // (see ViewSortResolver::tieBreak()), so the id never rides on an index's implicit
        // primary-key suffix.
        $where = $this->singleTableWhere($sub, $tableOptions, $derivedPresent);
        // LIMIT inside the derived table prevents optimizer merging: even a
        // non-sargable search can examine only this many primary-key candidates.
        $bounded = !empty($tableOptions['_abj404_bounded_first_page']);
        $source = $bounded
            ? $this->boundedRedirectsSource($sub, $tableOptions)
            : '{wp_abj404_redirects}';
        return array(
            'sql' => 'SELECT ' . ($bounded ? '/* abj404 bounded admin page */ ' : '')
                . "id, url, status, type, final_dest, code, timestamp, engine, score"
                . $derivedProjection . "\n"
                . 'FROM ' . $source . "\n"
                . $where['sql']
                . "ORDER BY " . $orderBy . " " . $order . ", " . $this->sortResolver->tieBreak($orderBy, $order) . "\n"
                . "LIMIT " . $limitStart . ", " . $perpage,
            'params' => $where['params'],
        );
    }

    /**
     * @param string $sub
     * @param array<string, mixed> $tableOptions
     * @param bool $derivedPresent
     * @return SqlFragment The statement text and the values to bind, in placeholder order.
     */
    public function buildRedirectsSingleTableCountQuery(string $sub, array $tableOptions, bool $derivedPresent = true): array {
        $where = $this->singleTableWhere($sub, $tableOptions, $derivedPresent);
        return array(
            'sql' => "SELECT COUNT(*) AS cnt\n"
                . "FROM {wp_abj404_redirects}\n"
                . $where['sql'],
            'params' => $where['params'],
        );
    }

    /** @param array<string, mixed> $options A bounded candidate source, never a full-source filesort. */
    private function boundedRedirectsSource(string $sub, array $options): string {
        $index = $options['_abj404_bounded_status_index'] ?? '';
        if (!in_array($index, array('idx_status_disabled_timestamp_id', 'idx_status_disabled', 'status'), true)) {
            return '(SELECT * FROM {wp_abj404_redirects} FORCE INDEX (PRIMARY) ORDER BY id DESC LIMIT '
                . ABJ404_Solution_AdminTableReadRepository::CANDIDATE_LIMIT . ') recent_redirects';
        }
        $statuses = explode(',', $this->policy->resolveStatusTypeList($sub, $options));
        $limit = max(1, intdiv(ABJ404_Solution_AdminTableReadRepository::CANDIDATE_LIMIT, max(1, count($statuses))));
        $branches = array();
        foreach ($statuses as $status) {
            // allow-unbounded-select: every branch ends with " LIMIT $limit" (CANDIDATE_LIMIT split across the statuses); the LIMIT lands in a separate concatenated string than SELECT/FROM
            $branches[] = 'SELECT * FROM {wp_abj404_redirects} FORCE INDEX (`' . $index . '`) WHERE status = ' . (int)$status
                . ($index === 'status' ? '' : ' AND disabled = ' . $this->policy->resolveTrashValue($options))
                . ($index === 'idx_status_disabled_timestamp_id' ? ' ORDER BY timestamp DESC, id DESC' : '')
                . ' LIMIT ' . $limit;
        }
        $union = count($branches) === 1 ? $branches[0] : '(' . implode(') UNION ALL (', $branches) . ')';
        return '(' . $union . ') recent_redirects';
    }

    /**
     * @param string $sub
     * @param array<string, mixed> $tableOptions
     * @return string
     */
    public function resolveStatusTypeList(string $sub, array $tableOptions): string {
        return $this->policy->resolveStatusTypeList($sub, $tableOptions);
    }

    /**
     * @param array<string, mixed> $tableOptions
     * @return string
     */
    public function resolveOrderByColumn(array $tableOptions): string {
        return $this->policy->resolveOrderByColumn($tableOptions);
    }


    /**
     * The WHERE clause of the single-table redirects view.
     *
     * It lives here, assembled from the policy's public pieces, because ViewQueryPolicy shipped before this existed:
     * a request that began on 4.4.2 holds that release's policy and would be asked for a method it does not declare.
     * Delete with 4.4.3 update support, when ViewQueryPolicy::buildSingleTableWhere() can go too.
     *
     * @param string $sub
     * @param array<string, mixed> $tableOptions
     * @param bool $derivedPresent
     * @return SqlFragment
     */
    private function singleTableWhere(string $sub, array $tableOptions, bool $derivedPresent): array {
        $filterTextClause = $this->policy->buildFilterTextClause($sub, $tableOptions, true, $derivedPresent);
        return array(
            'sql' => "WHERE status IN (" . $this->policy->resolveStatusTypeList($sub, $tableOptions) . ")\n"
                . " AND disabled = " . intval($this->policy->resolveTrashValue($tableOptions)) . "\n"
                . " " . $this->policy->buildScoreRangeClause($tableOptions, '') . "\n"
                . " " . $filterTextClause['sql'] . "\n",
            'params' => $filterTextClause['params'],
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ViewQueryBuilder::class);
}
