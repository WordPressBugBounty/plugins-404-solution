<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/TermUrlEnricher.php';

/**
 * Reads published taxonomy terms (categories and tags) from WordPress tables.
 *
 * Two kinds of read share the row shape (term_id, name, slug, taxonomy, url via
 * TermUrlEnricher), so downstream scoring code does not care which produced a row:
 *
 *  - getTermsByIds(): a bounded set chosen by id, for the n-gram prefilter. The
 *    taxonomy filter mirrors the full-scan queries:
 *      'category' -> the category set ('category', 'product_cat')
 *      'tag'      -> 'post_tag'
 *    Empty / invalid input short-circuits to an empty array with no query.
 *  - getPublishedTags() / getPublishedCategories() (and their counts): every
 *    published term, optionally narrowed to one slug or id.
 *
 * Every value that reaches these queries (a slug, a term id, a configured category) is
 * BOUND, never spliced into the SQL text. The query executor rewrites `{wp_...}` tokens
 * across the whole statement and only then binds `query_params`, so a value placed in
 * the text would be rewritten along with the template ("{wp_terms}" in a slug would
 * reach the database as "wp_terms"). Each clause is a SqlFragment: `%s` / `%d`
 * placeholders in its text and the values in its params, joined by SqlFragmentTemplate.
 *
 * @phpstan-import-type SqlFragment from ABJ404_Solution_DatabaseQueryBuilderInterface
 */
class ABJ404_Solution_PublishedTermsProvider {
    private bool $lastTermReadSucceeded = true;

    public function lastTermReadSucceeded(): bool { return $this->lastTermReadSucceeded; }


    /** Term type for category archives. */
    const TYPE_CATEGORY = 'category';

    /** Term type for tag archives. */
    const TYPE_TAG = 'tag';

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_DatabaseErrorClassifier */
    private $errorClassifier;

    /** @var ABJ404_Solution_TermUrlEnricher */
    private $termUrlEnricher;

    /** @var ABJ404_Solution_Functions|null Resolved from the service container when null. */
    private $f;

    /** @var mixed Options provider exposing getOptions(): array, or null for the options_repository service. */
    private $optionsProvider;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Logging $logging
     * @param ABJ404_Solution_DatabaseErrorClassifier|null $errorClassifier Defaults to $dbCore->errorClassifier().
     * @param ABJ404_Solution_TermUrlEnricher|null $termUrlEnricher Defaults to a fresh enricher.
     * @param ABJ404_Solution_Functions|null $functions Defaults to the functions service.
     * @param mixed $optionsProvider Object exposing getOptions(): array. Defaults to the options_repository service.
     */
    public function __construct(
        ABJ404_Solution_DatabaseCore $dbCore,
        $logging,
        $errorClassifier = null,
        $termUrlEnricher = null,
        $functions = null,
        $optionsProvider = null
    ) {
        $this->dbCore = $dbCore;
        $this->logger = $logging;
        $this->errorClassifier = $errorClassifier !== null ? $errorClassifier : $dbCore->errorClassifier();
        $this->termUrlEnricher = $termUrlEnricher !== null ? $termUrlEnricher : new ABJ404_Solution_TermUrlEnricher();
        $this->f = $functions;
        $this->optionsProvider = $optionsProvider;
    }

    /**
     * Fetch published terms of a single type by id, enriched with their URL.
     *
     * @param array<int, int|string> $termIds Candidate term ids (sanitized via absint).
     * @param string $type 'category' or 'tag'.
     * @return array<int, object> Same shape as getPublishedCategories()/getPublishedTags().
     */
    public function getTermsByIds(array $termIds, string $type): array {
        $sanitizedIds = $this->sanitizeIds($termIds);
        if (empty($sanitizedIds)) {
            return array();
        }

        $taxonomyFilter = $this->taxonomyFilterFor($type);
        if ($taxonomyFilter === '') {
            return array();
        }

        $idList = implode(', ', $sanitizedIds);

        $query = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../sql/getPublishedTermsByIds.sql");
        $query = $this->dbCore->doTableNameReplacements($query);
        $query = strtr($query, array('{taxonomyFilter}' => $taxonomyFilter, '{termIds}' => $idList));

        return $this->readTermRows(array('sql' => $query, 'params' => array()));
    }

