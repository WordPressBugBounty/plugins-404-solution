<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Batch + incremental N-gram cache regeneration.
 *
 * rebuildCache() walks the permalink cache in batches for full reseeding.
 * Post events and maintenance share the incremental writer. Coverage is
 * invalidated once per rebuild batch and after each incremental write.
 */
class ABJ404_Solution_NGramRebuilder {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_NGramExtractor */
    private $extractor;

    /** @var ABJ404_Solution_NGramCacheRepository */
    private $repo;

    /** @var ABJ404_Solution_NGramCoveragePolicy */
    private $coveragePolicy;

    /**
     * @param ABJ404_Solution_NGramRebuilderDependencies|null $deps
     */
    public function __construct(?ABJ404_Solution_NGramRebuilderDependencies $deps = null) {
        $deps = $deps ?? new ABJ404_Solution_NGramRebuilderDependencies();
        $this->dbCore = $deps->dbCore !== null ? $deps->dbCore : ABJ404_Solution_ServiceLocator::get('db_core');
        $loggingResolved = $deps->logging !== null ? $deps->logging : ABJ404_Solution_ServiceLocator::get('logging');
        $functionsResolved = $deps->functions !== null ? $deps->functions : ABJ404_Solution_ServiceLocator::get('functions');
        $extractorResolved = $deps->extractor !== null ? $deps->extractor : ABJ404_Solution_ServiceLocator::get('ngram_extractor');
        $repoResolved = $deps->repo !== null ? $deps->repo : ABJ404_Solution_ServiceLocator::get('ngram_cache_repository');
        $coverageResolved = $deps->coveragePolicy !== null ? $deps->coveragePolicy : ABJ404_Solution_ServiceLocator::get('ngram_coverage_policy');
        if (!$loggingResolved instanceof ABJ404_Solution_Logging
            || !$functionsResolved instanceof ABJ404_Solution_Functions
            || !$extractorResolved instanceof ABJ404_Solution_NGramExtractor
            || !$repoResolved instanceof ABJ404_Solution_NGramCacheRepository
            || !$coverageResolved instanceof ABJ404_Solution_NGramCoveragePolicy) {
            throw new RuntimeException('NGramRebuilder requires fully-wired collaborators.');
        }
        $this->logger = $loggingResolved;
        $this->f = $functionsResolved;
        $this->extractor = $extractorResolved;
        $this->repo = $repoResolved;
        $this->coveragePolicy = $coverageResolved;
    }

    /**
     * Update N-grams for specific pages (incremental update).
     *
     * @param array<int, int> $pageIds
     * @return array{processed:int,success:int,failed:int,deadline_reached?:bool}
     */
    public function updateNGramsForPages($pageIds, ?float $deadline = null) {
        if (empty($pageIds) || !is_array($pageIds)) {
            return ['processed' => 0, 'success' => 0, 'failed' => 0];
        }

        $permalinkCacheTable = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_permalink_cache');

        $placeholders = implode(',', array_fill(0, count($pageIds), '%d'));
        $pageResult = $this->dbCore->queryAndGetResults(
            "SELECT id, url FROM {$permalinkCacheTable} WHERE id IN ({$placeholders})",
            ['query_params' => array_values($pageIds)]
        );
        $pages = isset($pageResult['rows']) && is_array($pageResult['rows']) ? $pageResult['rows'] : [];

        return $this->updateNGramsForPageRows($pages, $deadline);
    }

