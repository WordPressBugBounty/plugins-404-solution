<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reconcile post n-grams with permalink-cache rows.
 *
 * Detects missing post entries, applies the existing post rebuild output,
 * reports drift or backlog, and removes post entries with no source row.
 * The caller owns scheduling and the rebuild lock.
 */
final class ABJ_404_Solution_NGramPostCacheReconciler {

    /** @var ABJ_404_Solution_DatabaseCore */
    private $dbCore;

    /** @var mixed */
    private $rebuilder;

    private ABJ_404_Solution_NGramCacheRepository $repo;

    /** @var mixed */
    private $coveragePolicy;

    /** @var ABJ_404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ_404_Solution_DatabaseCore $dbCore
     * @param mixed $rebuilder Object exposing updateNGramsForPages().
     * @param ABJ_404_Solution_NGramCacheRepository $repo Owner of n-gram row deletes.
     * @param mixed $coveragePolicy Object exposing invalidateCoverageCaches().
     * @param ABJ_404_Solution_Logging $logger
     */
    public function __construct($dbCore, $rebuilder, ABJ_404_Solution_NGramCacheRepository $repo, $coveragePolicy, $logger) {
        $this->dbCore = $dbCore;
        $this->rebuilder = $rebuilder;
        $this->repo = $repo;
        $this->coveragePolicy = $coveragePolicy;
        $this->logger = $logger;
    }