    /** Read a bounded, ID-ordered published-term page without enriching URLs yet.
     * @param array{type:string,after_id:int,limit:int} $request
     * @return array{state:string,rows:array<int,object>}
     */
    public function readMaintenanceTermPage(array $request): array {
        $type = $request['type']; $afterId = $request['after_id']; $limit = $request['limit'];
        $source = $this->maintenanceTermSource($type);
        if ($source === null) { return ['state' => 'failed', 'rows' => []]; }
        $result = $this->dbCore->queryAndGetResults(
            'SELECT t.term_id, t.name, t.slug, MIN(tt.taxonomy) AS taxonomy ' . $source['sql'] .
            ' AND t.term_id > %d GROUP BY t.term_id, t.name, t.slug ORDER BY t.term_id ASC LIMIT %d',
            ['result_type' => OBJECT, 'query_params' => array_merge($source['params'], [$afterId, $limit])]);
        return $this->confirmedMaintenanceRows($result);
    }

    /** Select bounded orphan IDs only when a published source is positively readable.
     * @param array{type:string,limit:int} $request
     * @return array{state:string,rows:array<int,object>}
     */
    public function readMaintenanceTermOrphans(array $request): array {
        $type = $request['type']; $limit = $request['limit'];
        $source = $this->maintenanceTermSource($type);
        if ($source === null) { return ['state' => 'failed', 'rows' => []]; }
        $ngram = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
        $sql = "SELECT n.id FROM {$ngram} n WHERE n.type = %s AND EXISTS (SELECT 1 " . $source['sql'] .
            ') AND NOT EXISTS (SELECT 1 ' . $source['sql'] . ' AND t.term_id = n.id) ORDER BY n.id LIMIT %d';
        $result = $this->dbCore->queryAndGetResults($sql, ['result_type' => OBJECT,
            'query_params' => array_merge([$type], $source['params'], $source['params'], [$limit])]);
        return $this->confirmedMaintenanceRows($result);
    }

    /** @return array{sql:string,params:array<int,mixed>}|null */
    private function maintenanceTermSource(string $type): ?array {
        $terms = $this->dbCore->doTableNameReplacements('{wp_terms}');
        $taxonomy = $this->dbCore->doTableNameReplacements('{wp_term_taxonomy}');
        $base = "FROM {$terms} t JOIN {$taxonomy} tt ON t.term_id = tt.term_id WHERE tt.count >= 1 AND ";
        if ($type === 'tag') { return ['sql' => $base . "tt.taxonomy = 'post_tag'", 'params' => []]; }
        if ($type !== 'category') { return null; }
        $recognized = $this->recognizedCategoriesFragment();
        return ['sql' => $base . "(tt.taxonomy IN ('category','product_cat') OR LOWER(t.name) IN (" .
            $recognized['sql'] . ') OR LOWER(tt.taxonomy) IN (' . $recognized['sql'] . '))',
            'params' => array_merge($recognized['params'], $recognized['params'])];
    }

    /**
     * @param array<string,mixed> $result
     * @return array{state:string,rows:array<int,object>}
     */
    private function confirmedMaintenanceRows(array $result): array {
        if (($result['query_succeeded'] ?? null) !== true || !empty($result['last_error'])
            || !empty($result['timed_out']) || !is_array($result['rows'] ?? null)) {
            return ['state' => 'failed', 'rows' => []];
        }
        $rows = [];
        foreach ($result['rows'] as $row) {
            if (!is_object($row)) { return ['state' => 'failed', 'rows' => []]; }
            $rows[] = $row;
        }
        return ['state' => 'read', 'rows' => $rows];
    }

