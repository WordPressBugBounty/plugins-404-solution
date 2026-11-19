<?php

if (!defined('ABSPATH')) {
    exit;
}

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
 * Owns the POST side of both operations directly (permalink_cache as the
 * source, the bulk rebuilder as the writer, and the drift-vs-backlog
 * measurement that decides whether an incremental pass is even the right
 * tool). The taxonomy-term side reconciles a different source through a
 * different writer and lives in
 * {@see ABJ_404_Solution_NGramTermCacheReconciler}, which this class composes
 * so both public operations stay one call for the orchestrator.
 *
 * Lock ownership: the orchestrator (DatabaseUpgradeNGram) acquires
 * the shared 'ngram_rebuild' SyncUtils lock before calling
 * syncMissing() so its INSERTs do not race with a TRUNCATE from the
 * sync rebuilder. cleanupOrphaned() runs without the rebuild lock
 * because it only deletes by primary key on rows the source no
 * longer references.
 */
class ABJ_404_Solution_NGramCacheReconciler {

    /** @var ABJ_404_Solution_DatabaseCore */
    private $dbCore;

    /** @var mixed */
    private $rebuilder;

    /** @var mixed */
    private $coveragePolicy;

    /** @var ABJ_404_Solution_ContentRepositoryInterface */
    private $contentRepo;

    /** @var ABJ_404_Solution_Logging */
    private $logger;

    /** @var ABJ_404_Solution_NGramTermCacheReconciler */
    private $termReconciler;

    /**
     * @param ABJ_404_Solution_DatabaseCore $dbCore
     * @param mixed $rebuilder Object exposing updateNGramsForPages().
     * @param mixed $extractor Object exposing extractNGrams().
     * @param mixed $repo Object exposing storeNGrams().
     * @param mixed $coveragePolicy Object exposing invalidateCoverageCaches().
     * @param ABJ_404_Solution_ContentRepositoryInterface $contentRepo
     * @param ABJ_404_Solution_Functions $f
     * @param ABJ_404_Solution_Logging $logger
     */
    public function __construct($dbCore, $rebuilder, $extractor, $repo, $coveragePolicy, $contentRepo, $f, $logger) {
        $this->dbCore = $dbCore;
        $this->rebuilder = $rebuilder;
        $this->coveragePolicy = $coveragePolicy;
        $this->contentRepo = $contentRepo;
        $this->logger = $logger;
        $this->termReconciler = new ABJ_404_Solution_NGramTermCacheReconciler(
            $dbCore, $extractor, $repo, $coveragePolicy, $f, $logger);
    }

