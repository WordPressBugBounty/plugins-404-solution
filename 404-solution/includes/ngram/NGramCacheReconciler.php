<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/NGramPostCacheReconciler.php';
require_once __DIR__ . '/NGramTermCacheReconciler.php';

/**
 * Incremental maintenance of the n-gram cache: keep it in sync with
 * the canonical content sources (permalink_cache for posts/pages,
 * published categories for category archives) without rebuilding
 * everything.
 *
 * Two paired operations:
 *
 *  - syncMissing(): find ids that exist in the source but lack
 *    n-gram entries, and add them.
 *  - cleanupOrphaned(): find n-gram rows whose source row no longer
 *    exists, and delete them.
 *
 * The post reconciler uses the permalink cache and the bulk rebuilder,
 * and the taxonomy reconciler uses published terms and the term writer.
 * This class combines their results and keeps the mixed orphan batch
 * within one shared deadline and row limit.
 *
 * Lock ownership: the orchestrator (DatabaseUpgradeNGram) acquires
 * the shared 'ngram_rebuild' SyncUtils lock before calling
 * syncMissing() so its INSERTs do not race with a TRUNCATE from the
 * sync rebuilder. cleanupOrphaned() runs without the rebuild lock
 * because it only deletes by primary key on rows the source no
 * longer references.
 */
class ABJ404_Solution_NGramCacheReconciler {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    private ABJ404_Solution_NGramPostCacheReconciler $postReconciler;

    /** @var ABJ404_Solution_ContentRepositoryInterface */
    private $contentRepo;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_NGramTermCacheReconciler */
    private $termReconciler;

    /** The one owner of n-gram row writes, shared with both reconcilers. */
    private ABJ404_Solution_NGramCacheRepository $repo;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param mixed $rebuilder Object exposing updateNGramsForPages().
     * @param mixed $extractor Object exposing extractNGrams().
     * @param mixed $repo The n-gram cache repository. The upgrade resolver may hand over a legacy facade that only
     *     stores n-grams; a real repository bound to the same coverage policy then takes its place.
     * @param mixed $coveragePolicy Object exposing invalidateCoverageCaches().
     * @param ABJ404_Solution_ContentRepositoryInterface $contentRepo
     * @param ABJ404_Solution_Functions $f
     * @param ABJ404_Solution_Logging $logger
     */
    public function __construct($dbCore, $rebuilder, $extractor, $repo, $coveragePolicy, $contentRepo, $f, $logger) {
        $this->dbCore = $dbCore;
        $this->repo = $repo instanceof ABJ404_Solution_NGramCacheRepository ? $repo
            : new ABJ404_Solution_NGramCacheRepository($dbCore, $logger, static function () use ($coveragePolicy) {
                return $coveragePolicy;
            });
        $this->postReconciler = new ABJ404_Solution_NGramPostCacheReconciler(
            $dbCore, $rebuilder, $this->repo, $coveragePolicy, $logger);
        $this->contentRepo = $contentRepo;
        $this->logger = $logger;
        $this->termReconciler = new ABJ404_Solution_NGramTermCacheReconciler(
            $dbCore, $extractor, $this->repo, $coveragePolicy, $f, $logger);
    }

