<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Performs normalized redirect row lookups against the redirects table. */
class ABJ404_Solution_RedirectLookupRepository {

    private const SCHEDULED_COLUMNS_STATUS_TRANSIENT = 'abj404_redirects_scheduled_cols_status';

    /** Rows of one query-order key held at a time. */
    private const QUERY_ORDER_PAGE_ROWS = 100;

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var array<int, string>|null Request-local schema snapshot. */
    private $columns = null;

    /** @var string|null Resolved site table for the request-local schema snapshot. */
    private $columnsTable = null;

    /** @var bool|null Whether this table's whole-column query-order index can serve a probe. */
    private $queryOrderIndex = null;

    /** @var string Error from the most recent schema read; never cache a failure. */
    private $columnsError = '';

    /** @var array<string, int> */
    private $lookupContext;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Functions $functions
     * @param array<string, int> $lookupContext
     */
    public function __construct(ABJ404_Solution_DatabaseCore $dbCore, $functions, array $lookupContext = array()) {
        $this->dbCore = $dbCore;
        $this->f = $functions;
        $excludedID = isset($lookupContext['excluded_redirect_id']) ? (int)$lookupContext['excluded_redirect_id'] : 0;
        $this->lookupContext = $excludedID > 0 ? array('excluded_redirect_id' => $excludedID) : array();
    }

    /** @param array<string, int> $context @return self */
    public function withLookupContext(array $context): self {
        return new self($this->dbCore, $this->f, $context);
    }

    /**
     * @param string $url
     * @param bool $degradedMode
     * @param string $scope exact, routing, or pass-only path fallback.
     * @return array<string, mixed>
     */
    public function getActiveRedirectForNormalizedUrl($url, $degradedMode = false, string $scope = 'exact'): array {
        $url1 = $url;
        $url2 = ABJ404_Solution_RedirectPageSpelling::trailingSlashTwin($url);

        $query = $this->activeLookupSql((bool)$degradedMode);
        if ($degradedMode && $this->columnsError !== '') {
            return array('id' => 0, 'last_error' => $this->columnsError);
        }

        if ($scope !== 'exact') {
            $columns = $this->getRedirectsTableColumns();
            if ($this->columnsError !== '') {
                return array('id' => 0, 'last_error' => $this->columnsError);
            }
            if ($columns === array()) { return array('id' => 0); }
            if (in_array('query_mode', array_map('strtolower', $columns), true)) {
                $predicate = $scope === 'pass'
                    ? "and r.query_mode = 'pass'"
                    : "and (r.query_mode IS NULL OR r.query_mode IN ('ignore', 'pass'))";
                $query = str_replace('where   r.url', 'where 1=1 ' . $predicate . ' AND r.url', $query);
            } elseif ($scope === 'pass') {
                return array('id' => 0);
            }
        }

        return $this->firstRedirectRow($this->readActiveRows($query, array('url1' => $url1, 'url2' => $url2)));
    }

