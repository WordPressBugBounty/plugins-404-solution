<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: public retention status and coherence coverage in tests/DataAccessDeletionByStatusTest.php and tests/DataAccessDeletionMixedScopeTest.php.
/**
 * Bounded redirect deletion with the same cache and status-count coherence as
 * the individual redirect write path.
 *
 * @phpstan-type BatchLimits array{batch_size:int,max_batches:int,timeout:ABJ404_Solution_StatementTimeout|null}
 * @phpstan-type BatchOperation array{
 *   query:string,
 *   log_row:callable(array<string,mixed>):void,
 *   limits:BatchLimits,
 *   ownership_predicate:string,
 *   delete_predicate:string,
 *   counts:ABJ404_Solution_StatusCountsMutationSync,
 *   handled:int
 * }
 */
class ABJ404_Solution_RedirectBatchDeletion {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    private $redirectsRepo;

    /** @var ABJ404_Solution_CleanupQuerySession */
    private $querySession;

    /**
     * @param array{dbCore: ABJ404_Solution_DatabaseCore,
     *   redirectsRepo: ABJ404_Solution_RedirectsRepositoryInterface,
     *   querySession: ABJ404_Solution_CleanupQuerySession} $dependencies
     */
    public function __construct(array $dependencies) {
        $this->dbCore = $dependencies['dbCore'];
        $this->redirectsRepo = $dependencies['redirectsRepo'];
        $this->querySession = $dependencies['querySession'];
    }

    /** Delete each selected redirect page in one SQL write instead of one
     * query per redirect, while preserving the same status-count/cache updates
     * as RedirectWriteService::deleteRedirect().
     * @param string $query A cleanup SELECT whose rows include a numeric id.
     * @param callable(array<string,mixed>):void $logRow
     * @param BatchLimits $limits
     * @param string $deletePredicate SQL eligibility condition to recheck at DELETE time.
     */
    public function deleteMatches(string $query, callable $logRow, array $limits, string $deletePredicate = ''): int {
        $handled = 0;
        $counts = new ABJ404_Solution_StatusCountsMutationSync($this->dbCore);
        for ($batch = 0; $batch < $limits['max_batches']; $batch++) {
            $continue = true;
            $lockFailure = $this->querySession->withRedirectGraphOwnership(
                function (string $ownershipPredicate) use (
                    $query, $limits, $logRow, $counts, $deletePredicate, &$handled, &$continue
                ): void {
                    /** @var BatchOperation $operation */
                    $operation = array(
                        'query' => $query,
                        'log_row' => $logRow,
                        'limits' => $limits,
                        'ownership_predicate' => $ownershipPredicate,
                        'delete_predicate' => $deletePredicate,
                        'counts' => $counts,
                        'handled' => $handled,
                    );
                    $continue = $this->deleteOneBatch($operation);
                    $handled = $operation['handled'];
                }
            );
            if ($lockFailure !== '' || $this->querySession->failure() !== '' || !$continue) {
                break;
            }
        }
        return $handled;
    }