    /**
     * Find post and category ids that exist in the source but are
     * missing from the n-gram cache, and add entries for them.
     *
     * Sized for DRIFT: the handful of rows a day that slipped past the
     * real-time post-save hooks. A gap this call cannot finish by its next
     * run is a BACKLOG that belongs to the bulk rebuild path instead, and is
     * reported as such through the 'posts_backlogged' key so the caller can
     * hand it off (see ABJ404_Solution_DatabaseUpgradeNGram::syncMissingNGrams).
     *
     * @param int $batchSize maximum number of missing posts to add
     *                       per call (categories are processed in full
     *                       because the published category set is
     *                       small).
     * @return array<string, mixed> ['posts_added' => int, 'posts_failed' => int, 'posts_missing_total' => int|null, 'posts_remaining' => int|null, 'posts_backlogged' => bool, 'categories_added' => int, 'categories_failed' => int, 'tags_added' => int, 'tags_failed' => int]
     */
    public function syncMissing($batchSize = 50) {
        $ngramTable = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');

        $stats = ['posts_added' => 0, 'posts_failed' => 0, 'posts_missing_total' => 0, 'posts_remaining' => 0,
            'posts_backlogged' => false, 'categories_added' => 0, 'categories_failed' => 0, 'tags_added' => 0, 'tags_failed' => 0];

        $postsResult = $this->postReconciler->syncMissing($batchSize);
        if (isset($postsResult['error'])) {
            return array_merge($stats, ['error' => $postsResult['error']]);
        }
        $stats['posts_added'] = $postsResult['added'];
        $stats['posts_failed'] = $postsResult['failed'];
        $stats['posts_missing_total'] = $postsResult['missing_total'];
        $stats['posts_remaining'] = $postsResult['remaining'];
        $stats['posts_backlogged'] = $postsResult['backlogged'];

        $categories = $this->contentRepo->getPublishedCategories();
        if (!method_exists($this->contentRepo, 'lastTermReadSucceeded') || $this->contentRepo->lastTermReadSucceeded() !== true) {
            return array_merge($stats, ['error' => 'Published category read failed']);
        }
        $categoriesResult = $this->termReconciler->syncMissingTerms($ngramTable, 'category', $categories);
        $stats['categories_added'] = $categoriesResult['added'];
        $stats['categories_failed'] = $categoriesResult['failed'];

        $tags = $this->contentRepo->getPublishedTags();
        if (!method_exists($this->contentRepo, 'lastTermReadSucceeded') || $this->contentRepo->lastTermReadSucceeded() !== true) {
            return array_merge($stats, ['error' => 'Published tag read failed']);
        }
        $tagsResult = $this->termReconciler->syncMissingTerms($ngramTable, 'tag', $tags);
        $stats['tags_added'] = $tagsResult['added'];
        $stats['tags_failed'] = $tagsResult['failed'];

        $remainingText = $stats['posts_remaining'] === null ? 'unknown' : (string)$stats['posts_remaining'];
        $this->logger->infoMessage("Ngram sync complete: {$stats['posts_added']} posts added, {$stats['posts_failed']} posts failed, "
            . "{$remainingText} posts still missing after this run, "
            . "{$stats['categories_added']} categories added, {$stats['categories_failed']} categories failed, "
            . "{$stats['tags_added']} tags added, {$stats['tags_failed']} tags failed.");

        return $stats;
    }

    /** Run one bounded maintenance unit using the existing pass cursor.
     * @param array{type:string,after_id:int} $cursor
     * @return array<string,mixed>
     */
    public function syncMaintenance(float $deadline, array $cursor): array {
        $ngram = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
        if (ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
            return ['complete' => false, 'progressed' => false, 'ngram_term_cursor' => $cursor];
        }
        $progressed = false;
        $termWork = $cursor['type'] !== 'complete';
        if ($termWork) {
            $page = $this->contentRepo->readMaintenanceTermPage(['type' => $cursor['type'], 'after_id' => $cursor['after_id'], 'limit' => 50]);
            if (($page['state'] ?? null) !== 'read') {
                return ['complete' => false, 'progressed' => false, 'failure' => 'Published term maintenance read failed'];
            }
            if ($page['rows'] === []) {
                $cursor = $cursor['type'] === 'category'
                    ? ['type' => 'tag', 'after_id' => 0] : ['type' => 'complete', 'after_id' => 0];
                $progressed = true;
            } else {
                $terms = $this->termReconciler->syncMaintenanceTerms(
                    ['table' => $ngram, 'type' => $cursor['type'], 'terms' => $page['rows'],
                        'after_id' => $cursor['after_id'], 'deadline' => $deadline],
                    fn(array $rows): array => $this->contentRepo->addURLToTermsRows($rows));
                if ($terms['failed'] > 0) {
                    return ['complete' => false, 'progressed' => false, 'failure' => 'Ngram term maintenance failed'];
                }
                if ($terms['processed'] > 0) { $progressed = true; $cursor['after_id'] = $terms['after_id']; }
            }
        }
        if ($termWork && ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
            return ['complete' => false, 'progressed' => $progressed, 'ngram_term_cursor' => $cursor];
        }
        $posts = $this->postReconciler->syncMaintenance($deadline);
        if (isset($posts['error']) || !empty($posts['failed'])) {
            return ['complete' => false, 'progressed' => false, 'failure' => 'Ngram post maintenance failed'];
        }
        $progressed = $progressed || $posts['added'] > 0;
        return ['complete' => $posts['complete'] && $cursor['type'] === 'complete',
            'progressed' => $progressed, 'ngram_term_cursor' => $cursor,
            'posts_backlogged' => $posts['backlogged']];
    }

