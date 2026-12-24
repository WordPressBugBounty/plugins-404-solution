<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// Backward-compat: legacy tests/code do `require_once NGramFilter.php`
// and expect every collaborator class to be available.
require_once __DIR__ . '/NGramExtractor.php';
require_once __DIR__ . '/NGramSimilarity.php';
require_once __DIR__ . '/NGramCacheRepository.php';
require_once __DIR__ . '/NGramOverlapScanner.php';
require_once __DIR__ . '/NGramCoveragePolicy.php';
require_once __DIR__ . '/NGramRebuilder.php';
require_once __DIR__ . '/NGramUsageTelemetry.php';
require_once __DIR__ . '/NGramFilterCollaboratorResolver.php';

/**
 * Candidate selection orchestrator: maps a 404 URL to a ranked subset of
 * cached pages worth Levenshtein-comparing.
 *
 * After i804 this class composes single-responsibility collaborators rather
 * than holding their logic inline. The orchestration shape here is:
 *
 *  1. Extractor: char N-grams from the 404 URL.
 *  2. CoveragePolicy: gates whether the cache is trustworthy this request.
 *  3. CacheRepository: full load for small caches.
 *  4. Similarity: Dice coefficient per candidate.
 *  5. Sort + cap.
 *  6. UsageTelemetry: rolling counters for admin diagnostics.
 *
 * Caches above CACHE_LOAD_LIMIT rows skip steps 3-5: OverlapScanner reads the
 * whole ngram_count window in bounded chunks and returns the ranked matches.
 *
 * Service name remains `ngram_filter` for backward compatibility; production
 * callers that only need a specific collaborator (e.g. ContentRepository
 * invalidating coverage caches) wire to the new services directly.
 */
class ABJ404_Solution_NGramFilter {

    // Constants forwarded from the new collaborators for backward compat
    // with callers (and tests) that reference NGramFilter::CONST_NAME.
    const COVERAGE_RATIO_CACHE_TTL = ABJ404_Solution_NGramCoveragePolicy::COVERAGE_RATIO_CACHE_TTL;
    const COVERAGE_VERSION_TTL = ABJ404_Solution_NGramCoveragePolicy::COVERAGE_VERSION_TTL;
    const COVERAGE_VERSION_KEY = ABJ404_Solution_NGramCoveragePolicy::COVERAGE_VERSION_KEY;
    const COVERAGE_RATIO_KEY = ABJ404_Solution_NGramCoveragePolicy::COVERAGE_RATIO_KEY;
    const CACHE_LOAD_LIMIT = ABJ404_Solution_NGramCacheRepository::CACHE_LOAD_LIMIT;

    /** @var self|null */
    private static $instance = null;
    /**
     * Test seam: install or clear the cached singleton instance without
     * private-field reflection. Pass null to reset between tests; pass a
     * configured instance (or double) to install it. Mirrors the setInstance()
     * contract on DataAccess / PluginLogic (M105 singleton-reset seam).
     *
     * @param self|null $instance
     * @return void
     */
    public static function setInstance($instance) {
        self::$instance = $instance;
    }


    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_NGramExtractor */
    private $extractor;

    /** @var ABJ404_Solution_NGramSimilarity */
    private $similarity;

    /** @var ABJ404_Solution_NGramCacheRepository */
    private $repo;

    /** @var ABJ404_Solution_NGramOverlapScanner */
    private $scanner;

    /** @var ABJ404_Solution_NGramCoveragePolicy */
    private $coveragePolicy;

    /** @var ABJ404_Solution_NGramUsageTelemetry */
    private $telemetry;