    /**
     * @return array{added:int, failed:int, missing_total:int|null, remaining:int|null, backlogged:bool}|array{error:string, added:int, failed:int, missing_total:null, remaining:null, backlogged:bool}
     */
    public function syncMissing(int $batchSize): array {
        // Measure the WHOLE gap before taking a batch out of it. Counting the
        // rows that came back from a LIMITed SELECT can only ever report the
        // batch size, so a 12,000-row backlog and a 50-row drift logged the
        // same line ("Found 50 posts missing ngram entries") and neither the
        // user nor we could tell them apart -- which is how a months-long
        // drain read as a stuck 50-row loop.
        $missingTotal = $this->countMissingPosts();

        $missing = $this->readMissingPostIds($batchSize);
        if (isset($missing['error'])) {
            $missingError = $missing['error'];
            if (!$this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($missingError)) {
                $this->logger->errorMessage("Failed to query for missing post ngram entries: " . $missingError);
            }
            return ['error' => $missingError, 'added' => 0, 'failed' => 0,
                'missing_total' => null, 'remaining' => null, 'backlogged' => false];
        }
        $missingIds = $missing['ids'];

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
        $remaining = $this->countMissingPosts();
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
    public function syncMaintenance(float $deadline): array {
        $first = $this->readMissingPostIds(50);
        if (isset($first['error'])) {
            return ['error' => 'Ngram missing-post read failed', 'added' => 0, 'failed' => 1, 'complete' => false, 'backlogged' => false];
        }
        $ids = $first['ids'];
        if ($ids === []) { return ['added' => 0, 'failed' => 0, 'complete' => true, 'backlogged' => false]; }
        $result = $this->updateNGramsForPages($ids, $deadline);
        $this->logger->infoMessage('Ngram maintenance processed ' . $result['success'] . ' posts; remaining total is unknown.');
        if ($result['failed'] > 0 || ($result['processed'] !== count($ids) && empty($result['deadline_reached']))) {
            return ['error' => 'Ngram post batch failed', 'added' => $result['success'], 'failed' => 1, 'complete' => false, 'backlogged' => false];
        }
        if (!empty($result['deadline_reached']) || ABJ_404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
            return ['added' => $result['success'], 'failed' => 0, 'complete' => false, 'backlogged' => count($ids) === 50];
        }
        $rest = $this->readMissingPostIds(51);
        if (isset($rest['error'])) {
            return ['error' => 'Ngram remaining-post read failed', 'added' => $result['success'], 'failed' => 1, 'complete' => false, 'backlogged' => false];
        }
        $remaining = $rest['ids'];
        $complete = $remaining === [];
        return ['added' => $result['success'], 'failed' => 0, 'complete' => $complete,
            'backlogged' => count($remaining) > 50];
    }

    /**
     * The two prefixed tables the reconciler compares. Resolved here, once, because the
     * post reconciler owns what it reads; no caller chooses a different pair.
     *
     * @return array{ngram:string, permalinks:string}
     */
    private function tableNames(): array {
        $resolver = $this->dbCore->tableNameResolver();
        return [
            'ngram' => $resolver->getPrefixedTableName('abj404_ngram_cache'),
            'permalinks' => $resolver->getPrefixedTableName('abj404_permalink_cache'),
        ];
    }

    /**
     * The one definition of "missing": a permalink-cache row with no n-gram row of type
     * 'post' for its id. A category or tag row that shares the id covers nothing. The
     * batch of ids, the whole-gap count and the maintenance probe all read it here, and
     * this is the one place that decides whether the database gave a usable answer.
     *
     * @param string $columns What to select: 'pc.id' for the ids, 'COUNT(*) AS c' for the gap size.
     * @param int|null $limit Cap on rows returned, null for the whole gap.
     * @return array{rows:array<int|string,mixed>}|array{error:string}
     */
    private function queryMissingPosts(string $columns, ?int $limit = null): array {
        $tables = $this->tableNames();
        $query = "SELECT {$columns} FROM {$tables['permalinks']} pc "
            . "LEFT JOIN {$tables['ngram']} ng ON pc.id = ng.id AND ng.type = 'post' "
            . "WHERE ng.id IS NULL";
        $options = [];
        if ($limit !== null) {
            $query .= ' LIMIT %d';
            $options = ['query_params' => [$limit]];
        }
        $read = ABJ_404_Solution_DatabaseReadResultValidator::confirm(
            $this->dbCore->queryAndGetResults($query, $options), 'Missing-post query');
        if ($read['last_error'] !== '') {
            return ['error' => $read['last_error']];
        }
        return ['rows' => $read['rows']];
    }

    /**
     * Up to $limit ids of posts the n-gram cache is missing. An id that cannot be read as
     * a positive integer fails the whole read: a partial list would look like a complete one.
     *
     * @return array{ids:array<int,int>}|array{error:string}
     */
    private function readMissingPostIds(int $limit): array {
        $read = $this->queryMissingPosts('pc.id', $limit);
        if (isset($read['error'])) {
            return $read;
        }
        $ids = [];
        foreach ($read['rows'] as $row) {
            $id = is_array($row) ? ABJ_404_Solution_ExactInteger::read($row['id'] ?? null, 1) : null;
            if ($id === null) {
                return ['error' => 'Missing-post query returned an unreadable id'];
            }
            $ids[] = $id;
        }
        return ['ids' => $ids];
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
    private function countMissingPosts(): ?int {
        $read = $this->queryMissingPosts('COUNT(*) AS c');
        if (isset($read['error'])) {
            $countError = $read['error'];
            if (!$this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($countError)) {
                $this->logger->warn("Could not measure the missing post ngram backlog: " . $countError);
            }
            return null;
        }

        $rows = $read['rows'];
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
    public function cleanupOrphaned(): array {
        $orphaned = $this->readOrphanedPostIds();
        if (isset($orphaned['error'])) {
            $orphanedError = $orphaned['error'];
            if (!$this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($orphanedError)) {
                $this->logger->errorMessage("Failed to query for orphaned post ngram entries: " . $orphanedError);
            }
            return ['error' => $orphanedError, 'deleted' => 0, 'errors' => 0];
        }

        $found = count($orphaned['ids']) + $orphaned['unreadable'];
        if ($found === 0) {
            $this->logger->debugMessage("No orphaned post ngram entries found.");
            return ['deleted' => 0, 'errors' => 0];
        }

        $this->logger->infoMessage("Found " . $found . " orphaned post ngram entries. Deleting...");

        $deletion = $this->repo->deleteOrphans('post', $orphaned['ids']);
        $deleted = $deletion['deleted'];

        if ($deleted > 0 || $deletion['errors'] > 0) {
            $this->invalidateCoverageCaches();
        }

        return ['deleted' => $deleted, 'errors' => $deletion['errors'] + $orphaned['unreadable']];
    }

    /**
     * The one definition of an orphaned post n-gram row: a row of type 'post' with no permalink-cache row for its
     * id. The full cleanup reads every one; daily maintenance reads a page of them in id order. A timed-out or
     * unconfirmed read is an error, never "no orphans", so neither caller reports a clean cache it never checked.
     *
     * @param int|null $limit Page size for daily maintenance, null for every orphan.
     * @return array{ids:array<int,int>, unreadable:int}|array{error:string} unreadable: rows without a readable
     *     positive id, left in place.
     */
    public function readOrphanedPostIds(?int $limit = null): array {
        $tables = $this->tableNames();
        $query = "SELECT ng.id, ng.type
                  FROM {$tables['ngram']} ng
                  LEFT JOIN {$tables['permalinks']} pc ON ng.id = pc.id AND ng.type = 'post'
                  WHERE ng.type = 'post' AND pc.id IS NULL
                  ORDER BY ng.id";
        $options = ['result_type' => ARRAY_A];
        if ($limit !== null) {
            $query .= ' LIMIT %d';
            $options['query_params'] = [$limit];
        }
        $read = ABJ_404_Solution_DatabaseReadResultValidator::confirm(
            $this->dbCore->queryAndGetResults($query, $options), 'Orphaned post n-gram query');
        if ($read['last_error'] !== '') {
            return ['error' => $read['last_error']];
        }
        $ids = $this->orphanedPostIds($read['rows']);
        return ['ids' => $ids, 'unreadable' => count($read['rows']) - count($ids)];
    }

    /**
     * The ids of the orphan read's rows. A row without a readable positive id is left in place and reported as
     * unreadable, never silently skipped.
     *
     * @param array<int,mixed> $entries
     * @return array<int,int>
     */
    private function orphanedPostIds(array $entries): array {
        $ids = [];
        foreach ($entries as $entry) {
            $id = is_array($entry) ? ABJ_404_Solution_ExactInteger::read($entry['id'] ?? null, 1) : null;
            if ($id !== null) { $ids[] = $id; }
        }
        return $ids;
    }

    /**
     * @param array<int, int> $pageIds
     * @return array{processed:int,success:int,failed:int,deadline_reached:bool}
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

    /** Invalidate coverage after post-only or mixed orphan cleanup. */
    public function invalidateCoverageCaches(): void {
        $coveragePolicy = $this->coveragePolicy;
        if (!is_object($coveragePolicy) || !method_exists($coveragePolicy, 'invalidateCoverageCaches')) {
            throw new RuntimeException('NGramCacheReconciler requires a coverage policy with invalidateCoverageCaches().');
        }
        $coveragePolicy->invalidateCoverageCaches();
    }
}