    /**
     * Read one bounded frontier of immediate children from term_taxonomy.
     *
     * This deliberately does not use get_terms()/get_term_children(): core's
     * hierarchy helper materializes the complete taxonomy before applying a
     * caller's limit. The snapshot service owns traversal; this provider owns
     * only the bounded, prepared read.
     *
     * @param array{taxonomy:string,parents:array<int,mixed>,limit:mixed} $request
     * @return array{state:'read',ids:array<int,int>}|array{state:'failed',error:string}
     */
    public function readTermChildIds(array $request): array {
        $validated = $this->validateTermChildRequest($request);
        if (is_string($validated)) { return array('state' => 'failed', 'error' => $validated); }
        $taxonomy = $validated['taxonomy'];
        $parentIds = $validated['parents'];
        $limitInt = $validated['limit'];
        if ($parentIds === array()) {
            return array('state' => 'read', 'ids' => array());
        }

        $termTaxonomyTable = $this->dbCore->doTableNameReplacements('{wp_term_taxonomy}');
        $parentPlaceholders = implode(', ', array_fill(0, count($parentIds), '%d'));
        $query = 'SELECT term_id FROM ' . $termTaxonomyTable .
            ' WHERE taxonomy = %s AND parent IN (' . $parentPlaceholders .
            ') ORDER BY term_id ASC LIMIT %d';
        $params = array($taxonomy);
        foreach (array_values($parentIds) as $parentId) {
            $params[] = $parentId;
        }
        $params[] = $limitInt;

        $result = $this->dbCore->queryAndGetResults($query, array(
            'result_type' => OBJECT,
            'query_params' => $params,
        ));
        $resultError = $this->validateTermChildResult($result);
        if ($resultError !== null) { return array('state' => 'failed', 'error' => $resultError); }

        $ids = array();
        $rows = $result['rows'] ?? array();
        if (!is_array($rows)) { return array('state' => 'failed', 'error' => 'Malformed bounded term-child query result.'); }
        foreach ($rows as $row) {
            if (!is_object($row) || !property_exists($row, 'term_id')) {
                return array('state' => 'failed', 'error' => 'Malformed bounded term-child row.');
            }
            $termId = ABJ404_Solution_ExactInteger::read($row->term_id, 1);
            if ($termId === null) {
                return array('state' => 'failed', 'error' => 'Malformed bounded term-child ID.');
            }
            $ids[$termId] = $termId;
        }
        return array('state' => 'read', 'ids' => array_values($ids));
    }

    /**
     * @param array{taxonomy:string,parents:array<int,mixed>,limit:mixed} $request
     * @return array{taxonomy:string,parents:array<int,int>,limit:int}|string
     */
    private function validateTermChildRequest(array $request) {
        $taxonomy = $request['taxonomy'] ?? null;
        $parents = $request['parents'] ?? null;
        if (!is_string($taxonomy) || $taxonomy === '' || !is_array($parents)) {
            return 'Invalid term-child read request.';
        }
        $limit = ABJ404_Solution_ExactInteger::read($request['limit'] ?? null, 1);
        if ($limit === null) { return 'Invalid term-child read limit.'; }
        $parentIds = array();
        foreach ($parents as $parent) {
            $id = ABJ404_Solution_ExactInteger::read($parent, 1);
            if ($id === null) { return 'Invalid term-child parent ID.'; }
            $parentIds[$id] = $id;
        }
        return array('taxonomy' => $taxonomy, 'parents' => array_values($parentIds), 'limit' => $limit);
    }

    /** @param mixed $result */
    private function validateTermChildResult($result): ?string {
        if (!is_array($result)) { return 'Malformed bounded term-child query result.'; }
        if (array_key_exists('last_error', $result) && !is_string($result['last_error'])) { return 'Malformed bounded term-child query error.'; }
        if (($result['last_error'] ?? '') !== '') { return (string)$result['last_error']; }
        if (array_key_exists('timed_out', $result) && !is_bool($result['timed_out'])) { return 'Malformed bounded term-child timeout metadata.'; }
        if (($result['timed_out'] ?? false) === true) { return 'Bounded term-child query timed out.'; }
        if (array_key_exists('query_succeeded', $result) && $result['query_succeeded'] !== true) { return 'Bounded term-child query did not succeed.'; }
        if (!array_key_exists('rows', $result) || !is_array($result['rows'])) { return 'Malformed bounded term-child query result.'; }
        return null;
    }

