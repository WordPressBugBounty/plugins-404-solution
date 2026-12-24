<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * N-gram set similarity primitives.
 *
 * Owns the Dice coefficient (set-overlap similarity), both from decoded gram
 * sets and from a stored URL's text. Pure computation; no I/O.
 *
 * Used by NGramFilter during candidate selection and by
 * NGramOverlapScanner for the large-cache window scan. Algorithm tests
 * exercise these directly.
 */
class ABJ404_Solution_NGramSimilarity {

    /**
     * Compute Dice coefficient similarity between two N-gram sets.
     *
     * Dice coefficient: 2 * |intersection| / (|set1| + |set2|)
     * Range: 0.0 (no overlap) to 1.0 (identical).
     *
     * Threshold correlation:
     * - 0.4 = ~30% edit distance (recommended)
     * - 0.5 = ~20% edit distance
     * - 0.6 = ~10% edit distance
     *
     * @param array{bi?: array<int, string>, tri?: array<int, string>} $ngrams1
     * @param array{bi?: array<int, string>, tri?: array<int, string>} $ngrams2
     * @return float Similarity score 0.0 to 1.0
     */
    public function diceCoefficient($ngrams1, $ngrams2) {
        $set1 = array_merge(
            isset($ngrams1['bi']) ? $ngrams1['bi'] : [],
            isset($ngrams1['tri']) ? $ngrams1['tri'] : []
        );
        $set2 = array_merge(
            isset($ngrams2['bi']) ? $ngrams2['bi'] : [],
            isset($ngrams2['tri']) ? $ngrams2['tri'] : []
        );

        if (empty($set1) || empty($set2)) {
            return 0.0;
        }

        $set1 = array_flip($set1);
        $set2 = array_flip($set2);

        $intersection = count(array_intersect_key($set1, $set2));

        // Defensive: empty() check above should guarantee denominator > 0.
        $denominator = count($set1) + count($set2);
        return ($denominator > 0) ? (2.0 * $intersection) / $denominator : 0.0;
    }

    /**
     * Dice similarity between a query gram set and a stored URL, computed from
     * the URL text instead of its decoded gram JSON.
     *
     * Every stored gram set is extracted from its row's url_normalized (the
     * two columns are written together by NGramCacheRepository::storeNGrams()),
     * so a query gram belongs to the stored set exactly when it occurs in that
     * text. Substring tests over a short string are far cheaper than decoding
     * and intersecting a JSON gram list, which is what lets a whole candidate
     * window be scanned inside a request budget.
     *
     * Returns the same value diceCoefficient() gives for the decoded sets,
     * except that a URL longer than the extractor's truncation limit may count
     * a gram found only past that limit, which can only add a candidate, never
     * drop one.
     *
     * @param array<int, string> $queryGrams Deduplicated bigrams and trigrams of the query.
     * @param string $text The row's url_normalized.
     * @param int $storedGramCount The row's ngram_count (stored bigrams plus trigrams).
     * @param float $minSimilarity Minimum Dice coefficient to report.
     * @return float|null The similarity when it reaches $minSimilarity, otherwise null.
     */
    public function similarityFromText(array $queryGrams, string $text, int $storedGramCount, float $minSimilarity): ?float {
        $queryCount = count($queryGrams);
        if ($queryCount === 0 || $storedGramCount <= 0) {
            return null;
        }
        $denominator = $queryCount + $storedGramCount;

        // Dice >= t needs at least t * (q + p) / 2 shared grams; stop counting
        // once even a hit on every remaining gram could not reach that.
        $needed = $minSimilarity * $denominator / 2 - 1.0E-9;
        if ($needed > min($queryCount, $storedGramCount)) {
            return null;
        }
        $shared = 0;
        $remaining = $queryCount;
        foreach ($queryGrams as $gram) {
            $remaining--;
            if (strpos($text, $gram) !== false) {
                $shared++;
            } elseif ($shared + $remaining < $needed) {
                return null;
            }
        }

        $similarity = (2.0 * min($shared, $storedGramCount)) / $denominator;
        return $similarity >= $minSimilarity ? $similarity : null;
    }

    /**
     * Upgrade-only: 4.4.2's repository, still in memory during an update. Its next call (decodeFilteredRows) discards
     * the rows, so their order does not matter. Delete with 4.4.2 update support.
     *
     * @param array<int, mixed> $below
     * @param array<int, mixed> $above
     * @param int $targetNgramCount
     * @param int $limit
     * @return array<int, mixed>
     */
    public function mergeByProximity($below, $above, $targetNgramCount, $limit): array {
        return array_slice(array_merge($below, $above), 0, $limit);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramSimilarity::class);
}
