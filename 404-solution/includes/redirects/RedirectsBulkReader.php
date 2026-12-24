<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Specialized reads of the redirects table for callers that
 * don't go through the staged admin-list pipeline.
 *
 * Owns:
 *   - redirectsExportRows: stream the redirects table's export rows one at a time, read in keyset pages
 *   - getRedirectsWithRegEx: regex redirects with a static request-scoped cache
 *   - getManualRedirectsWithRegexMetachars: manual redirects whose URL
 *     contains regex metacharacters (for the matcher's wildcard fallback)
 *   - getExtraDataToPermalinkSuggestions: post metadata for suggestion ids
 *
 * Extracted from ViewReadService in the i805 decomposition. The regex
 * cache is still owned by RedirectsRepository (its static cache holds the
 * per-request state); this reader just consults it.
 */
class ABJ404_Solution_RedirectsBulkReader {

    /** Number of rows fetched by each uncached regex or manual fallback page. */
    const REGEX_READ_BATCH_SIZE = 250;

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_ViewQueryBuilder */
    private $queryBuilder;

    /** @var ABJ404_Solution_Functions */
    private $f;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_ViewQueryBuilder $queryBuilder
     * @param ABJ404_Solution_Functions $f
     */
    public function __construct(
        ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_ViewQueryBuilder $queryBuilder,
        $f
    ) {
        $this->dbCore = $dbCore;
        $this->queryBuilder = $queryBuilder;
        $this->f = $f;
    }

    /**
     * Read the export in keyset pages of this many redirects, so memory holds
     * one page however large the redirects table is.
     */
    const EXPORT_READ_BATCH_SIZE = 1000;

    /**
     * Hand the export rows back one at a time, read through wpdb in keyset
     * pages (getRedirectsExportPage.sql: redirects after the last id read, in id
     * order, one page at a time). The rows are raw (getRedirectsExportPage.sql
     * columns, without the keyset id); deciding where each exported redirect
     * points is Core's job (ABJ404_Solution_RedirectExportDestination).
     *
     * The first page is read here, before any row is handed out, so a query
     * that cannot run (WP_Error) is distinguishable from one that ran and
     * returned no redirects (an empty generator). A later page that cannot be
     * read throws ABJ404_Solution_ViewQueryFailureException from the
     * generator, so an export is never silently cut short.
     *
     * @return \Generator<int, array<string, mixed>>|WP_Error The database's message when the first page failed.
     */
    public function redirectsExportRows() {
        $query = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../sql/getRedirectsExportPage.sql");
        $query = $this->dbCore->doTableNameReplacements($query);

        // A table from before query_mode existed exports NULL for it. An
        // unreadable column list keeps the column, so the read itself reports
        // whatever is wrong with the table.
        $table = $this->dbCore->doTableNameReplacements('{wp_abj404_redirects}');
        $columns = array_map('strtolower', $this->dbCore->tableNameResolver()->getTableColumnNames($table));
        if ($columns !== array() && !in_array('query_mode', $columns, true)) {
            $query = str_replace('r.query_mode', 'NULL AS query_mode', $query);
        }

        $firstPage = $this->readExportPage($query, 0);
        if ($firstPage['last_error'] !== '') {
            return new WP_Error(ABJ404_Solution_RedirectExportFailure::CODE, $firstPage['last_error'], array('query' => $query));
        }
        return $this->streamExportRows($query, $firstPage['rows']);
    }

    /**
     * Yield the first page's rows, then each following page's, until a page
     * comes back short.
     *
     * @param string $query getRedirectsExportPage.sql with table names in place.
     * @param array<int, mixed> $rows The first page.
     * @return \Generator<int, array<string, mixed>>
     */
    private function streamExportRows(string $query, array $rows): \Generator {
        $afterId = 0;
        while ($rows !== array()) {
            /** @var array<int, array<string, mixed>> $rows */
            $nextAfterId = $this->greatestRedirectId($rows);
            if ($nextAfterId <= $afterId) {
                $exception = new ABJ404_Solution_ViewQueryFailureException(
                    'Redirect export keyset page did not advance past id ' . $afterId . '.',
                    array('operation' => 'redirect_export')
                );
                throw $exception;
            }
            foreach ($rows as $row) {
                unset($row['id']);
                yield $row;
            }
            if (count($rows) < self::EXPORT_READ_BATCH_SIZE) {
                return;
            }
            $afterId = $nextAfterId;
            $page = $this->readExportPage($query, $afterId);
            if ($page['last_error'] !== '') {
                // The database's message reaches the admin notice and WP-CLI
                // as the WP_Error the CSV writer makes of it.
                $exception = new ABJ404_Solution_ViewQueryFailureException(
                    $page['last_error'],
                    array('operation' => 'redirect_export', 'after_id' => $afterId)
                );
                throw $exception;
            }
            $rows = $page['rows'];
        }
    }

    /**
     * Read one page of the export through the central query handler.
     * skip_repair: a missing redirects table must be reported, never
     * recreated empty and exported as "no redirects".
     *
     * @return array{rows: array<int, mixed>, last_error: string}
     */
    private function readExportPage(string $query, int $afterId): array {
        $result = $this->dbCore->queryAndGetResults($query, array(
            'query_params' => array($afterId, self::EXPORT_READ_BATCH_SIZE),
            'skip_repair' => true,
        ));
        return ABJ404_Solution_DatabaseReadResultValidator::confirm($result, 'Redirect export page');
    }

    /** @return iterable<int, array<string, mixed>> */
    public function getRedirectsWithRegEx(?string $literalPrefix = null): iterable {
        $cached = ABJ404_Solution_RedirectsRepository::getRegexRedirectsCache();
        $disabled = ABJ404_Solution_RedirectsRepository::isRegexCacheDisabled();

        if ($cached !== null && !$disabled) {
            return $cached;
        }

        if ($disabled) {
            return $this->iterateAllRegexRedirectsInBatches(array(), $literalPrefix);
        }

        $results = $this->queryBuilder->queryRegexRedirects(ABJ404_Solution_RedirectsRepository::REGEX_CACHE_MAX_COUNT + 1);

        if (count($results) <= ABJ404_Solution_RedirectsRepository::REGEX_CACHE_MAX_COUNT) {
            ABJ404_Solution_RedirectsRepository::setRegexRedirectsCache($results);
        } else {
            ABJ404_Solution_RedirectsRepository::setRegexCacheDisabled(true);
            return $this->iterateAllRegexRedirectsInBatches($results, $literalPrefix);
        }

        return $results;
    }

    /**
     * Read regex candidates in bounded SQL pages. Reuse the leading rows from
     * the cache-threshold probe and apply any prefix only to subsequent pages.
     *
     * @param array<int, array<string, mixed>> $leadingRows
     * @return iterable<int, array<string, mixed>>
     */
    private function iterateAllRegexRedirectsInBatches(array $leadingRows, ?string $literalPrefix): iterable {
        // DESIGN-AUDIT-OK(2026-08-21, owner): A total-work cap would silently make later valid regex rules unreachable, reproducing Troy's 51-rule defect.
        // The admin-owned finite table is streamed in 250-row pages, holds bounded memory, and stops as soon as a caller finds a match.
        $afterId = $this->greatestRedirectId($leadingRows);
        foreach ($leadingRows as $row) {
            yield $row;
        }

        do {
            $page = $this->queryBuilder->queryRegexRedirectsPage(array(
                'after_id' => $afterId,
                'limit' => self::REGEX_READ_BATCH_SIZE,
                'literal_prefix' => $literalPrefix,
            ));
            if (empty($page)) {
                break;
            }

            $nextAfterId = $this->greatestRedirectId($page);
            if ($nextAfterId <= $afterId) {
                $exception = new UnexpectedValueException(
                    'Regex redirect keyset page did not advance past id ' . $afterId . '.'
                );
                throw $exception;
            }

            foreach ($page as $row) {
                yield $row;
            }
            $afterId = $nextAfterId;
        } while (count($page) === self::REGEX_READ_BATCH_SIZE);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function greatestRedirectId(array $rows): int {
        $greatestId = 0;
        foreach ($rows as $row) {
            $id = isset($row['id']) && is_scalar($row['id']) ? (int)$row['id'] : 0;
            $greatestId = max($greatestId, $id);
        }
        return $greatestId;
    }

    /**
     * Stream every enabled MANUAL redirect whose URL contains regex metacharacters.
     * Apply the metacharacter filter before pagination so a miss returns only
     * candidate rows, even on sites with hundreds of thousands of plain rules.
     *
     * @return iterable<int, array<string, mixed>>
     */
    public function getManualRedirectsWithRegexMetachars(): iterable {
        $cached = ABJ404_Solution_RedirectRegexCacheStore::manualSnapshotRows();
        if ($cached !== null) {
            foreach ($cached as $row) { yield $row; }
            return;
        }
        $version = ABJ404_Solution_RedirectRegexCacheStore::manualSnapshotVersion();
        $remembered = array();
        $afterId = 0;
        do {
            $results = $this->dbCore->queryAndGetResults($this->manualRegexPageQuery($afterId));

            $this->assertRegexQuerySucceeded($results);

            /** @var array<int, array<string, mixed>> $rows */
            $rows = is_array($results['rows'] ?? null) ? $results['rows'] : array();
            if (empty($rows)) {
                break;
            }

            $nextAfterId = $this->greatestRedirectId($rows);
            if ($nextAfterId <= $afterId) {
                $exception = new ABJ404_Solution_ViewQueryFailureException(
                    'Manual regex redirect keyset page did not advance past id ' . $afterId . '.',
                    array('operation' => 'manual_regex_lookup')
                );
                throw $exception;
            }

            foreach ($this->regexCandidatesOf($rows) as $row) {
                if ($version !== null) {
                    $remembered[] = $row;
                    if (count($remembered) > ABJ404_Solution_RedirectRegexCacheStore::MAX_COUNT) {
                        $version = null;
                        $remembered = array();
                    }
                }
                yield $row;
            }
            $afterId = $nextAfterId;
        } while (count($rows) === self::REGEX_READ_BATCH_SIZE);
        // Reaching here proves exhaustion. A match, exception or discarded
        // generator never publishes its incomplete candidate prefix.
        if ($version !== null) {
            ABJ404_Solution_RedirectRegexCacheStore::rememberManualSnapshot($remembered, $version);
        }
    }

    /**
     * The statement for one page of manual regex candidates after the given redirect id.
     *
     * A request that booted on 4.4.2 holds that release's query builder (the view read service builds one when it is
     * constructed), which has no buildManualRegexPage(), so a request that straddles an update asks it for the statement
     * 4.4.2 ran itself. Delete with 4.4.2 update support.
     */
    private function manualRegexPageQuery(int $afterId): string {
        if (method_exists($this->queryBuilder, 'buildManualRegexPage')) {
            return $this->queryBuilder->buildManualRegexPage(array(
                'after_id' => $afterId, 'limit' => self::REGEX_READ_BATCH_SIZE,
            ));
        }
        $query = "select manual_page.*, {wp_posts}.id as wp_post_id,\n " .
                "    (INSTR(`url`, '*') > 0 " .
                "      OR INSTR(`url`, '[') > 0 " .
                "      OR INSTR(`url`, ']') > 0 " .
                "      OR INSTR(`url`, '|') > 0 " .
                "      OR INSTR(`url`, '^') > 0 " .
                "      OR INSTR(`url`, '\\\\') > 0 " .
                "      OR INSTR(`url`, '{') > 0 " .
                "      OR INSTR(`url`, '}') > 0) as _abj404_regex_metachars\n ";
        // allow-unbounded-select: keyset page; the next string appends "limit REGEX_READ_BATCH_SIZE" to the inner select (the LIMIT lands in a separate concatenated string than SELECT/FROM)
        $query .= "from (\n " .
                "select * from {wp_abj404_redirects}\n " .
                "where status = " . ABJ404_STATUS_MANUAL . " \n " .
                "     and disabled = 0";
        return $query . "\n " .
                "     and {wp_abj404_redirects}.id > " . $afterId . " \n " .
                " order by {wp_abj404_redirects}.id asc \n " .
                " limit " . self::REGEX_READ_BATCH_SIZE . "\n " .
                ") as manual_page\n " .
                "left outer join {wp_posts} \n " .
                "  on manual_page.final_dest = {wp_posts}.id \n " .
                // final_dest is a post id only for a post redirect; a term id otherwise.
                "  and manual_page.type = " . ABJ404_TYPE_POST . " \n " .
                "order by manual_page.id asc";
    }

    /**
     * The rows of a manual regex page that are candidates. The current page statement returns only candidates. The 4.4.2
     * statement (see manualRegexPageQuery()) returned every manual row of the page with a flag column that says whether
     * the URL holds a regex metacharacter, so a row that carries the flag is kept only when it is set, and the flag is
     * removed: either way the caller gets the same rows. Delete with 4.4.2 update support.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function regexCandidatesOf(array $rows): array {
        $candidates = array();
        foreach ($rows as $row) {
            if (array_key_exists('_abj404_regex_metachars', $row)) {
                if (empty($row['_abj404_regex_metachars'])) {
                    continue;
                }
                unset($row['_abj404_regex_metachars']);
            }
            $candidates[] = $row;
        }
        return $candidates;
    }

    /** @param array<string,mixed> $results */
    private function assertRegexQuerySucceeded(array $results): void {
        $error = isset($results['last_error']) && is_string($results['last_error']) ? trim($results['last_error']) : '';
        if ($error !== '' || !array_key_exists('query_succeeded', $results) || $results['query_succeeded'] !== true
            || (array_key_exists('timed_out', $results) && $results['timed_out'] !== false)) {
            $exception = new ABJ404_Solution_ViewQueryFailureException(
                $error !== '' ? $error : 'Manual regex lookup did not confirm query success.',
                array('operation' => 'manual_regex_lookup')
            );
            throw $exception;
        }
    }

    /**
     * @param array<int, string> $postIDs
     * @return array<int, mixed>
     */
    public function getExtraDataToPermalinkSuggestions(array $postIDs): array {
        $postIDs = array_map('absint', $postIDs);
        $postIDJoined = implode(', ', $postIDs);

        $query = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../sql/getAdditionalPostData.sql");
        // Expand table names and constants on the TEMPLATE, then bind the ids last (no token pass
        // may run over bound data).
        $query = $this->dbCore->doTableNameReplacements($query);
        $query = $this->f->replaceKnownConstants($query);
        $query = $this->f->str_replace('{IDS_TO_INCLUDE}', $postIDJoined, $query);

        $results = $this->dbCore->queryAndGetResults($query);

        /** @var array<int, mixed> $rows */
        $rows = is_array($results['rows']) ? $results['rows'] : array();
        return $rows;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectsBulkReader::class);
}
