<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Decodes stored N-gram JSON at the cache read boundary.
 *
 * Full-cache inspection preserves malformed blobs as null and honors the
 * matching time budget, discarding partial results when it is exhausted.
 * No queries or cache writes belong here.
 */
class ABJ404_Solution_NGramCacheRowDecoder {

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @param ABJ404_Solution_Logging $logger Receives corrupt-data and budget diagnostics. */
    public function __construct($logger) {
        $this->logger = $logger;
    }

    /**
     * Decode a single page's N-grams, requiring both gram collections.
     *
     * @param string $json
     * @return array{bi: array<int, string>, tri: array<int, string>}|null
     */
    public function decodePage(string $json): ?array {
        $decoded = json_decode($json, true);
        if (!$this->hasValidGramCollections($decoded)) {
            return null;
        }
        /** @var array{bi: array<int, string>, tri: array<int, string>} $decoded */
        return $decoded;
    }

    /** @param mixed $decoded Decoded cache data, with arbitrary historical array keys. */
    private function hasValidGramCollections($decoded): bool {
        if (!is_array($decoded) || !is_array($decoded['bi'] ?? null) || !is_array($decoded['tri'] ?? null)) {
            return false;
        }
        foreach (array($decoded['bi'], $decoded['tri']) as $collection) {
            foreach ($collection as $gram) {
                if (!is_string($gram)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Decode full-cache inspection rows, accepting object rows as well as arrays.
     *
     * @param array<int, mixed> $rows
     * @param ABJ404_Solution_MatchingTimeBudget|null $budget
     * @return array<int, array<string, mixed>>
     */
    public function decodeAllRows(array $rows, ?ABJ404_Solution_MatchingTimeBudget $budget = null): array {
        $output = [];
        $decoded = 0;
        foreach ($rows as $row) {
            if ($decoded % 100 === 0 && $this->decodeBudgetTripped($decoded, $budget)) {
                return [];
            }
            $decoded++;
            if (is_object($row)) {
                $row = (array) $row;
            }
            if (!is_array($row)) {
                continue;
            }
            $ngramsRaw = isset($row['ngrams']) && is_string($row['ngrams']) ? $row['ngrams'] : '';
            $row['ngrams'] = $this->decodePage($ngramsRaw);
            $output[] = $row;
        }

        return $output;
    }

    /** Shared trip check for the decode loops: a null budget never trips; true means stop and return []. */
    private function decodeBudgetTripped(int $decoded, ?ABJ404_Solution_MatchingTimeBudget $budget): bool {
        if ($budget === null || (!$budget->isExhausted() && $budget->hasTimeFor(0.05))) {
            return false;
        }
        $budget->markExhausted();
        $this->logger->debugMessage("N-gram decode: time budget exhausted after {$decoded} rows, returning no candidates");
        return true;
    }

    /**
     * Upgrade-only: 4.4.2's repository, still in memory during an update. It gets no candidates, with the time budget
     * marked spent so the empty answer is treated as an unfinished search and not remembered. Delete with 4.4.2 update
     * support.
     *
     * @param array<int, mixed> $rows
     * @return array<int, array<string, mixed>>
     */
    public function decodeFilteredRows(array $rows, ?ABJ404_Solution_MatchingTimeBudget $budget = null): array {
        if ($budget !== null) {
            $budget->markExhausted();
        }
        return array();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramCacheRowDecoder::class);
}