    /**
     * Find a saved manual full query after all literal spellings miss.
     * @param array<int, string> $candidates Existing normalized spellings in lookup order.
     * @return array<string, mixed>
     */
    public function getActiveRedirectForQueryOrder(array $candidates, bool $degradedMode): array {
        $urls = array();
        foreach ($candidates as $candidate) {
            if (ABJ404_Solution_RedirectQueryIdentity::hasMultipleGroups($candidate)) {
                $urls[] = $candidate;
                $urls[] = ABJ404_Solution_RedirectPageSpelling::trailingSlashTwin($candidate);
            }
        }
        if ($urls === array() || !$this->queryOrderIndexIsUsable()) {
            return array('id' => 0);
        }

        $projected = ABJ404_Solution_RedirectQueryKeyStore::projectUrls($this->dbCore, $urls);
        if ($projected['last_error'] !== '') {
            return array('id' => 0, 'last_error' => $projected['last_error']);
        }
        $identities = $projected['identities'];
        $probes = array();
        $params = array();
        foreach ($identities as $position => $identity) {
            if ($identity === null || in_array($identity['key'], $params, true)) {
                continue;
            }
            $parameter = 'query_key_' . $position;
            $probes[] = 'UNHEX({' . $parameter . '})';
            $params[$parameter] = $identity['key'];
        }
        if ($probes === array()) {
            return array('id' => 0);
        }

        $query = $this->activeLookupSql($degradedMode);
        if ($degradedMode && $this->columnsError !== '') {
            return array('id' => 0, 'last_error' => $this->columnsError);
        }
        $source = 'where r.query_order_key in (' . implode(', ', $probes) . ') and r.status = {ABJ404_STATUS_MANUAL}';
        if (in_array('query_mode', array_map('strtolower', $this->columns ?? array()), true)) {
            $source .= " and (r.query_mode IS NULL or " . ABJ404_Solution_StoredValueMatch::equals('r.query_mode', "'exact'") . ')';
        }
        // Share destination, status, schedule and trash predicates with the
        // literal read. Rank these rows by their current URL instead of SQL's
        // literal URL ordering. The index supplies only the candidate bucket.
        $query = str_replace(
            array('select r.*', 'from {wp_abj404_redirects} r'),
            array('select r.*, ' . ABJ404_Solution_RedirectQueryKeyStore::projectionColumns('r.url'),
                'from {wp_abj404_redirects} r FORCE INDEX (idx_query_order_key)'),
            $query
        );
        $query = preg_replace('~/\* begin literal source \*/.*?/\* end literal source \*/~s', $source, $query) ?? $query;
        // Every saved order of the same parameters shares one key, so this set has
        // no size limit. Read it a page at a time and keep only the winner so
        // far. The id makes the order total, so pages neither skip nor repeat
        // rows saved in the same second.
        $query = explode('/* literal rank */', $query, 2)[0] . 'order by r.timestamp desc, r.id';
        $best = array('id' => 0);
        $offset = 0;
        do {
            $read = $this->readActiveRows($query . ' limit ' . $offset . ', ' . self::QUERY_ORDER_PAGE_ROWS, $params);
            if ($read['last_error'] !== '') {
                return array('id' => 0, 'last_error' => $read['last_error']);
            }
            // The kept winner goes first: it is newer than everything on this page.
            $best = ABJ404_Solution_RedirectQueryKeyStore::bestMatchingRow($identities,
                array_merge(array($best), $read['rows']));
            $offset += self::QUERY_ORDER_PAGE_ROWS;
        } while (count($read['rows']) === self::QUERY_ORDER_PAGE_ROWS);
        unset($best['query_source'], $best['query_source_folded'], $best['query_order_key']);
        return $best;
    }