    /**
     * Write n-grams for permalink rows already loaded by the caller.
     *
     * @param array<array-key,mixed> $pages
     * @return array{processed:int,success:int,failed:int,deadline_reached?:bool}
     */
    public function updateNGramsForPageRows(array $pages, ?float $deadline = null): array {
        $stats = ['processed' => 0, 'success' => 0, 'failed' => 0];
        if ($pages === []) {
            return $stats;
        }

        foreach ($pages as $page) {
            if ($deadline !== null && $stats['processed'] > 0 && ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                $stats['deadline_reached'] = true;
                break;
            }
            if (is_object($page)) {
                $page = (array) $page;
            }
            if (!is_array($page) || !isset($page['id'], $page['url'])) {
                continue;
            }
            $pageId = is_scalar($page['id']) ? (int)$page['id'] : 0;
            $url = is_scalar($page['url']) ? (string)$page['url'] : '';

            $urlNormalized = $this->f->strtolower(trim($url));
            $ngrams = $this->extractor->extractNGrams($urlNormalized);
            $success = $this->repo->storeNGrams($pageId, $url, $urlNormalized, $ngrams);

            $stats['processed']++;
            if ($success) {
                $stats['success']++;
            } else {
                $stats['failed']++;
            }
        }

        $this->logger->debugMessage(sprintf(
            "Incremental N-gram update: %d pages, %d success, %d failed",
            $stats['processed'],
            $stats['success'],
            $stats['failed']
        ));

        return $stats;
    }

    /**
     * Rebuild the N-gram cache for all pages (background batch).
     *
     * @param int $batchSize
     * @param int $lastId Last successfully rebuilt permalink ID.
     * @return array{processed: int, success: int, failed: int, last_id: int}
     */
    public function rebuildCache($batchSize = 100, $lastId = 0) {
        $permalinkCacheTable = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_permalink_cache');

        $batchResult = $this->dbCore->queryAndGetResults(
            "SELECT id, url FROM {$permalinkCacheTable} WHERE id > %d ORDER BY id ASC LIMIT %d",
            ['query_params' => [$lastId, $batchSize]]
        );
        $confirmed = ABJ404_Solution_DatabaseReadResultValidator::confirm($batchResult, 'Permalink cache batch');
        if ($confirmed['last_error'] !== '') {
            $failure = new RuntimeException('Could not read permalink cache batch: ' . $confirmed['last_error']);
            throw $failure;
        }
        $pages = $confirmed['rows'];

        $stats = [
            'processed' => 0,
            'success' => 0,
            'failed' => 0,
            'last_id' => (int)$lastId
        ];

        // Validate the complete bounded result before writing any cache rows.
        $validated = [];
        foreach ($pages as $page) {
            if (!is_array($page)) {
                throw new RuntimeException('Unreadable or unordered permalink cache row');
            }
            $pageId = ABJ404_Solution_ExactInteger::read($page['id'] ?? null, 1);
            if ($pageId === null || $pageId <= $stats['last_id']
                || !isset($page['url']) || !is_scalar($page['url'])) {
                throw new RuntimeException('Unreadable or unordered permalink cache row');
            }
            $stats['last_id'] = $pageId;
            $validated[] = ['id' => $pageId, 'url' => (string)$page['url']];
        }

        foreach ($validated as $page) {
            $pageId = $page['id'];
            $url = $page['url'];

            $urlNormalized = $this->f->strtolower(trim($url));
            $ngrams = $this->extractor->extractNGrams($urlNormalized);

            // Skip per-item invalidation for bulk efficiency; invalidate at batch end.
            $success = $this->repo->storeNGrams($pageId, $url, $urlNormalized, $ngrams, 'post', true);

            $stats['processed']++;
            if ($success) {
                $stats['success']++;
            } else {
                $stats['failed']++;
            }
        }

        if ($stats['success'] > 0) {
            $this->coveragePolicy->invalidateCoverageCaches();
            $this->repo->resetMemo();
        }

        // Log every 1000 pages to reduce verbosity
        if ($lastId % 1000 == 0) {
            $this->logger->debugMessage(sprintf(
                "N-gram cache rebuild batch (after ID %d): %d processed, %d success, %d failed",
                $lastId,
                $stats['processed'],
                $stats['success'],
                $stats['failed']
            ));
        }

        return $stats;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramRebuilder::class);
}