    /**
     * Constructor with dependency injection.
     *
     * Legacy three-arg form (dbCore, logging, functions) is preserved so
     * pre-i804 ServiceContainer wiring and test fixtures don't break; in
     * that mode the collaborators are resolved from ABJ404_Solution_ServiceLocator::get(). Tests
     * needing isolation pass all six explicitly.
     *
     * @param ABJ404_Solution_DatabaseCore|null $dbCore Legacy; unused if all collaborators are passed.
     * @param ABJ404_Solution_Logging|null $logging
     * @param ABJ404_Solution_Functions|null $functions
     * @param ABJ404_Solution_NGramExtractor|null $extractor
     * @param ABJ404_Solution_NGramSimilarity|null $similarity
     * @param ABJ404_Solution_NGramCacheRepository|null $repo
     * @param ABJ404_Solution_NGramCoveragePolicy|null $coveragePolicy
     * @param ABJ404_Solution_NGramUsageTelemetry|null $telemetry
     */
    public function __construct(
        $dbCore = null,
        $logging = null,
        $functions = null,
        $extractor = null,
        $similarity = null,
        $repo = null,
        $coveragePolicy = null,
        $telemetry = null
    ) {
        $loggingResolved = $logging !== null ? $logging : ABJ404_Solution_ServiceLocator::get('logging');
        $functionsResolved = $functions !== null ? $functions : ABJ404_Solution_ServiceLocator::get('functions');
        if (!$loggingResolved instanceof ABJ404_Solution_Logging) {
            throw new RuntimeException('NGramFilter requires a Logging instance.');
        }
        if (!$functionsResolved instanceof ABJ404_Solution_Functions) {
            throw new RuntimeException('NGramFilter requires a Functions instance.');
        }
        $this->logger = $loggingResolved;
        $this->f = $functionsResolved;

        // Collaborators: prefer the explicit arg, then the container-registered
        // instance, then a direct instantiation for unit-test contexts that
        // load NGramFilter standalone without bootstrap. The new collaborators
        // are pure composition over $dbCore/$logger/$f already, so direct
        // construction is equivalent.
        $this->extractor = ABJ404_Solution_NGramFilterCollaboratorResolver::resolveExtractor($extractor, $this->f, $this->logger);
        $this->similarity = ABJ404_Solution_NGramFilterCollaboratorResolver::resolveSimilarity($similarity);
        $this->repo = ABJ404_Solution_NGramFilterCollaboratorResolver::resolveRepo($repo, $dbCore, $this->logger);
        $this->scanner = new ABJ404_Solution_NGramOverlapScanner($this->repo, $this->similarity, $this->logger);
        $this->coveragePolicy = ABJ404_Solution_NGramFilterCollaboratorResolver::resolveCoveragePolicy($coveragePolicy, $dbCore);
        $this->telemetry = ABJ404_Solution_NGramFilterCollaboratorResolver::resolveTelemetry($telemetry);
    }

    /** @return self */
    public static function getInstance() {
        if (self::$instance == null) {
            self::$instance = new ABJ404_Solution_NGramFilter();
        }
        return self::$instance;
    }

    /**
     * Find pages similar to a 404 URL using N-gram filtering.
     *
     * Main entry point called by SpellLevenshteinEngine. Returns associative
     * array of [pageId => similarity_score] sorted descending.
     *
     * @param string $url404
     * @param float $minSimilarity Minimum Dice coefficient (default 0.4)
     * @param int $maxCandidates Maximum candidates to return (default 100)
     * @return array<int, float>
     */
    public function findSimilarPages($url404, $minSimilarity = 0.4, $maxCandidates = 100) {
        return $this->findSimilar($url404, $minSimilarity, $maxCandidates, null);
    }