    private function activeLookupSql(bool $degradedMode): string {
        $query = $this->expandLookupMarkers(
            ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../sql/getPermalinkFromURLSamePage.sql"));
        return $degradedMode && $this->redirectsTableMissingScheduledColumns()
            ? (preg_replace('/^[^\n]*\br\.(?:start_ts|end_ts)\b[^\n]*\R?/m', '', $query) ?? $query) : $query;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{rows: array<int, array<array-key, mixed>>, last_error: string}
     */
    private function readActiveRows(string $query, array $params): array {
        $excludedID = $this->lookupContext['excluded_redirect_id'] ?? 0;
        if ($excludedID > 0) {
            $orderPos = stripos($query, 'order by');
            if ($orderPos !== false) {
                $query = substr($query, 0, $orderPos) . "and r.id <> {excluded_redirect_id}\n" . substr($query, $orderPos);
            }
            $params['excluded_redirect_id'] = $excludedID;
        }

        // The visitor's URL is bound LAST. Table names and constants are expanded on the
        // TEMPLATE first, and the URL travels to the executor as a positional query
        // parameter, so no `{token}` pass (table names, constants, translation) ever runs over
        // bytes an anonymous visitor chose. The old order bound the URL and then ran the
        // passes over the finished statement: `/a{Some msgid}` became a translation inside the
        // quoted literal.
        $query = $this->dbCore->doTableNameReplacements($query);
        $query = $this->f->replaceKnownConstants($query);
        list($preparedQuery, $orderedValues) = $this->prepare_query($query, $params);
        return ABJ404_Solution_DatabaseReadResultValidator::confirm(
            $this->dbCore->queryAndGetResults($preparedQuery, array('query_params' => $orderedValues)),
            'active redirect lookup'
        );
    }

    /**
     * The live row that owns this source: the stored spelling, in any letter case, and nothing else.
     * The write-side questions (may this source be saved, restored or edited to; which rows does a trash
     * take with it) ask this. "Is there already a row for this page" is getExistingRedirectForPage().
     *
     * @param string $url
     * @return array<string, mixed>
     */
    public function getExistingRedirectForNormalizedUrl($url, int $excludedId = 0): array {
        return $this->firstRedirectRow($this->getLiveRowsForNormalizedUrl($url, $excludedId));
    }

    /**
     * The live row that already answers for this page: a row stored under this spelling or under the same
     * page's other trailing-slash spelling, in any letter case. This is the question capture, import, the
     * REST API and WP-CLI ask before they write or report on a URL, so it has the same answer the
     * visitor's request gets (getActiveRedirectForNormalizedUrl): "/page" and "/page/" are one page.
     * A row spelled exactly like the question comes first.
     *
     * @param string $url A normalized site-relative URL.
     * @return array<string, mixed>
     */
    public function getExistingRedirectForPage($url): array {
        return $this->firstRedirectRow($this->getLiveRowsForPage($url));
    }

    /** All live rows of one page: its stored spelling and its trailing-slash twin, exact spelling first.
     * @return array{rows: array<int, array<string, mixed>>, last_error: string} Query result retaining database errors.
     */
    public function getLiveRowsForPage(string $url): array {
        // The two-spelling IN list is the sargable url(190) lookup, as in the visitor's lookup; the
        // StoredValueMatch refinement keeps the rows that differ from either spelling at most in letter case.
        // allow-unbounded-select: equality lookup on the two spellings of one URL on a hot capture path; returns the few rows matching one page
        $query = 'select * from {wp_abj404_redirects} where url in ({url1}, {url2}) and (' .
            ABJ404_Solution_StoredValueMatch::equalsIgnoringCase('url', '{url1}') . ' or ' .
            ABJ404_Solution_StoredValueMatch::equalsIgnoringCase('url', '{url2}') . ') and disabled = 0 ' .
            'order by (case when ' . ABJ404_Solution_StoredValueMatch::equals('url', '{url1}') . ' then 1 ' .
            'when ' . ABJ404_Solution_StoredValueMatch::equals('url', '{url2}') . ' then 2 else 3 end), id';
        return $this->readLiveRows($query, array(
            'url1' => $url, 'url2' => ABJ404_Solution_RedirectPageSpelling::trailingSlashTwin($url),
        ));
    }

    /** All live rows of one stored source, including legacy duplicates.
     * @return array{rows: array<int, array<string, mixed>>, last_error: string} Query result retaining database errors.
     */
    public function getLiveRowsForNormalizedUrl(string $url, int $excludedId = 0): array {
        // Index-assisted exact match: the plain `url = {url}` predicate is
        // sargable on the `url`(190) prefix index and narrows to the (typically
        // one) row sharing this URL ignoring collation; the StoredValueMatch
        // refinement then keeps the rows that differ from it at most in letter
        // case (the same page, as a visitor's request sees it) and drops a
        // collation-equal row that differs in accents or trailing spaces. Its
        // match set is a subset of the column-collation equality, so the result
        // is identical to the bare predicate, but the optimizer can use the index
        // instead of full-scanning the redirects table on every new-URL capture
        // (a hot path under scanner-flood 404 traffic). StoredValueMatch converts
        // both sides to one charset first, so the compare holds on a site whose
        // connection charset differs from the table's.
        // allow-unbounded-select: single-URL equality lookup on a hot capture path; returns the few rows matching one URL
        // Table names are expanded on the template and the URL is bound last, as a positional
        // query parameter (see getActiveRedirectForNormalizedUrl).
        $query = 'select * from {wp_abj404_redirects} where url = {url} and ' .
            ABJ404_Solution_StoredValueMatch::equalsIgnoringCase('url', '{url}') .
            " and disabled = 0 AND id <> {excluded_id} ";
        return $this->readLiveRows($query, array("url" => $url, 'excluded_id' => $excludedId));
    }

    /**
     * Run one prepared live-row lookup and keep the executor's error with the rows.
     *
     * @param array<string, mixed> $params
     * @return array{rows: array<int, array<string, mixed>>, last_error: string}
     */
    private function readLiveRows(string $query, array $params): array {
        list($preparedQuery, $orderedValues) = $this->prepare_query($this->dbCore->doTableNameReplacements($query), $params);
        return $this->confirmedRedirectRows(
            $this->dbCore->queryAndGetResults($preparedQuery, array('query_params' => $orderedValues)),
            'live redirect lookup'
        );
    }

    /**
     * Rows only: display and list consumers that render whatever came back.
     * A caller that mutates or answers "not found" from the result must use
     * readRedirectsByIDs(), because here a refused read and a missing row are
     * both an empty array.
     *
     * @param array<int, int|string> $ids
     * @return array<int, array<string, mixed>>
     */
    public function getRedirectsByIDs($ids): array {
        return $this->readRedirectsByIDs($ids)['rows'];
    }

    /**
     * Rows by id with the executor's error retained. Empty rows with an empty
     * `last_error` prove the ids have no stored row; empty rows with an error
     * prove nothing, and a write that was about to be admitted against the
     * stored row must be refused rather than treated as "no row to check".
     *
     * @param array<int, int|string> $ids
     * @return array{rows: array<int, array<string, mixed>>, last_error: string} Query result retaining database errors.
     */
    public function readRedirectsByIDs($ids): array {
        if (!is_array($ids) || empty($ids)) {
            return array('rows' => array(), 'last_error' => '');
        }
        $validids = array_map('absint', $ids);
        $multipleIds = implode(',', $validids);

        // allow-unbounded-select: caller-supplied id keyset (where id IN an absint-filtered list); bounded by the explicit id list
        $query = "select * from {wp_abj404_redirects} " .
                "where id in (" . $multipleIds . ")";
        return $this->confirmedRedirectRows($this->dbCore->queryAndGetResults($query), 'redirect ID lookup');
    }

    /**
     * @param mixed $result
     * @return array{rows: array<int, array<string, mixed>>, last_error: string}
     */
    private function confirmedRedirectRows($result, string $operation): array {
        $confirmed = ABJ404_Solution_DatabaseReadResultValidator::confirm($result, $operation);
        $rows = array();
        foreach ($confirmed['rows'] as $row) {
            $rows[] = array_filter($row, 'is_string', ARRAY_FILTER_USE_KEY);
        }
        return array('rows' => $rows, 'last_error' => $confirmed['last_error']);
    }

    /**
     * @param array{rows: array<int, array<array-key, mixed>>, last_error: string} $results
     * @return array<array-key, mixed>
     */
    private function firstRedirectRow(array $results): array {
        // Empty rows prove absence only after a successful query. Keep the
        // executor's error so safety-sensitive consumers can refuse a write.
        if ($results['last_error'] !== '') {
            return array('id' => 0, 'last_error' => $results['last_error']);
        }
        $redirect = $results['rows'][0] ?? array();
        unset($redirect['query_order_key']);
        $redirect['id'] ??= 0;
        return $redirect;
    }

    private function queryOrderIndexIsUsable(): bool {
        $columns = $this->getRedirectsTableColumns();
        if (!in_array('query_order_key', array_map('strtolower', $columns), true)) {
            return false;
        }
        if ($this->queryOrderIndex === null && $this->columnsTable !== null) {
            $indexes = (new ABJ404_Solution_TableIndexDefinitions($this->dbCore))->readLive($this->columnsTable);
            $index = $indexes['idx_query_order_key'] ?? null;
            $this->queryOrderIndex = $index !== null
                && ABJ404_Solution_TableIndexDefinitions::isDescribable($index)
                && ABJ404_Solution_TableIndexDefinitions::isOptimizerUsable($index)
                && count($index['columns']) === 1
                && strtolower($index['columns'][0]['column']) === 'query_order_key'
                && $index['columns'][0]['prefix'] === null;
        }
        return $this->queryOrderIndex === true;
    }

    /**
     * @return bool
     */
    private function redirectsTableMissingScheduledColumns(): bool {
        if (function_exists('get_transient')) {
            $cached = get_transient(self::SCHEDULED_COLUMNS_STATUS_TRANSIENT);
            if ($cached === 'missing') { return true; }
            if ($cached === 'present') { return false; }
        }

        $columns = $this->getRedirectsTableColumns();

        if (empty($columns)) {
            return false;
        }

        $colsLower = array_map('strtolower', $columns);
        $missing = !in_array('start_ts', $colsLower, true)
                || !in_array('end_ts', $colsLower, true);

        if (function_exists('set_transient')) {
            $hour = defined('HOUR_IN_SECONDS') ? (int) HOUR_IN_SECONDS : 3600;
            // allow-cache-empty: value is always 'missing' or 'present' (non-empty string literal)
            set_transient(
                self::SCHEDULED_COLUMNS_STATUS_TRANSIENT,
                $missing ? 'missing' : 'present',
                $missing ? 5 * 60 : 24 * $hour
            );
        }

        return $missing;
    }

    /**
     * @return array<int, string>
     */
    private function getRedirectsTableColumns(): array {
        $this->columnsError = '';
        global $wpdb;
        if (!isset($wpdb)) {
            $this->columnsError = 'Redirect schema lookup unavailable: wpdb is not initialized';
            return [];
        }
        $table = $this->dbCore->doTableNameReplacements('{wp_abj404_redirects}');
        if ($table !== $this->columnsTable) {
            $this->columnsTable = $table;
            $this->columns = null;
            $this->queryOrderIndex = null;
        }
        if ($this->columns !== null) { return $this->columns; }
        // The redirects table is named by the executor's own token; nothing is
        // spliced into the statement text ahead of its `{wp_...}` pass.
        $result = ABJ404_Solution_DatabaseReadResultValidator::confirm(
            $this->dbCore->queryAndGetResults(
                "SHOW COLUMNS FROM `{wp_abj404_redirects}`",
                array('log_errors' => false)
            ),
            'redirect schema lookup'
        );
        if ($result['last_error'] !== '') {
            $this->columnsError = $result['last_error'];
            return [];
        }

        $columns = [];
        foreach ($result['rows'] as $row) {
            // Case-insensitive: MySQL drivers return SHOW COLUMNS metadata
            // key casing inconsistently (Field vs field).
            $row = array_change_key_case($row, CASE_LOWER);
            if (isset($row['field']) && is_string($row['field'])) {
                $columns[] = $row['field'];
            }
        }
        $this->columns = $columns;
        return $columns;
    }

    /**
     * Fill the lookup template's markers, so the formulas have one source (StoredValueMatch) and
     * the template keeps only the sargable `r.url IN (...)` prefilter in plain SQL.
     * `{urlN_is_same_page}` is the question the lookup asks of each row: the same URL in any letter
     * case. `{urlN_is_exact}` is the byte-exact one the ordering uses to prefer the spelling
     * that was asked for over a capitalization variant. `{terminal_codes}` lists the codes the page
     * answers itself (RedirectCodePolicy), whose rows match without a destination.
     *
     * @param string $template
     * @return string
     */
    private function expandLookupMarkers(string $template): string {
        return strtr($template, array(
            '{terminal_codes}' => implode(', ', array_map('intval', ABJ404_Solution_RedirectCodePolicy::terminalCodes())),
            '{url1_is_exact}' => ABJ404_Solution_StoredValueMatch::equals('r.url', "'{url1}'"),
            '{url2_is_exact}' => ABJ404_Solution_StoredValueMatch::equals('r.url', "'{url2}'"),
            '{url1_is_same_page}' => ABJ404_Solution_StoredValueMatch::equalsIgnoringCase('r.url', "'{url1}'"),
            '{url2_is_same_page}' => ABJ404_Solution_StoredValueMatch::equalsIgnoringCase('r.url', "'{url2}'"),
        ));
    }

    /**
     * @param string $query
     * @param array<string, mixed> $data
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function prepare_query($query, $data) {
        $ordered_values = [];
        $prepared_query = preg_replace_callback('/\{(\w+)\}/', function($matches) use ($data, &$ordered_values) {
            $key = $matches[1];
            if (!isset($data[$key])) {
                return $matches[0];
            }
            $value = $data[$key];
            $ordered_values[] = $value;
            $placeholder_type = is_int($value) ? '%d' : '%s';
            return $placeholder_type;
        }, $query);

        return [$prepared_query !== null ? $prepared_query : $query, $ordered_values];
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectLookupRepository::class);
}
