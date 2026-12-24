<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Bounded duplicate redirect scanning and deletion for maintenance continuations.
 *
 * The scan cursor is a primary-key boundary. A URL group may be replayed when
 * its deletion reaches the per-slice limit; choosing the survivor again is
 * deliberate and keeps a committed delete safe before checkpoint persistence.
 *
 * Discovery of which URLs have duplicates is read-only and lives in
 * ABJ404_Solution_RedirectDuplicateCandidateScanner; this class owns the slice protocol (limits, cursor, result)
 * and everything that writes: survivor choice and deletion.
 *
 * @phpstan-import-type DuplicateScan from ABJ404_Solution_RedirectDuplicateCandidateScanner
 * @phpstan-import-type DuplicateCandidate from ABJ404_Solution_RedirectDuplicateCandidateScanner
 * @phpstan-type DuplicateLimits array{batch_size:int,max_batches:int,timeout:ABJ404_Solution_StatementTimeout|null}
 */
// allow-no-test-found: public daily-cron duplicate convergence and replay coverage lives in tests/MaintenanceContinuationDuplicateCleanupIntegrationTest.php.
class ABJ404_Solution_RedirectDuplicatesRepository {

    /** @var ABJ404_Solution_CleanupQuerySession */
    private $querySession;

    /** @var ABJ404_Solution_RedirectDuplicateCandidateScanner Finds the next URLs that exist more than once. */
    private $scanner;

    /** @var ABJ404_Solution_RedirectsRepositoryInterface|null Owns the sweep that removes deleted redirects' conditions; null until a deletion needs it. */
    private $redirectsRepo;

    /** @var bool DELETE execution/result failure requires conservative invalidation. */
    private $destructiveUncertain = false;

    /**
     * @param ABJ404_Solution_RedirectsRepositoryInterface|null $redirectsRepo This slot did not exist through 4.4.2, and a
     *     request that runs while the plugin updates can still hold that release's RedirectsCleanupRepository, which
     *     builds this with the query session alone. Without it the repository is the one the service container holds,
     *     looked up when a deletion needs it (the one the current caller passes).
     */
    public function __construct(
        ABJ404_Solution_CleanupQuerySession $querySession,
        ?ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepo = null
    ) {
        $this->querySession = $querySession;
        $this->scanner = new ABJ404_Solution_RedirectDuplicateCandidateScanner($querySession);
        $this->redirectsRepo = $redirectsRepo;
    }

    /**
     * Preserve the legacy uncheckpointed API while using bounded primary-key
     * slices. The raw limits are passed back to begin(), never its normalized
     * timeout=null value.
     *
     * @param array<string,mixed> $limits
     */
    public function removeDuplicates(array $limits = array()): int {
        $normalized = $this->querySession->begin($limits);
        $scan = null;
        $removed = 0;
        for ($batch = 0; $batch < $normalized['max_batches']; $batch++) {
            $outcome = $this->slice(array('scan' => $scan, 'limits' => $limits));
            $removed += $outcome['removed'];
            $failure = $outcome['failure'];
            if ($failure !== '') {
                break;
            }
            $scan = $outcome['duplicate_scan'];
            if ($outcome['complete']) {
                break;
            }
        }
        return $removed;
    }

    /**
     * Execute one replay-safe duplicate scan slice.
     *
     * @param array<string,mixed> $request
     * @return array{removed:int,complete:bool,duplicate_scan:(DuplicateScan|null),failure:string}
     */
    public function slice(array $request): array {
        $rawLimits = $request['limits'] ?? array();
        $parsedLimits = $this->parseLimits($rawLimits);
        if ($parsedLimits === null) {
            return $this->result(0, false, null, 'duplicate scan limits were not an array');
        }
        try {
            $limits = $this->querySession->begin($parsedLimits);
        } catch (InvalidArgumentException $e) {
            return $this->result(0, false, null, 'duplicate scan limits were invalid: ' . $e->getMessage());
        }
        $this->destructiveUncertain = false;
        $requestedScan = array_key_exists('scan', $request) ? $request['scan'] : null;
        $fresh = $requestedScan === null;
        if ($fresh) {
            $maxId = $this->scanner->snapshotMaxId();
            if ($maxId === null) {
                return $this->result(0, false, null, $this->querySession->failure());
            }
            $scan = array('after_id' => 0, 'max_id' => $maxId);
        } else {
            $scan = $this->validScan($requestedScan);
            if ($scan === null) {
                return $this->result(0, false, null, 'duplicate scan cursor was malformed');
            }
        }
        $originalScan = $scan;
        if ($scan['after_id'] >= $scan['max_id']) {
            return $this->result(0, true, $scan, '');
        }

        $range = $this->scanner->readRange($scan, $limits['batch_size']);
        if ($range === null) {
            return $this->result(0, false, $fresh ? null : $originalScan, $this->querySession->failure());
        }
        $reconciled = $this->reconcileCandidates(array(
            'scan' => $range['scan'],
            'last_id' => $range['last_id'],
            'candidates' => $range['candidates'],
            'limits' => $limits,
        ));
        $resultScan = $fresh && $reconciled['failure'] !== '' ? null : $reconciled['scan'];
        return $this->result(
            $reconciled['removed'],
            $reconciled['complete'],
            $resultScan,
            $reconciled['failure']
        );
    }