    /**
     * Find taxonomy terms (categories or tags) similar to a 404 URL using the
     * same N-gram filtering posts use, but restricted to a single cache type
     * so post ids never collide with term ids.
     *
     * Returns [termId => similarity_score] sorted descending. The caller
     * (SpellSuggestionScorer / CategoryTagMatchingEngine) is responsible for
     * only invoking this when the term coverage policy reports the type's
     * cache is trustworthy; on a cold cache it falls back to the full
     * getPublishedCategories()/getPublishedTags() scan.
     *
     * @param string $url404
     * @param string $type Cache type to restrict to: 'category' or 'tag'.
     * @param float $minSimilarity Minimum Dice coefficient.
     * @param int $maxCandidates Maximum candidates to return.
     * @return array<int, float>
     */
    public function findSimilarTermIds($url404, $type, $minSimilarity = 0.4, $maxCandidates = 100) {
        return $this->findSimilar($url404, $minSimilarity, $maxCandidates, (string)$type);
    }

    /**
     * Shared candidate-selection pipeline for both the all-types post path
     * (type=null) and the single-type term path (type='category'|'tag').
     *
     * @param string $url404
     * @param float $minSimilarity
     * @param int $maxCandidates
     * @param string|null $type Null = historical all-types scan (posts).
     * @return array<int, float>
     */
    private function findSimilar($url404, $minSimilarity, $maxCandidates, $type) {
        $budget = ABJ404_Solution_MatchingTimeBudget::current();
        $startTime = ABJ404_Solution_ServiceLocator::clock()->nowFloat();

        $url404Normalized = $this->f->strtolower(trim($url404));
        $queryNGrams = $this->extractor->extractNGrams($url404Normalized);
        $queryCombinedCount = count($queryNGrams['bi']) + count($queryNGrams['tri']);

        if ($queryCombinedCount == 0) {
            $this->logger->debugMessage("Search term too short for N-gram filtering: '{$url404}'");
            return [];
        }

        $totalCount = ($type !== null) ? $this->repo->getCacheCountForType($type) : $this->repo->getCacheCount();

        if ($totalCount == 0) {
            $this->logger->debugMessage("N-gram cache is empty" . ($type !== null ? " for type '{$type}'." : "."));

            // Only the all-types (post) path schedules a rebuild on an empty
            // cache. The term path is gated upstream by the coverage policy
            // and falls back to a full taxonomy scan when cold, so it must not
            // trigger rebuild scheduling here.
            if ($type === null) {
                $this->scheduleRebuildIfNeeded();
            }

            return [];
        }

        // 40% tolerance window around query's ngram count
        $minCount = max(1, (int)($queryCombinedCount * 0.4));
        $maxCount = (int)($queryCombinedCount * 2.5);

        if ($totalCount > ABJ404_Solution_NGramCacheRepository::CACHE_LOAD_LIMIT) {
            $this->logger->debugMessage("Scanning the count window of {$totalCount} entries in bounded chunks");
            $scan = $this->scanner->scan(
                ABJ404_Solution_NGramCountRangeQuery::fromArray(array(
                    'minCount' => $minCount,
                    'maxCount' => $maxCount,
                    'limit' => ABJ404_Solution_NGramCacheRepository::CACHE_LOAD_LIMIT,
                    'type' => $type,
                )),
                array_merge($queryNGrams['bi'], $queryNGrams['tri']),
                (float)$minSimilarity,
                (int)$maxCandidates,
                $budget
            );
            $similarities = $scan['matches'];
            $examined = $scan['examined'];
        } else {
            $cachedPages = $this->repo->getAllCachedNGrams($type, $budget);
            if (empty($cachedPages)) {
                $this->logger->debugMessage("No matching candidates after filtering.");
                return [];
            }
            $similarities = $this->scoreCachedRows($cachedPages, $queryNGrams, $queryCombinedCount, $minSimilarity);
            arsort($similarities);
            if (count($similarities) > $maxCandidates) {
                $similarities = array_slice($similarities, 0, $maxCandidates, true);
            }
            $examined = count($cachedPages);
        }

        $duration = (ABJ404_Solution_ServiceLocator::clock()->nowFloat() - $startTime) * 1000;

        $this->logger->debugMessage(sprintf(
            "N-gram filtering: %d total, %d examined -> %d candidates (>=%.2f similarity) in %.2fms",
            $totalCount,
            $examined,
            count($similarities),
            $minSimilarity,
            $duration
        ));

        $this->telemetry->trackNGramUsage($totalCount, $examined, count($similarities), $duration);

        return $similarities;
    }