    /** Execute one bounded SELECT/read/DELETE sequence while graph-owned. */
    /**
     * @param BatchOperation $operation
     */
    private function deleteOneBatch(array &$operation): bool {
        $query = $operation['query'];
        $logRow = $operation['log_row'];
        $limits = $operation['limits'];
        $ownershipPredicate = $operation['ownership_predicate'];
        $counts = $operation['counts'];
        $result = $this->querySession->query($query . ' LIMIT ' . $limits['batch_size'],
            array('log_errors' => true), 'redirect cleanup SELECT');
        if ($this->querySession->failure() !== '') {
            return false;
        }
        $rows = is_array($result['rows'] ?? null) ? $result['rows'] : array();
        if ($rows === array()) {
            return false;
        }

        $ids = array();
        $validRows = array();
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            $id = ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1);
            if ($id === null) { continue; }
            $ids[] = $id;
            $validRows[] = $row;
        }
        if ($ids === array()) {
            return false;
        }

        $idList = implode(',', array_map('intval', $ids));
        // $where names the batch for the count snapshot and sync; the DELETE spells the same key list itself, so
        // the bound on the write (one LIMIT-sized batch of ids) is visible where the statement is built.
        $where = 'id IN (' . $idList . ')';
        $before = $counts->snapshot($where);
        $storedRead = $this->redirectsRepo->readRedirectsByIDs($ids);
        $deletePredicate = $operation['delete_predicate'];
        $deleted = $this->querySession->query(
            'DELETE FROM {wp_abj404_redirects} WHERE id IN (' . $idList . ') AND (' . $ownershipPredicate . ')'
                . ($deletePredicate === '' ? '' : ' AND (' . $deletePredicate . ')'),
            array('log_errors' => true),
            'redirect cleanup DELETE'
        );
        $failure = $this->querySession->failure();
        $affected = ABJ404_Solution_ExactInteger::read($deleted['rows_affected'] ?? null, 0);
        if ($failure !== '' || $affected === null) {
            if ($failure === '') {
                $this->querySession->noteFailure(
                    'redirect cleanup DELETE: result omitted a valid rows_affected count'
                );
            }
            $this->completeUncertainBatch($storedRead, $before, $where, $counts);
            return false;
        }
        if ($affected <= 0) {
            $this->completeUncertainBatch($storedRead, $before, $where, $counts);
            return false;
        }

        $operation['handled'] += $affected;
        ABJ404_Solution_RedirectPageCachePurge::queueRead($storedRead);
        // Report row-level success only when the whole selected set was
        // deleted. A failed or partial write must remain retriable.
        if ($affected === count($ids)) {
            foreach ($validRows as $row) {
                $logRow($row);
            }
        }
        $this->completeBatchMutation($before, $where, $counts);
        return $affected >= count($ids) && count($rows) >= $limits['batch_size'];
    }

    /** Complete cache/count work after a confirmed batch mutation.
     * @param array<int,array{status:int,disabled:int,count:int}>|null $before
     */
    private function completeBatchMutation($before, string $where,
            ABJ404_Solution_StatusCountsMutationSync $counts): void {
        ABJ404_Solution_RedirectMutationCompletion::complete(array(
            'status-count-invalidation' => static function (): void {
                ABJ404_Solution_ServiceLocator::get('view_read_service')->invalidateStatusCountsCache();
            },
            'regex-cache' => function (): void { $this->redirectsRepo->clearRegexRedirectsCache(); },
            // Conditions leave with their redirects. A failed sweep is recorded as this cleanup's failure (the
            // deletion itself committed) and the next deletion's sweep removes what it missed.
            'orphaned-conditions' => function (): void {
                // KD-567: a request that booted on 4.4.2 can hold that release's repository, which has no sweep; the
                // next deletion's sweep removes what this one skips. Delete with 4.4.2 update support.
                if (!method_exists($this->redirectsRepo, 'deleteOrphanedConditions')) {
                    return;
                }
                $error = $this->redirectsRepo->deleteOrphanedConditions();
                if ($error !== '') {
                    $this->querySession->noteFailure('orphaned redirect conditions cleanup: ' . $error);
                }
            },
            'count-sync' => function () use ($counts, $before, $where): void {
                $counts->syncSince($before, $where);
            },
        ));
    }

    /** Complete conservatively when DELETE execution or its count is uncertain.
     * @param array{rows:array<int,array<string,mixed>>,last_error:string} $storedRead
     * @param array<int,array{status:int,disabled:int,count:int}>|null $before
     */
    private function completeUncertainBatch($storedRead, $before, string $where,
            ABJ404_Solution_StatusCountsMutationSync $counts): void {
        ABJ404_Solution_RedirectPageCachePurge::queueRead($storedRead);
        try {
            $this->completeBatchMutation($before, $where, $counts);
        } catch (Throwable $completionFailure) {
            // Preserve the first native SQL failure at the cleanup boundary.
            if ($this->querySession->failure() === '') {
                throw $completionFailure;
            }
            $causeChain = array();
            for ($cause = $completionFailure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                $causeChain[] = get_class($cause) . ' (code ' . (string)$cause->getCode() . '): ' . $cause->getMessage();
            }
            ABJ404_Solution_ServiceLocator::get('logging')->warnCaught(
                'RedirectBatchDeletion: conservative completion failed after an uncertain DELETE; '
                    . 'the primary SQL failure remains authoritative. Secondary cause chain: '
                    . implode(' <- ', $causeChain),
                $completionFailure
            );
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectBatchDeletion::class);
}