    /**
     * Find post and category ids that exist in the source but are
     * missing from the n-gram cache, and add entries for them.
     *
     * Sized for DRIFT: the handful of rows a day that slipped past the
     * real-time post-save hooks. A gap this call cannot finish by its next
     * run is a BACKLOG that belongs to the bulk rebuild path instead, and is
     * reported as such through the 'posts_backlogged' key so the caller can
     * hand it off (see ABJ_404_Solution_DatabaseUpgradeNGram::syncMissingNGrams).
     *
     * @param int $batchSize maximum number of missing posts to add
     *                       per call (categories are processed in full
     *                       because the published category set is
     *                       small).
     * @return array<string, mixed> ['posts_added' => int, 'posts_failed' => int, 'posts_missing_total' => int|null, 'posts_remaining' => int|null, 'posts_backlogged' => bool, 'categories_added' => int, 'categories_failed' => int, 'tags_added' => int, 'tags_failed' => int]
     */
    public function syncMissing($batchSize = 50) {
        $ngramTable = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
        $permalinkCacheTable = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_permalink_cache');

        $stats = ['posts_added' => 0, 'posts_failed' => 0, 'posts_missing_total' => 0, 'posts_remaining' => 0,
            'posts_backlogged' => false, 'categories_added' => 0, 'categories_failed' => 0, 'tags_added' => 0, 'tags_failed' => 0];

        $postsResult = $this->syncMissingPosts($ngramTable, $permalinkCacheTable, $batchSize);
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
        if (abj_clock()->nowFloat() >= $deadline) {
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
        if ($termWork && abj_clock()->nowFloat() >= $deadline) {
            return ['complete' => false, 'progressed' => $progressed, 'ngram_term_cursor' => $cursor];
        }
        $posts = $this->syncMaintenancePosts($deadline);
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
        $ngramTable = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
        $permalinkCacheTable = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_permalink_cache');

        $this->logger->debugMessage("Checking for orphaned ngram entries...");

        $stats = ['posts_deleted' => 0, 'categories_deleted' => 0, 'tags_deleted' => 0, 'errors' => 0];

        $postsResult = $this->cleanupOrphanedPosts($ngramTable, $permalinkCacheTable);
        if (isset($postsResult['error'])) {
            return array_merge($stats, ['error' => $postsResult['error']]);
        }
        $stats['posts_deleted'] = $postsResult['deleted'];
        $stats['errors'] += $postsResult['errors'];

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
        if (abj_clock()->nowFloat() >= $deadline) { return ['complete' => false, 'progressed' => false]; }
        $deleted = 0;
        $examined = 0;
        try {
            foreach (['post', 'category', 'tag'] as $type) {
                if (($examined > 0 && abj_clock()->nowFloat() >= $deadline) || $examined >= 50) {
                    return ['complete' => false, 'progressed' => $deleted > 0];
                }
                $limit = 50 - $examined;
                $page = $this->readMaintenanceOrphanPage(['type' => $type, 'limit' => $limit]);
                if ($page === null) {
                    return ['complete' => false, 'progressed' => false, 'failure' => 'Ngram orphan source read failed'];
                }
                foreach ($page as $id) {
                    if ($examined > 0 && abj_clock()->nowFloat() >= $deadline) {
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
            if ($examined > 0) { $this->invalidateCoverageCaches(); }
        }
    }

    /**
     * @param array{type:string,limit:int} $request
     * @return array<int,int>|null
     */
    private function readMaintenanceOrphanPage(array $request): ?array {
        if ($request['type'] === 'post') {
            $ngram = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
            $permalinks = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_permalink_cache');
            $read = $this->dbCore->queryAndGetResults(
                "SELECT n.id FROM {$ngram} n LEFT JOIN {$permalinks} p ON n.id=p.id " .
                "WHERE n.type='post' AND p.id IS NULL ORDER BY n.id LIMIT %d",
                ['result_type' => OBJECT, 'query_params' => [$request['limit']]]);
            if (($read['query_succeeded'] ?? null) !== true || !empty($read['last_error'])
                || !empty($read['timed_out']) || !is_array($read['rows'] ?? null)) { return null; }
            $rows = $read['rows'];
        } else {
            $page = $this->contentRepo->readMaintenanceTermOrphans($request);
            if (($page['state'] ?? null) !== 'read') { return null; }
            $rows = $page['rows'];
        }
        $ids = [];
        foreach ($rows as $row) {
            $id = is_object($row) ? ABJ_404_Solution_ExactInteger::read($row->id ?? null, 1) : null;
            if ($id === null) { return null; }
            $ids[] = $id;
        }
        return $ids;
    }

    /** @param array{id:int,type:string} $request */
    private function deleteMaintenanceOrphan(array $request): ?int {
        $ngram = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
        $result = $this->dbCore->queryAndGetResults("DELETE FROM {$ngram} WHERE id = %d AND type = %s",
            ['query_params' => [$request['id'], $request['type']]]);
        if (($result['query_succeeded'] ?? null) !== true || !empty($result['last_error']) || !empty($result['timed_out'])) { return null; }
        $affected = ABJ_404_Solution_ExactInteger::read($result['query_rows_affected'] ?? null, 0);
        return $affected === null || $affected > 1 ? null : $affected;
    }

    /**
     * @return array{added:int, failed:int, missing_total:int|null, remaining:int|null, backlogged:bool}|array{error:string, added:int, failed:int, missing_total:null, remaining:null, backlogged:bool}
     */
    private function syncMissingPosts(string $ngramTable, string $permalinkCacheTable, int $batchSize): array {
        // Measure the WHOLE gap before taking a batch out of it. Counting the
        // rows that came back from a LIMITed SELECT can only ever report the
        // batch size, so a 12,000-row backlog and a 50-row drift logged the
        // same line ("Found 50 posts missing ngram entries") and neither the
        // user nor we could tell them apart -- which is how a months-long
        // drain read as a stuck 50-row loop.
        $missingTotal = $this->countMissingPosts($ngramTable, $permalinkCacheTable);

        $missingResult = $this->dbCore->queryAndGetResults(
            "SELECT pc.id
             FROM {$permalinkCacheTable} pc
             LEFT JOIN {$ngramTable} ng ON pc.id = ng.id AND ng.type = 'post'
             WHERE ng.id IS NULL
             LIMIT %d",
            ['query_params' => [$batchSize]]
        );

        $missingError = isset($missingResult['last_error']) && is_string($missingResult['last_error']) ? $missingResult['last_error'] : '';
        if ($missingError !== '' || ($missingResult['query_succeeded'] ?? null) !== true
            || !empty($missingResult['timed_out']) || !is_array($missingResult['rows'] ?? null)) {
            if ($missingError === '') { $missingError = 'Missing-post query did not confirm a readable result'; }
            if (!$this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($missingError)) {
                $this->logger->errorMessage("Failed to query for missing post ngram entries: " . $missingError);
            }
            return ['error' => $missingError, 'added' => 0, 'failed' => 0,
                'missing_total' => null, 'remaining' => null, 'backlogged' => false];
        }

        $missingRows = $missingResult['rows'];
        $missingIds = [];
        foreach ($missingRows as $row) {
            $id = is_array($row)
                ? ABJ_404_Solution_ExactInteger::read($row['id'] ?? null, 1)
                : null;
            if ($id === null) {
                return ['error' => 'Missing-post query returned an unreadable id', 'added' => 0, 'failed' => 0,
                    'missing_total' => null, 'remaining' => null, 'backlogged' => false];
            }
            $missingIds[] = $id;
        }

        if (empty($missingIds)) {
            $this->logger->debugMessage("No missing post ngram entries found. All posts are synced.");
            return ['added' => 0, 'failed' => 0, 'missing_total' => 0, 'remaining' => 0, 'backlogged' => false];
        }

        $batchCount = count($missingIds);
        $this->logger->infoMessage(sprintf(
            "Found %s posts missing ngram entries. Adding %d of them in this batch...",
            $missingTotal === null ? 'an unknown number of' : (string)$missingTotal,
            $batchCount
        ));

        $result = $this->updateNGramsForPages($missingIds);

        // Completion must reflect a fresh native read after the batch, not an
        // estimate based on a count captured before concurrent writes.
        $remaining = $this->countMissingPosts($ngramTable, $permalinkCacheTable);
        $backlogged = $this->isBacklog($remaining, $batchCount, $batchSize);

        $this->logger->infoMessage(sprintf(
            "Ngram post sync: closed %d of %s missing entries this run; %s still missing.",
            $result['success'],
            $missingTotal === null ? 'an unknown number of' : (string)$missingTotal,
            $remaining === null ? 'an unknown number' : (string)$remaining
        ));

        return ['added' => $result['success'], 'failed' => $result['failed'],
            'missing_total' => $missingTotal, 'remaining' => $remaining, 'backlogged' => $backlogged];
    }

    /** Bounded maintenance probe; live emptiness, not a partial count, proves completion.
     * @return array<string,mixed>
     */
    private function syncMaintenancePosts(float $deadline): array {
        $ids = $this->readMissingMaintenancePostIds(50);
        if ($ids === null) {
            return ['error' => 'Ngram missing-post read failed', 'added' => 0, 'failed' => 1, 'complete' => false, 'backlogged' => false];
        }
        if ($ids === []) { return ['added' => 0, 'failed' => 0, 'complete' => true, 'backlogged' => false]; }
        $result = $this->updateNGramsForPages($ids, $deadline);
        $this->logger->infoMessage('Ngram maintenance processed ' . $result['success'] . ' posts; remaining total is unknown.');
        if ($result['failed'] > 0 || ($result['processed'] !== count($ids) && empty($result['deadline_reached']))) {
            return ['error' => 'Ngram post batch failed', 'added' => $result['success'], 'failed' => 1, 'complete' => false, 'backlogged' => false];
        }
        if (!empty($result['deadline_reached']) || abj_clock()->nowFloat() >= $deadline) {
            return ['added' => $result['success'], 'failed' => 0, 'complete' => false, 'backlogged' => count($ids) === 50];
        }
        $remaining = $this->readMissingMaintenancePostIds(51);
        if ($remaining === null) {
            return ['error' => 'Ngram remaining-post read failed', 'added' => $result['success'], 'failed' => 1, 'complete' => false, 'backlogged' => false];
        }
        $complete = $remaining === [];
        return ['added' => $result['success'], 'failed' => 0, 'complete' => $complete,
            'backlogged' => count($remaining) > 50];
    }

    /** @return array<int,int>|null */
    private function readMissingMaintenancePostIds(int $limit): ?array {
        $ngram = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_ngram_cache');
        $permalinks = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_permalink_cache');
        $result = $this->dbCore->queryAndGetResults(
            "SELECT pc.id FROM {$permalinks} pc LEFT JOIN {$ngram} ng " .
            "ON pc.id = ng.id AND ng.type = 'post' WHERE ng.id IS NULL LIMIT %d", ['query_params' => [$limit]]);
        if (($result['query_succeeded'] ?? null) !== true || !empty($result['last_error'])
            || !empty($result['timed_out']) || !is_array($result['rows'] ?? null)) { return null; }
        $ids = [];
        foreach ($result['rows'] as $row) {
            $id = is_array($row) ? ABJ_404_Solution_ExactInteger::read($row['id'] ?? null, 1) : null;
            if ($id === null) { return null; }
            $ids[] = $id;
        }
        return $ids;
    }

    /**
     * Count every permalink-cache row with no post-type n-gram entry.
     *
     * Deliberately NOT routed through queryScalarInt(): that helper returns 0
     * both for "nothing is missing" and for "the query failed", and those two
     * answers drive opposite recovery decisions here. Null means "unknown".
     *
     * @return int|null
     */
    private function countMissingPosts(string $ngramTable, string $permalinkCacheTable): ?int {
        $countResult = $this->dbCore->queryAndGetResults(
            "SELECT COUNT(*) AS c
             FROM {$permalinkCacheTable} pc
             LEFT JOIN {$ngramTable} ng ON pc.id = ng.id AND ng.type = 'post'
             WHERE ng.id IS NULL"
        );

        $countError = isset($countResult['last_error']) && is_string($countResult['last_error']) ? $countResult['last_error'] : '';
        if ($countError !== '' || ($countResult['query_succeeded'] ?? null) !== true
            || !empty($countResult['timed_out'])) {
            if ($countError === '') { $countError = 'Missing-post count did not confirm success'; }
            if (!$this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($countError)) {
                $this->logger->warn("Could not measure the missing post ngram backlog: " . $countError);
            }
            return null;
        }

        $rows = isset($countResult['rows']) && is_array($countResult['rows']) ? $countResult['rows'] : [];
        if (empty($rows) || !is_array($rows[0])) {
            return null;
        }
        $first = reset($rows[0]);
        return ABJ_404_Solution_ExactInteger::read($first, 0);
    }

    /**
     * DRIFT or BACKLOG: is what is left over more than this incremental path
     * can finish on its next run?
     *
     * The discriminator is the exact remaining row count, not the N-gram
     * coverage ratio. The ratio is ngram_cache rows over permalink_cache rows,
     * but ngram_cache also holds category and tag rows while permalink_cache
     * holds only posts and pages -- so a site with enough terms reports a
     * healthy ratio (11,000 posts + 1,100 tags over 12,028 permalinks = 1.006)
     * while a thousand posts are missing. The ratio is the harm signal that
     * gates the spell prefilter; it is structurally incapable of measuring
     * this backlog.
     *
     * A leftover of at most one batch converges on the next daily run, so it
     * stays here. Anything larger would take days-to-months at this batch size
     * and belongs to the bulk rebuild (1,000 rows per cron run, self
     * rescheduling). When the backlog could not be measured, a saturated batch
     * is the fallback signal: it proves this run could not see the end of the
     * gap.
     *
     * @param int|null $remaining Rows still missing after this run, null when unmeasurable.
     * @param int $batchCount Rows this run took out of the gap.
     * @param int $batchSize The per-run cap.
     * @return bool
     */
    private function isBacklog(?int $remaining, int $batchCount, int $batchSize): bool {
        if ($remaining === null) {
            return $batchCount >= $batchSize;
        }
        return $remaining > $batchSize;
    }

    /**
     * @return array{deleted:int, errors:int}|array{error:string, deleted:int, errors:int}
     */
    private function cleanupOrphanedPosts(string $ngramTable, string $permalinkCacheTable): array {
        $orphanedResult = $this->dbCore->queryAndGetResults(
            "SELECT ng.id, ng.type
                  FROM {$ngramTable} ng
                  LEFT JOIN {$permalinkCacheTable} pc ON ng.id = pc.id AND ng.type = 'post'
                  WHERE ng.type = 'post' AND pc.id IS NULL",
            ['result_type' => OBJECT]
        );

        $orphanedError = isset($orphanedResult['last_error']) && is_string($orphanedResult['last_error']) ? $orphanedResult['last_error'] : '';
        if ($orphanedError !== '') {
            if (!$this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($orphanedError)) {
                $this->logger->errorMessage("Failed to query for orphaned post ngram entries: " . $orphanedError);
            }
            return ['error' => $orphanedError, 'deleted' => 0, 'errors' => 0];
        }

        $orphanedPosts = isset($orphanedResult['rows']) && is_array($orphanedResult['rows']) ? $orphanedResult['rows'] : [];

        if (empty($orphanedPosts)) {
            $this->logger->debugMessage("No orphaned post ngram entries found.");
            return ['deleted' => 0, 'errors' => 0];
        }

        $this->logger->infoMessage("Found " . count($orphanedPosts) . " orphaned post ngram entries. Deleting...");

        $deletion = $this->deleteOrphanedPosts($ngramTable, $orphanedPosts);
        $deleted = $deletion['deleted'];
        $errors = $deletion['errors'];
        $uncertain = $deletion['uncertain'];

        if ($deleted > 0 || $uncertain) {
            $this->invalidateCoverageCaches();
        }

        return ['deleted' => $deleted, 'errors' => $errors];
    }

    /**
     * @param array<int,mixed> $entries
     * @return array{deleted:int,errors:int,uncertain:bool}
     */
    private function deleteOrphanedPosts(string $ngramTable, array $entries): array {
        $deleted = 0; $errors = 0; $uncertain = false;
        foreach ($entries as $entry) {
            if (!is_object($entry)) { continue; }
            /** @var object{id:int,type:string} $entry */
            $entryId = (int)$entry->id; $entryType = (string)$entry->type;
            $result = $this->dbCore->queryAndGetResults("DELETE FROM {$ngramTable} WHERE id = %d AND type = %s",
                array('query_params' => array($entryId, $entryType)));
            $error = isset($result['last_error']) && is_string($result['last_error']) ? $result['last_error'] : '';
            $failed = $error !== '' || !array_key_exists('query_succeeded', $result)
                || $result['query_succeeded'] !== true
                || (array_key_exists('timed_out', $result) && $result['timed_out'] !== false);
            if ($failed) {
                if (!$this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($error)) {
                    $this->logger->errorMessage("Failed to delete orphaned post ngram entry ID {$entryId}: "
                        . ($error !== '' ? $error : 'query did not confirm success.'));
                }
                $errors++; $uncertain = true;
            } else { $deleted++; }
        }
        return array('deleted' => $deleted, 'errors' => $errors, 'uncertain' => $uncertain);
    }

    /**
     * @param array<int, int> $pageIds
     * @return array{processed: int, success: int, failed: int}
     */
    private function updateNGramsForPages(array $pageIds, ?float $deadline = null): array {
        $rebuilder = $this->rebuilder;
        if (!is_object($rebuilder) || !method_exists($rebuilder, 'updateNGramsForPages')) {
            throw new RuntimeException('NGramCacheReconciler requires a rebuilder with updateNGramsForPages().');
        }
        $stats = $deadline === null ? $rebuilder->updateNGramsForPages($pageIds) : $rebuilder->updateNGramsForPages($pageIds, $deadline);
        return [
            'processed' => is_array($stats) ? ABJ_404_Solution_ExactInteger::readOr($stats['processed'] ?? null, 0, 0) : 0,
            'success' => is_array($stats) ? ABJ_404_Solution_ExactInteger::readOr($stats['success'] ?? null, 0, 0) : 0,
            'failed' => is_array($stats) ? ABJ_404_Solution_ExactInteger::readOr($stats['failed'] ?? null, 0, 0) : 0,
            'deadline_reached' => is_array($stats) && !empty($stats['deadline_reached']),
        ];
    }

    /** @return void */
    private function invalidateCoverageCaches(): void {
        $coveragePolicy = $this->coveragePolicy;
        if (!is_object($coveragePolicy) || !method_exists($coveragePolicy, 'invalidateCoverageCaches')) {
            throw new RuntimeException('NGramCacheReconciler requires a coverage policy with invalidateCoverageCaches().');
        }
        $coveragePolicy->invalidateCoverageCaches();
    }

}