    /**
     * Per-row Dice scoring loop shared by the post and term paths.
     *
     * @param array<int, mixed> $cachedPages Rows from the cache repository (ngrams already decoded).
     * @param array{bi: array<int, string>, tri: array<int, string>} $queryNGrams
     * @param int $queryCombinedCount
     * @param float $minSimilarity
     * @return array<int, float> [id => similarity]
     */
    private function scoreCachedRows(array $cachedPages, array $queryNGrams, $queryCombinedCount, $minSimilarity) {
        $budget = ABJ404_Solution_MatchingTimeBudget::current();
        $similarities = [];
        $i = 0;
        foreach ($cachedPages as $page) {
            if ($i % 100 === 0 && $budget !== null
                && ($budget->isExhausted() || !$budget->hasTimeFor(0.05))) {
                $budget->markExhausted();
                $this->logger->debugMessage("N-gram scoring: time budget exhausted after {$i} rows, returning no candidates");
                return [];
            }
            $i++;
            if (!is_array($page)) {
                continue;
            }
            $pageId = isset($page['id']) ? $page['id'] : null;
            $pageNGrams = isset($page['ngrams']) ? $page['ngrams'] : null;

            // Quick optimization: skip if N-gram counts differ too much.
            // Redundant for filtered queries; preserved for unfiltered path.
            $pageNgramCountRaw = isset($page['ngram_count']) ? $page['ngram_count'] : 0;
            $pageCombinedCount = is_scalar($pageNgramCountRaw) ? (int)$pageNgramCountRaw : 0;
            $commonUpperBound = min($queryCombinedCount, $pageCombinedCount);
            $diceUpperBound = (2 * $commonUpperBound) / max(1, $queryCombinedCount + $pageCombinedCount);
            if ($diceUpperBound < $minSimilarity) {
                continue;
            }

            /** @var array{bi?: array<int, string>, tri?: array<int, string>} $pageNGramsTyped */
            $pageNGramsTyped = is_array($pageNGrams) ? $pageNGrams : array();
            $sim = $this->similarity->diceCoefficient($queryNGrams, $pageNGramsTyped);

            if ($sim >= $minSimilarity) {
                $similarities[$pageId] = $sim;
            }
        }
        return $similarities;
    }

    /**
     * Schedule a background N-gram rebuild when the all-types cache is empty
     * and not already initialized. Multisite-aware init check so
     * network-activated installs read get_site_option on frontend dispatch.
     *
     * @return void
     */
    private function scheduleRebuildIfNeeded() {
        if (!$this->coveragePolicy->isCacheInitialized()) {
            try {
                $dbUpgrades = ABJ404_Solution_ServiceLocator::get('database_upgrades');
                $dbUpgrades->components()->nGramUpgrade()->scheduleNGramCacheRebuild();
                $this->logger->infoMessage("Empty N-gram cache detected during 404 request. Scheduled background rebuild.");
            } catch (Exception $e) {
                $this->logger->errorMessage("Failed to schedule N-gram cache rebuild: " . $e->getMessage());
            }
        } else {
            $this->logger->debugMessage("N-gram cache rebuild already initialized or scheduled.");
        }
    }

    /**
     * Convenience predicate for SpellLevenshteinEngine.
     *
     * @return bool
     */
    public function isCachePopulated() {
        return $this->repo->getCacheCount() > 0;
    }

    // Legacy compatibility methods for external/test callers that still
    // subclass or hold the historical filter service.

    /**
     * @param string $url
     * @param array<int, int> $ngramSizes
     * @return array{bi: array<int, string>, tri: array<int, string>}
     */
    public function extractNGrams($url, $ngramSizes = [2, 3]) {
        return $this->extractor->extractNGrams($url, $ngramSizes);
    }