    /**
     * Keep the query-session input string-keyed before its strict limit
     * validator receives it. Values remain untouched so begin() owns range
     * and unknown-key errors.
     *
     * @param mixed $rawLimits
     * @return array<string,mixed>|null
     */
    private function parseLimits($rawLimits): ?array {
        if (!is_array($rawLimits)) {
            return null;
        }
        $limits = array();
        foreach ($rawLimits as $key => $value) {
            if (!is_string($key)) {
                return null;
            }
            $limits[$key] = $value;
        }
        return $limits;
    }

    /**
     * Reconcile candidate URL groups after the bounded primary-key reads.
     *
     * @param array{scan:DuplicateScan,last_id:int,candidates:list<DuplicateCandidate>,limits:DuplicateLimits} $work
     * @return array{removed:int,complete:bool,scan:DuplicateScan,failure:string}
     */
    private function reconcileCandidates(array $work): array {
        $scan = $work['scan'];
        $lastId = $work['last_id'];
        $candidates = $work['candidates'];
        $limits = $work['limits'];
        $removed = 0;
        $candidateAfter = $scan['after_id'];
        foreach ($candidates as $candidate) {
            $cursorBeforeCandidate = $candidateAfter;
            $affected = null;
            $lockFailure = $this->querySession->withRedirectGraphOwnership(
                function (string $ownershipPredicate) use ($candidate, $limits, &$affected): void {
                    $survivorId = $this->survivorId($candidate['url']);
                    if ($survivorId === null) {
                        $affected = 0;
                        return;
                    }
                    $affected = $this->deleteExtras(array(
                        'url' => $candidate['url'],
                        'survivor_id' => $survivorId,
                        'batch_size' => $limits['batch_size'],
                        'ownership_predicate' => $ownershipPredicate,
                    ));
                }
            );
            if ($affected === null) {
                return array(
                    'removed' => $removed,
                    'complete' => false,
                    'scan' => $scan,
                    'failure' => $this->querySession->failure(),
                );
            }
            // A committed delete still receives cache/count completion when
            // ownership is discovered lost only after the SQL returns.
            $removed += $affected;
            if ($lockFailure !== '' || $this->querySession->failure() !== '') {
                return array(
                    'removed' => $removed,
                    'complete' => false,
                    'scan' => $scan,
                    'failure' => $this->querySession->failure() !== ''
                        ? $this->querySession->failure() : $lockFailure,
                );
            }
            if ($affected >= $limits['batch_size']) {
                $heldScan = $scan;
                $heldScan['after_id'] = $cursorBeforeCandidate;
                return array(
                    'removed' => $removed,
                    'complete' => false,
                    'scan' => $heldScan,
                    'failure' => '',
                );
            }
            $candidateAfter = $candidate['id'];
        }

        $nextAfter = count($candidates) < $limits['batch_size'] ? $lastId : $candidateAfter;
        $nextScan = $scan;
        $nextScan['after_id'] = $nextAfter;
        return array(
            'removed' => $removed,
            'complete' => $nextAfter >= $scan['max_id'],
            'scan' => $nextScan,
            'failure' => '',
        );
    }

