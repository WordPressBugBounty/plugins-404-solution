<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: covered by tests/ContentRepositoryDecompositionTest.php through ContentRepository facade entry points.

/**
 * Owns reads and writes for spelling cache rows.
 */
class ABJ404_Solution_SpellingCacheRepository {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Functions */
    private $f;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Functions $functions
     */
    public function __construct(ABJ404_Solution_DatabaseCore $dbCore, $functions) {
        $this->dbCore = $dbCore;
        $this->f = $functions;
    }

    /**
     * Store the candidate list a match computed. One row is kept per requested URL and scope, so the
     * automatic redirect, the 404 page's suggestions and the admin screen each keep their own answer.
     *
     * @param string $requestedURLRaw
     * @param mixed $returnValue
     * @param ABJ404_Solution_SpellingMatchScope|null $scope The kinds of content the match looked at. Through 4.4.2 a row
     *     had no scope, and a request that runs while the plugin updates can still hold that release's caller, which
     *     passes none. A result with no scope would answer a reader of any scope, so nothing is stored for it.
     * @return void
     */
    public function storeSpellingPermalinksToCache(string $requestedURLRaw, $returnValue,
            ?ABJ404_Solution_SpellingMatchScope $scope = null): void {
        if ($scope === null) {
            return;
        }
        $query = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../sql/insertSpellingCacheForScope.sql");

        $cleanURL = $this->f->sanitizeInvalidUTF8($requestedURLRaw);
        $jsonEncoded = json_encode($returnValue);
        $matchData = is_string($jsonEncoded) ? $jsonEncoded : '';

        // The URL is visitor-chosen and the match data is built from post slugs. Both are
        // bound by the executor AFTER its {wp_...} token pass, so a token in either one
        // reaches the table as written. The template's last placeholder is the update clause.
        $this->dbCore->queryAndGetResults($query,
            array('query_params' => array($cleanURL, $matchData, $scope->key(), $matchData)));
    }

    /**
     * @cache-write-audit: opt-out -- spelling_cache is itself the cache;
     * SpellChecker recomputes lookups on demand from {wp_abj404_redirects}
     * and {wp_abj404_permalink_cache}, neither of which derives a transient
     * from spelling_cache rows.
     *
     * @param string $requestedURLRaw
     * @param ABJ404_Solution_SpellingMatchScope|null $scope Only the row stored for this scope is returned. A caller
     *     that names none (the previous release's, in a request that runs while the plugin updates) is given a miss.
     * @return mixed
     */
    public function getSpellingPermalinksFromCache(string $requestedURLRaw, ?ABJ404_Solution_SpellingMatchScope $scope = null) {
        if ($scope === null) {
            return array();
        }
        $requestedURLRaw = $this->f->sanitizeInvalidUTF8($requestedURLRaw);
        // allow-unbounded-select: single-row equality lookup (where url = one exact value and match_scope = one scope key); returns at most the one cache row for that URL and scope
        $query = "select id, url, matchdata from {wp_abj404_spelling_cache} where url = %s and match_scope = %s";
        $results = $this->dbCore->queryAndGetResults($query,
            array('query_params' => array($requestedURLRaw, $scope->key())));

        $rows = is_array($results['rows']) ? $results['rows'] : array();

        if (empty($rows)) {
            return array();
        }

        $row = is_array($rows[0] ?? null) ? $rows[0] : array();
        $json = isset($row['matchdata']) && is_string($row['matchdata']) ? $row['matchdata'] : '';
        $returnValue = json_decode($json, true);

        return $returnValue;
    }

    /**
     * Empty the spelling cache so the next suggestion request rebuilds it. The database error is already logged by
     * queryAndGetResults(); it is returned as well so a caller that tells a person "cleared" can say "not cleared".
     * A caller that only invalidates after a content change may ignore it: a cache left in place is the stale cache
     * it was already holding.
     *
     * @return string Empty when the table was emptied; otherwise the database's own error text.
     */
    public function deleteSpellingCache(): string {
        // @cache-write-audit: opt-out - spelling cache table is itself the cache being invalidated.
        $query = "truncate table {wp_abj404_spelling_cache}";
        return ABJ404_Solution_DatabaseMutationResultValidator::errorOf(
            $this->dbCore->queryAndGetResults($query),
            'The spelling cache truncate did not confirm success.'
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SpellingCacheRepository::class);
}