    /**
     * @param array{bi?: array<int, string>, tri?: array<int, string>} $ngrams1
     * @param array{bi?: array<int, string>, tri?: array<int, string>} $ngrams2
     * @return float
     */
    public function diceCoefficient($ngrams1, $ngrams2) {
        return $this->similarity->diceCoefficient($ngrams1, $ngrams2);
    }

    /**
     * @param int $pageId
     * @param string $url
     * @param string $urlNormalized
     * @param array<string, mixed> $ngrams
     * @param string $type
     * @param bool $skipInvalidation
     * @return bool
     */
    public function storeNGrams($pageId, $url, $urlNormalized, $ngrams, $type = 'post', $skipInvalidation = false) {
        return $this->repo->storeNGrams($pageId, $url, $urlNormalized, $ngrams, $type, $skipInvalidation);
    }

    /**
     * @param int $pageId
     * @param string $type
     * @return array{bi: array<int, string>, tri: array<int, string>}|null
     */
    public function getNGramsForPage($pageId, $type = 'post') {
        return $this->repo->getNGramsForPage($pageId, $type);
    }

    /** @return array<int, array<string, mixed>> */
    public function getAllCachedNGrams() {
        return $this->repo->getAllCachedNGrams();
    }

    /**
     * @param int $pageId
     * @param string $type
     * @return bool
     */
    public function invalidatePage($pageId, $type = 'post') {
        return $this->repo->invalidatePage($pageId, $type);
    }

    /** @return int */
    public function getCacheCount() {
        return $this->repo->getCacheCount();
    }

    /** @return bool Whether missing page entries make post prefiltering unsafe. */
    public function hasUnindexedPermalinks(): bool {
        return $this->coveragePolicy->hasUnindexedPermalinks();
    }

    /**
     * @param string $type
     * @return int
     */
    public function getCacheCountForType($type) {
        return $this->repo->getCacheCountForType((string)$type);
    }

    /** @return array<string, mixed> */
    public function getCacheStats() {
        return $this->repo->getCacheStats();
    }

    /** @return void */
    public function invalidateCoverageCaches() {
        $this->coveragePolicy->invalidateCoverageCaches();
        $this->repo->resetMemo();
    }

    /** @return bool */
    public function isCacheInitialized() {
        return $this->coveragePolicy->isCacheInitialized();
    }

    /** @return float */
    public function getCacheCoverageRatio() {
        return $this->coveragePolicy->getCacheCoverageRatio();
    }

    /**
     * @param int $batchSize
     * @param int $lastId
     * @return array{processed: int, success: int, failed: int, last_id: int}
     */
    public function rebuildCache($batchSize = 100, $lastId = 0) {
        return $this->rebuilder()->rebuildCache($batchSize, $lastId);
    }

    /**
     * @param array<int, int> $pageIds
     * @return array{processed: int, success: int, failed: int}
     */
    public function updateNGramsForPages($pageIds, ?float $deadline = null) {
        return $deadline === null
            ? $this->rebuilder()->updateNGramsForPages($pageIds)
            : $this->rebuilder()->updateNGramsForPages($pageIds, $deadline);
    }

    /** @return array<string, mixed> */
    public function getUsageStats() {
        return $this->telemetry->getUsageStats();
    }

    /**
     * Lazy rebuilder accessor. Rebuilder isn't part of the constructor
     * collaborator list (it's an orchestration-time helper rather than a
     * findSimilarPages dependency); resolved through the container when a
     * facade caller needs it.
     *
     * @return ABJ404_Solution_NGramRebuilder
     */
    private function rebuilder() {
        return ABJ404_Solution_NGramFilterCollaboratorResolver::resolveRebuilder(
            $this->logger, $this->f, $this->extractor, $this->repo, $this->coveragePolicy
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramFilter::class);
}