    /**
     * Delete n-gram rows whose source no longer exists.
     *
     * @return array{posts_deleted:int, categories_deleted:int, tags_deleted:int, errors:int}|array<string, mixed>
     */
    public function cleanupOrphaned() {
        $stats = ['posts_deleted' => 0, 'categories_deleted' => 0, 'tags_deleted' => 0, 'errors' => 0];
        // A request spanning an update can still hold the released repository class, without the orphan-delete API.
        if (!is_callable([$this->repo, 'deleteOrphans'])) {
            $error = 'N-gram orphan cleanup deferred: the loaded cache repository lacks deleteOrphans().';
            $this->logger->warn($error);
            return array_merge($stats, ['error' => $error]);
        }

        $ngramTable = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');

        $this->logger->debugMessage("Checking for orphaned ngram entries...");

        $postsResult = $this->postReconciler->cleanupOrphaned();
        $stats['posts_deleted'] = $postsResult['deleted'];
        $stats['errors'] += $postsResult['errors'];
        if (isset($postsResult['error'])) {
            return array_merge($stats, ['error' => $postsResult['error']]);
        }

        $categories = $this->contentRepo->getPublishedCategories();
        if (!method_exists($this->contentRepo, 'lastTermReadSucceeded') || $this->contentRepo->lastTermReadSucceeded() !== true) {
            return array_merge($stats, ['error' => 'Published category read failed']);
        }
        $categoriesResult = $this->termReconciler->cleanupOrphanedTerms($ngramTable, 'category', $categories);
        $stats['categories_deleted'] = $categoriesResult['deleted'];
        $stats['errors'] += $categoriesResult['errors'];

        $tags = $this->contentRepo->getPublishedTags();
        if (!method_exists($this->contentRepo, 'lastTermReadSucceeded') || $this->contentRepo->lastTermReadSucceeded() !== true) {
            return array_merge($stats, ['error' => 'Published tag read failed']);
        }
        $tagsResult = $this->termReconciler->cleanupOrphanedTerms($ngramTable, 'tag', $tags);
        $stats['tags_deleted'] = $tagsResult['deleted'];
        $stats['errors'] += $tagsResult['errors'];

        $this->logger->infoMessage("Orphaned ngram cleanup complete: {$stats['posts_deleted']} posts deleted, {$stats['categories_deleted']} categories deleted, {$stats['tags_deleted']} tags deleted, {$stats['errors']} errors.");

        return $stats;
    }

    /** Remove bounded orphan candidates; live source/cache state is the continuation.
     * @return array{complete:bool,progressed:bool,failure?:string}
     */
    public function cleanupMaintenance(float $deadline): array {
        if (ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) { return ['complete' => false, 'progressed' => false]; }
        if (!is_callable([$this->repo, 'deleteEntry'])) {
            return ['complete' => false, 'progressed' => false,
                'failure' => 'N-gram orphan cleanup deferred: the loaded cache repository lacks deleteEntry().'];
        }

        $deleted = 0;
        $examined = 0;
        try {
            foreach (['post', 'category', 'tag'] as $type) {
                if (($examined > 0 && ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) || $examined >= 50) {
                    return ['complete' => false, 'progressed' => $deleted > 0];
                }
                $limit = 50 - $examined;
                $page = $this->readMaintenanceOrphanPage(['type' => $type, 'limit' => $limit]);
                if ($page === null) {
                    return ['complete' => false, 'progressed' => false, 'failure' => 'Ngram orphan source read failed'];
                }
                foreach ($page as $id) {
                    if ($examined > 0 && ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                        return ['complete' => false, 'progressed' => $deleted > 0];
                    }
                    $examined++;
                    $affected = $this->deleteMaintenanceOrphan(['id' => $id, 'type' => $type]);
                    if ($affected === null) {
                        return ['complete' => false, 'progressed' => false, 'failure' => 'Ngram orphan deletion failed'];
                    }
                    $deleted += $affected;
                }
                if (count($page) === $limit) { return ['complete' => false, 'progressed' => $deleted > 0]; }
            }
            return ['complete' => true, 'progressed' => $deleted > 0];
        } finally {
            if ($examined > 0) { $this->postReconciler->invalidateCoverageCaches(); }
        }
    }

    /**
     * @param array{type:string,limit:int} $request
     * @return array<int,int>|null
     */
    private function readMaintenanceOrphanPage(array $request): ?array {
        if ($request['type'] === 'post') {
            $read = $this->postReconciler->readOrphanedPostIds($request['limit']);
            if (isset($read['error']) || $read['unreadable'] > 0) { return null; }
            return $read['ids'];
        }
        $page = $this->contentRepo->readMaintenanceTermOrphans($request);
        if (($page['state'] ?? null) !== 'read') { return null; }
        $ids = [];
        foreach ($page['rows'] as $row) {
            $id = is_object($row) ? ABJ404_Solution_ExactInteger::read($row->id ?? null, 1) : null;
            if ($id === null) { return null; }
            $ids[] = $id;
        }
        return $ids;
    }

    /** @param array{id:int,type:string} $request */
    private function deleteMaintenanceOrphan(array $request): ?int {
        $outcome = $this->repo->deleteEntry($request['id'], $request['type']);
        $affected = $outcome['rows_affected'];
        return $outcome['error'] !== '' || $affected === null || $affected > 1 ? null : $affected;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramCacheReconciler::class);
}