    /**
     * @param string|null $slug
     * @param int|null $limit
     * @return array<int, object>
     */
    public function getPublishedTags($slug = null, $limit = null) {
        $query = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../sql/getPublishedTags.sql");
        $query = $this->dbCore->doTableNameReplacements($query);

        return $this->readTermRows(ABJ404_Solution_SqlFragmentTemplate::fill($query, array(
            'slug' => $this->termColumnClause('wp_terms.slug', $slug),
            'limit' => $this->limitFragment($limit),
        )));
    }

    /**
     * Cheap published-tag count using the SAME taxonomy filter as
     * getPublishedTags(), but COUNT(*) only (no rows loaded). Feeds the term
     * n-gram coverage readiness gate.
     *
     * @return int
     */
    public function getPublishedTagCount(): int {
        $query = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../sql/getPublishedTagCount.sql");
        $query = $this->dbCore->doTableNameReplacements($query);
        return $this->dbCore->queryScalarInt($query, array('log_errors' => false));
    }

    /**
     * Cheap published-category count using the SAME taxonomy filter as
     * getPublishedCategories(), but COUNT(*) only (no rows loaded). Feeds the
     * term n-gram coverage readiness gate.
     *
     * @return int
     */
    public function getPublishedCategoryCount(): int {
        $query = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../sql/getPublishedCategoryCount.sql");
        $query = $this->dbCore->doTableNameReplacements($query);
        $filled = ABJ404_Solution_SqlFragmentTemplate::fill($query, array(
            'recognizedCategories' => $this->recognizedCategoriesFragment(),
        ));
        return $this->dbCore->queryScalarInt(
            $filled['sql'],
            array('log_errors' => false, 'query_params' => $filled['params'])
        );
    }

    /**
     * @param array<int, object> $rows
     * @return array<int, object>
     */
    public function addURLToTermsRows($rows) {
        return $this->termUrlEnricher->addURLToTermsRows($rows);
    }

    /**
     * @param int|null $term_id
     * @param string|null $slug
     * @param int|null $limit
     * @return array<int, object>
     */
    public function getPublishedCategories($term_id = null, $slug = null, $limit = null) {
        // Built from the RESOLVED table name, so the clauses hold no template token.
        $termsTable = $this->dbCore->doTableNameReplacements('{wp_terms}');
        $termIdClause = ABJ404_Solution_SqlFragmentTemplate::none();
        if ($term_id != null) {
            $termIdClause = array(
                'sql' => "*/ and " . $termsTable . ".term_id = %d\n",
                'params' => array(intval($term_id)),
            );
        }

        $query = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../sql/getPublishedCategories.sql");
        $query = $this->dbCore->doTableNameReplacements($query);

        return $this->readTermRows(ABJ404_Solution_SqlFragmentTemplate::fill($query, array(
            'recognizedCategories' => $this->recognizedCategoriesFragment(),
            'term_id' => $termIdClause,
            'slug' => $this->termColumnClause($termsTable . '.slug', $slug),
            'limit' => $this->limitFragment($limit),
        )));
    }