    /** @return int|null Null for a confirmed empty group or a recorded read failure. */
    private function survivorId(string $url): ?int {
        // allow-unbounded-select: the statement ends with "LIMIT 1" (the LIMIT lands in a separate concatenated string than SELECT/FROM)
        $result = $this->querySession->query(
            'SELECT id FROM {wp_abj404_redirects} WHERE url = %s ORDER BY CASE status '
            . 'WHEN ' . (int)ABJ404_STATUS_MANUAL . ' THEN 0 '
            . 'WHEN ' . (int)ABJ404_STATUS_REGEX . ' THEN 1 '
            . 'WHEN ' . (int)ABJ404_STATUS_AUTO . ' THEN 2 '
            . 'WHEN ' . (int)ABJ404_STATUS_CAPTURED . ' THEN 3 '
            . 'ELSE 4 END ASC, timestamp DESC, id DESC LIMIT 1',
            array('query_params' => array($url)),
            'duplicate survivor lookup'
        );
        if ($this->querySession->failure() !== '') {
            return null;
        }
        $rows = $result['rows'] ?? null;
        // A cleanup can remove the whole group before this slice takes ownership.
        if ($rows === []) {
            return null;
        }
        $row = is_array($rows) ? ($rows[0] ?? null) : null;
        $id = is_array($row) ? ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1) : null;
        if ($id === null) {
            $this->querySession->noteFailure('duplicate survivor lookup omitted a valid id');
            return null;
        }
        return $id;
    }

    /**
     * @param array{url:string,survivor_id:int,batch_size:int,ownership_predicate:string} $operation
     * @return int|null
     */
    private function deleteExtras(array $operation): ?int {
        $url = $operation['url'];
        $survivorId = $operation['survivor_id'];
        $batchSize = $operation['batch_size'];
        $ownershipPredicate = $operation['ownership_predicate'];
        // The statement may commit before reconnect/result harvesting fails;
        // queue before execution so an uncertain write cannot leave stale page
        // cache state behind.
        ABJ404_Solution_RedirectPageCachePurge::queueUrls(array($url));
        $result = $this->querySession->query(
            'DELETE FROM {wp_abj404_redirects} WHERE url = %s AND id <> %d AND ('
                . $ownershipPredicate . ') LIMIT %d',
            array('query_params' => array($url, $survivorId, $batchSize)),
            'duplicate extras deletion'
        );
        if ($this->querySession->failure() !== '') {
            $this->destructiveUncertain = true;
            return null;
        }
        $affected = ABJ404_Solution_ExactInteger::read($result['rows_affected'] ?? null, 0);
        if ($affected === null) {
            $this->destructiveUncertain = true;
            $this->querySession->noteFailure('duplicate extras deletion omitted a valid affected count');
            return null;
        }
        return $affected;
    }

    /**
     * @param mixed $scan
     * @return DuplicateScan|null
     */
    private function validScan($scan): ?array {
        if (!is_array($scan)) {
            return null;
        }
        $afterId = $scan['after_id'] ?? null;
        $maxId = $scan['max_id'] ?? null;
        if (!is_int($afterId) || !is_int($maxId) || $afterId < 0 || $maxId < $afterId) {
            return null;
        }
        $validated = array();
        foreach ($scan as $key => $value) {
            if (!is_string($key)) {
                return null;
            }
            $validated[$key] = $value;
        }
        $validated['after_id'] = $afterId;
        $validated['max_id'] = $maxId;
        return $validated;
    }

    /**
     * @param DuplicateScan|null $scan
     * @return array{removed:int,complete:bool,duplicate_scan:(DuplicateScan|null),failure:string}
     */
    private function result(int $removed, bool $complete, ?array $scan, string $failure): array {
        // The slice's own failure is recorded first, so it stays the reported one whether or not the cleanup that
        // follows a deletion succeeds; a failed invalidation then propagates to the caller unchanged.
        if ($failure !== '') {
            $this->querySession->noteFailure($failure);
        }
        if ($removed > 0 || $this->destructiveUncertain) {
            // Conditions leave with their redirects. A failed sweep is recorded as this slice's failure (the
            // deletion itself committed); the next deletion's sweep removes what it missed.
            if ($this->redirectsRepo === null) {
                $this->redirectsRepo = ABJ404_Solution_ServiceLocator::get('redirects_repository');
            }
            // KD-567: a request that booted on 4.4.2 can hold that release's repository, which has no sweep; the next
            // deletion's sweep removes what this one skips. Delete with 4.4.2 update support.
            $sweepError = method_exists($this->redirectsRepo, 'deleteOrphanedConditions')
                ? $this->redirectsRepo->deleteOrphanedConditions() : '';
            if ($sweepError !== '') {
                $this->querySession->noteFailure('orphaned redirect conditions cleanup: ' . $sweepError);
            }
            ABJ404_Solution_ServiceLocator::get('view_read_service')->invalidateStatusCountsCache();
        }
        return array(
            'removed' => $removed,
            'complete' => $complete,
            'duplicate_scan' => $scan,
            'failure' => $failure,
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectDuplicatesRepository::class);
}
