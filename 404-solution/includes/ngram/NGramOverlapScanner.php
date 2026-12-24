<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Finds every cached page in an ngram_count window whose Dice similarity to a
 * query reaches a threshold, for caches too large to load into memory.
 *
 * The scan reads the window in primary-key order, one bounded chunk per
 * statement ({@see ABJ404_Solution_NGramCacheRepository::readWindowChunk()}),
 * and scores each row from its URL text
 * ({@see ABJ404_Solution_NGramSimilarity::similarityFromText()}). Because the
 * window bounds, not a sample, decide which rows are read, an above-threshold
 * page is never left out by an unrelated cohort of rows whose gram count is
 * nearer the query's (the previous count-proximity sample did exactly that on
 * a 33,004-permalink site).
 *
 * The scan checks an armed request budget between chunks. If time runs out,
 * a required method is unavailable, or a chunk read fails, the scan stops
 * and returns what it found. It marks an armed budget exhausted so callers
 * can distinguish an incomplete scan from a completed search with no match.
 */
class ABJ404_Solution_NGramOverlapScanner {

    /** Minimum seconds that must remain to start another chunk. Matches the
     * other n-gram loops (NGramFilter::scoreCachedRows, the Levenshtein scan). */
    const MIN_SECONDS_PER_CHUNK = 0.05;

    /** Matches kept in memory before pruning back to the cap. */
    const PRUNE_FACTOR = 4;

    /** @var ABJ404_Solution_NGramCacheRepository */
    private $repo;

    /** @var ABJ404_Solution_NGramSimilarity */
    private $similarity;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_NGramCacheRepository $repo
     * @param ABJ404_Solution_NGramSimilarity $similarity
     * @param ABJ404_Solution_Logging $logger
     */
    public function __construct($repo, $similarity, $logger) {
        $this->repo = $repo;
        $this->similarity = $similarity;
        $this->logger = $logger;
    }

    /**
     * Scan one count window for pages similar to the query.
     *
     * 'matches' maps id to Dice similarity, best first; equal similarities
     * order by ascending id, so the shortlist does not depend on scan chunking
     * or on the PHP sort's stability. An id present under two types keeps its
     * best similarity. At most $maxCandidates are returned.
     *
     * @param ABJ404_Solution_NGramCountRangeQuery $window Count range, chunk size and optional type.
     * @param array<int, string> $queryGrams Deduplicated bigrams and trigrams of the query.
     * @param float $minSimilarity Minimum Dice coefficient.
     * @param int $maxCandidates Maximum matches to return.
     * @param ABJ404_Solution_MatchingTimeBudget|null $budget Request budget, or null for an unbounded scan.
     * @return array{matches: array<int, float>, examined: int}
     */
    public function scan(
        ABJ404_Solution_NGramCountRangeQuery $window,
        array $queryGrams,
        float $minSimilarity,
        int $maxCandidates,
        ?ABJ404_Solution_MatchingTimeBudget $budget
    ): array {
        // A request spanning an update may retain either collaborator from the released class definitions.
        if (!is_callable([$this->repo, 'readWindowChunk']) || !is_callable([$this->similarity, 'similarityFromText'])) {
            if ($budget !== null) {
                $budget->markExhausted();
            }
            $this->logger->warn('N-gram window scan deferred: the loaded classes lack a required window read or text scoring method.');
            return ['matches' => [], 'examined' => 0];
        }

        $matches = [];
        $examined = 0;
        $after = null;
        do {
            if ($budget !== null && ($budget->isExhausted() || !$budget->hasTimeFor(self::MIN_SECONDS_PER_CHUNK))) {
                $budget->markExhausted();
                $this->logger->debugMessage("N-gram window scan: time budget exhausted after {$examined} rows, scan is incomplete");
                break;
            }
            $chunk = $this->repo->readWindowChunk($window, $after);
            if (!$chunk['succeeded']) {
                if ($budget !== null) {
                    $budget->markExhausted();
                }
                $this->logger->debugMessage("N-gram window scan: read failed after {$examined} rows, scan is incomplete");
                break;
            }
            $rows = $chunk['rows'];
            foreach ($rows as $row) {
                $examined++;
                if (is_array($row)) {
                    $this->scoreRow($row, $queryGrams, $minSimilarity, $matches);
                }
            }
            if (count($matches) > $maxCandidates * self::PRUNE_FACTOR) {
                $matches = $this->best($matches, $maxCandidates);
            }
            $after = $this->cursorAfter($rows);
        } while ($after !== null && count($rows) >= $window->limit());

        return ['matches' => $this->best($matches, $maxCandidates), 'examined' => $examined];
    }

    /**
     * The keyset cursor that resumes after the last row of a chunk, or null
     * when the chunk is empty or its last row carries no usable key.
     *
     * @param array<int, mixed> $rows A readWindowChunk() chunk.
     * @return array{id: int, type: string}|null
     */
    private function cursorAfter(array $rows): ?array {
        $last = end($rows);
        if (!is_array($last) || !isset($last['id'], $last['type']) || !is_scalar($last['id']) || !is_scalar($last['type'])) {
            return null;
        }
        return ['id' => (int)$last['id'], 'type' => (string)$last['type']];
    }

    /**
     * @param array<mixed> $row A readWindowChunk() row.
     * @param array<int, string> $queryGrams
     * @param float $minSimilarity
     * @param array<int, float> $matches Updated in place.
     * @return void
     */
    private function scoreRow(array $row, array $queryGrams, float $minSimilarity, array &$matches): void {
        $text = isset($row['url_normalized']) && is_string($row['url_normalized']) ? $row['url_normalized'] : '';
        $count = isset($row['ngram_count']) && is_scalar($row['ngram_count']) ? (int)$row['ngram_count'] : 0;
        // abj404-update-window-unreachable: the window scan returns before scoring unless both collaborators declare the method
        $similarity = $this->similarity->similarityFromText($queryGrams, $text, $count, $minSimilarity);
        if ($similarity === null) {
            return;
        }
        $id = isset($row['id']) && is_scalar($row['id']) ? (int)$row['id'] : 0;
        if (!isset($matches[$id]) || $similarity > $matches[$id]) {
            $matches[$id] = $similarity;
        }
    }

    /**
     * The top $limit matches, similarity descending then id ascending.
     *
     * @param array<int, float> $matches
     * @param int $limit
     * @return array<int, float>
     */
    private function best(array $matches, int $limit): array {
        uksort($matches, static function ($idA, $idB) use ($matches): int {
            return [$matches[$idB], $idA] <=> [$matches[$idA], $idB];
        });
        return array_slice($matches, 0, max(0, $limit), true);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramOverlapScanner::class);
}