    /**
     * Runs a term read, logs a failure the classifier does not recognize as an
     * infrastructure problem, and returns the rows with their URLs.
     *
     * @param SqlFragment $fragment The whole statement and its bound values.
     * @return array<int, object>
     */
    private function readTermRows(array $fragment): array {
        $result = $this->dbCore->queryAndGetResults(
            $fragment['sql'],
            array('result_type' => OBJECT, 'query_params' => $fragment['params'])
        );
        $rows = $result['rows'] ?? null;
        $this->lastTermReadSucceeded = ($result['query_succeeded'] ?? null) === true
            && empty($result['last_error']) && empty($result['timed_out']) && is_array($rows);
        if (is_array($rows) && $this->lastTermReadSucceeded) {
            foreach ($rows as $row) {
                if (!is_object($row) || ABJ404_Solution_ExactInteger::read($row->term_id ?? null, 1) === null) {
                    $this->lastTermReadSucceeded = false;
                    break;
                }
            }
        }
        $queryError = is_string($result['last_error'] ?? '') ? ($result['last_error'] ?? '') : '';
        if ($queryError !== '' && !$this->errorClassifier->classifyAndHandleInfrastructureError($queryError)) {
            $this->logger->errorMessage("Error executing query. Err: " . $queryError . ", Query: " . $fragment['sql']);
        }

        return $this->termUrlEnricher->addURLToTermsRows($this->objectRows($result['rows'] ?? array()));
    }

    /**
     * The optional `and <column> = <slug>` clause that closes the template's comment block.
     *
     * @param string $column Qualified column, built from the template's own alias or resolved table name.
     * @param string|null $value
     * @return SqlFragment
     */
    private function termColumnClause(string $column, $value): array {
        if ($value == null) {
            return ABJ404_Solution_SqlFragmentTemplate::none();
        }
        return array(
            'sql' => "*/ and " . $column . " = %s\n",
            'params' => array($this->functions()->sanitizeInvalidUTF8($value)),
        );
    }

    /**
     * @param mixed $limit
     * @return SqlFragment
     */
    private function limitFragment($limit): array {
        $limitInt = ABJ404_Solution_ExactInteger::read($limit, 1);
        if ($limitInt === null) {
            return ABJ404_Solution_SqlFragmentTemplate::none();
        }
        return array('sql' => "LIMIT " . $limitInt, 'params' => array());
    }

    /**
     * The configured category names as an IN (...) list. An empty setting is the
     * empty string literal, which matches nothing and keeps the SQL valid.
     *
     * @return SqlFragment
     */
    private function recognizedCategoriesFragment(): array {
        $fragment = $this->dbCore->tableNameResolver()->buildCategorySqlList($this->getRuntimeOptions());
        if ($fragment['sql'] === '') {
            return array('sql' => "''", 'params' => array());
        }
        return $fragment;
    }

    /** @return ABJ404_Solution_Functions */
    private function functions() {
        return $this->f !== null ? $this->f : ABJ404_Solution_ServiceLocator::get('functions');
    }

    /** @return array<string, mixed> */
    private function getRuntimeOptions(): array {
        $provider = $this->optionsProvider !== null ? $this->optionsProvider : ABJ404_Solution_ServiceLocator::get('options_repository');
        if (is_object($provider) && method_exists($provider, 'getOptions')) {
            $options = $provider->getOptions();
            return is_array($options) ? $options : array();
        }
        return array();
    }

    /**
     * Map an n-gram cache type to its SQL taxonomy IN(...) list.
     *
     * @param string $type
     * @return string Quoted, comma-separated taxonomy list, or '' for unknown types.
     */
    private function taxonomyFilterFor(string $type): string {
        if ($type === self::TYPE_CATEGORY) {
            return "'category', 'product_cat'";
        }
        if ($type === self::TYPE_TAG) {
            return "'post_tag'";
        }
        return '';
    }

    /**
     * @param array<int, int|string> $termIds
     * @return array<int, int> De-duplicated, positive, integer ids.
     */
    private function sanitizeIds(array $termIds): array {
        $clean = array();
        foreach ($termIds as $id) {
            if (!is_scalar($id)) {
                continue;
            }
            $intId = absint($id);
            if ($intId > 0) {
                $clean[$intId] = $intId;
            }
        }
        return array_values($clean);
    }

    /**
     * @param mixed $rows
     * @return array<int, object>
     */
    private function objectRows($rows): array {
        if (!is_array($rows)) {
            return array();
        }
        $objects = array();
        foreach ($rows as $row) {
            if (is_object($row)) {
                $objects[] = $row;
            }
        }
        return $objects;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PublishedTermsProvider::class);
}
