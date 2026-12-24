<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Permanently deletes disabled rows from the captured or redirect trash sets.
 *
 * This is data mutation infrastructure for the empty-trash admin handlers. It
 * centralizes the status-set selection so the handlers never build SQL.
 */
class ABJ404_Solution_TrashEmptier {

    /** @var ABJ404_Solution_DatabaseQueryInterface */
    private $dbCore;

    /** @var ABJ404_Solution_ViewReadServiceInterface */
    private $viewRead;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_RedirectsRepositoryInterface Owns the sweep that removes deleted redirects' conditions. */
    private $redirectsRepo;

    /**
     * @param ABJ404_Solution_DatabaseQueryInterface $dbCore
     * @param ABJ404_Solution_ViewReadServiceInterface $viewRead
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_RedirectsRepositoryInterface|null $redirectsRepo This slot did not exist through 4.4.2, and a
     *     request that runs while the plugin updates can still hold that release's PluginLogicAdminActions, which builds
     *     the emptier with three arguments. Without it the repository is the one the service container holds, which is
     *     the one the current caller passes.
     */
    public function __construct($dbCore, $viewRead, $logger, $redirectsRepo = null) {
        $this->dbCore = $dbCore;
        $this->viewRead = $viewRead;
        $this->logger = $logger;
        $this->redirectsRepo = $redirectsRepo !== null ? $redirectsRepo : ABJ404_Solution_ServiceLocator::get('redirects_repository');
    }

    /**
     * Permanently delete the trashed rows of one admin table, in LIMIT-bounded batches.
     *
     * The admin asked for the whole trash to go, so the request keeps deleting batches (ABJ404_Solution_BoundedWriteSweep:
     * a batch of 1,000 rows that halves after a slow statement) until a batch comes back short, which proves nothing
     * trashed is left. A trash too large for the sweep's time budget is not an error: the rows not reached stay in the
     * Trash, where they were, and the outcome says so, so the next Empty Trash continues. The table is the state of the
     * job; no second record of "rows still to delete" exists to fall out of step with it. One DELETE over a trash of
     * hundreds of thousands of rows would hold its locks until it finished and be killed half way by a host's
     * statement limit (KD-510).
     *
     * @param string $sub Admin table slug: abj404_captured or abj404_redirects.
     * @return array{deleted: int, complete: bool, error: string} deleted is how many rows this call removed; complete is
     *     true only when the trash is now empty; error is '' unless a statement failed, which ends the call.
     */
    public function emptyTrash(string $sub): array {
        global $abj404_redirect_types;
        global $abj404_captured_types;

        if ($sub === 'abj404_captured') {
            $statusTypes = is_array($abj404_captured_types) ? $abj404_captured_types : array();
        } else if ($sub === 'abj404_redirects') {
            $statusTypes = is_array($abj404_redirect_types) ? $abj404_redirect_types : array();
        } else {
            $this->logger->errorMessage("Unrecognized type in doEmptyTrash(" . $sub . ")");
            return array('deleted' => 0, 'complete' => false, 'error' => 'Unrecognized trash type (' . $sub . ').');
        }

        $statusList = array();
        foreach ($statusTypes as $statusType) {
            if (is_scalar($statusType)) {
                $statusList[] = (string)$statusType;
            }
        }
        if ($statusList === array()) {
            $this->logger->errorMessage("No trash status types configured in doEmptyTrash(" . $sub . ")");
            return array('deleted' => 0, 'complete' => false, 'error' => 'No trash status types are configured (' . $sub . ').');
        }

        $trashedRows = "disabled = 1 and status in (" . implode(", ", $statusList) . ")";

        // Snapshot the rows about to be deleted so the Trash tab count drops
        // as soon as the page re-renders. Foreground count reads are
        // cache-only (the aggregate is deferred to cron), so invalidating
        // alone would leave the emptied Trash tab showing its old number.
        $countsSync = new ABJ404_Solution_StatusCountsMutationSync($this->dbCore);
        $before = $countsSync->snapshot($trashedRows);

        $sweep = new ABJ404_Solution_BoundedWriteSweep($this->dbCore);
        $drained = $sweep->drain(
            "DELETE FROM {wp_abj404_redirects} WHERE " . $trashedRows . " LIMIT %d",
            array(),
            'trash deletion'
        );
        $this->logger->debugMessage("doEmptyTrash deleted " . $drained['affected'] . " rows. (" . $sub . ")");
        $outcome = array('deleted' => $drained['affected'], 'complete' => $drained['complete'], 'error' => $drained['error']);
        if ($drained['error'] !== '') {
            // A statement may have committed before a false native return. Keep
            // the count cache conservative, but do not apply the snapshot as a
            // confirmed deletion or run the follow-up optimize.
            $this->viewRead->invalidateStatusCountsCache();
            $this->logger->warn($drained['error']);
            // Same reason: if a delete did commit, its redirects' conditions are orphaned now.
            $this->sweepOrphanedConditions();
            return $outcome;
        }

        ABJ404_Solution_RedirectMutationCompletion::complete(array(
            'status-count-invalidation' => function (): void {
                $this->viewRead->invalidateStatusCountsCache();
            },
            // The delta between the snapshot and what is left, so a trash the sweep did not finish still shows
            // exactly the rows that remain.
            'count-sync' => function () use ($countsSync, $before, $trashedRows): void {
                $countsSync->syncSince($before, $trashedRows);
            },
            // Conditions leave with their redirects. The sweep logs its own failure and the next deletion's sweep
            // removes whatever it missed, so a failed sweep does not fail an Empty Trash that has already succeeded.
            'orphaned-conditions' => function (): void {
                $this->sweepOrphanedConditions();
            },
            'optimize' => function (): void {
                // Share daily maintenance ownership and its durable per-table
                // cooldown, including failed or interrupted rebuild attempts.
                $sync = ABJ404_Solution_ServiceLocator::get('sync_utils');
                $lock = $sync->synchronizerAcquireLockTry(ABJ404_Solution_BackgroundLockNames::MAINTENANCE_PASS);
                if (empty($lock)) { return; }
                try {
                    (new ABJ404_Solution_TableSpaceReclaimer(
                        new ABJ404_Solution_TableStorageRepository($this->dbCore), $this->logger, ABJ404_Solution_ServiceLocator::clock()
                    ))->run('redirects');
                } finally {
                    $sync->synchronizerReleaseLock($lock, ABJ404_Solution_BackgroundLockNames::MAINTENANCE_PASS);
                }
            },
        ));
        return $outcome;
    }

    /**
     * Remove the conditions of the redirects the Trash just lost, unless the repository this request holds cannot.
     *
     * KD-567: a request that booted on 4.4.2 can still hold that release's redirects repository (the constructor takes
     * the service container's when its caller passes none), and that class has no deleteOrphanedConditions(). The sweep
     * is a cleanup that the next deletion repeats for every condition whose redirect is gone, so a released repository
     * skips it: an Error here would end the request after the rows were already deleted. Delete with 4.4.2 update
     * support.
     *
     * @return void
     */
    private function sweepOrphanedConditions(): void {
        if (!method_exists($this->redirectsRepo, 'deleteOrphanedConditions')) {
            return;
        }
        $this->redirectsRepo->deleteOrphanedConditions();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_TrashEmptier::class);
}
