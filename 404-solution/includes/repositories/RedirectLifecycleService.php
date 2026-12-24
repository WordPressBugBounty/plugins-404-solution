<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Stored-row status and trash transitions, one row or every row of the
 * selected statuses, including count/cache coherence.
 * Cycle decisions belong to RedirectWriteAdmissionPolicy; callers supply the
 * graph lock's ownership predicate and hold that lock across this workflow.
 * @phpstan-type ImportDenorm array{owner:ABJ404_Solution_RedirectGraphLock,table:string,ids:array<int,int>,service:self|null}
 * // allow-no-test-found: real lifecycle entry points covered by BulkActionsFromTableUITest and RestApiRedirectRefusedWriteTest
 */
final class ABJ404_Solution_RedirectLifecycleService {
    /** @var ABJ404_Solution_DatabaseCore */
    private $core;
    /** @var ABJ404_Solution_Functions */
    private $functions;
    /** @var ABJ404_Solution_RedirectWriteAdmissionPolicy */
    private $admission;
    /** @var ABJ404_Solution_StatusCountsMutationSync */
    private $counts;
    /** @var ABJ404_Solution_RedirectRegexCacheStore */
    private $regexCache;
    /** @var ABJ404_Solution_Logging */
    private $logger;
    /** @var callable(): bool Whether the writer still owns its graph mutation. */
    private $isOwned;
    /** @var ABJ404_Solution_RedirectsDenormMaintenanceService|null Memoized Step 3c maintenance service. */
    private $denormMaintenance = null;
    /** @var ImportDenorm|null */
    private static $importDenorm = null;

    /** @param array{core: ABJ404_Solution_DatabaseCore, functions: ABJ404_Solution_Functions,
     * admission: ABJ404_Solution_RedirectWriteAdmissionPolicy, counts: ABJ404_Solution_StatusCountsMutationSync,
     * regexCache: ABJ404_Solution_RedirectRegexCacheStore, logger: ABJ404_Solution_Logging,
     * isOwned?: callable(): bool} $dependencies */
    public function __construct(array $dependencies) {
        $this->core = $dependencies['core'];
        $this->functions = $dependencies['functions'];
        $this->admission = $dependencies['admission'];
        $this->counts = $dependencies['counts'];
        $this->regexCache = $dependencies['regexCache'];
        $this->logger = $dependencies['logger'];
        $this->isOwned = $dependencies['isOwned'] ?? static function (): bool { return true; };
    }

    /**
     * Delete one redirect for good.
     *
     * @param int|string $id
     * @return string Empty when the database confirmed the delete; otherwise the database's own error text (or a
     *   description when it gave none), for the caller to show: the row may still be there.
     */
    public function deleteRedirect($id): string {
        $cleanedID = absint(sanitize_text_field((string)$id));

        if (is_numeric($id)) {
            $before = $this->counts->snapshot('id = %d', array($cleanedID));
            // Deleting is the admin's explicit act and needs no admission, so a
            // refused read does not block it; it only loses the purge target.
            $stored = $this->readStoredRow($cleanedID);
            $query = "delete from {wp_abj404_redirects} where id = %d";
            $result = $this->core->queryAndGetResults($query, array('query_params' => array($cleanedID)));
            $mutationError = ABJ404_Solution_DatabaseMutationResultValidator::errorOf($result, 'Redirect delete did not confirm success.');
            $steps = array(
                'invalidate-caches' => function (): void { $this->invalidateCaches(); },
                'page-purge' => static function () use ($stored): void {
                    ABJ404_Solution_RedirectPageCachePurge::queueRead($stored);
                },
                // Conditions leave with their redirect. Safe after an uncertain delete too: the sweep only removes
                // rows whose redirect is gone now.
                'orphaned-conditions' => function (): void {
                    $conditions = new ABJ404_Solution_RedirectConditionsRepository($this->core, $this->logger);
                    // KD-567: a request that booted on 4.4.2 can already hold that release's class under this name,
                    // which has no sweep; the next deletion's sweep removes what this one skips. Delete with 4.4.2
                    // update support.
                    if (method_exists($conditions, 'deleteOrphanedConditions')) { // @phpstan-ignore function.alreadyNarrowedType (the class in memory can be 4.4.2's, declared before the swap)
                        $conditions->deleteOrphanedConditions();
                    }
                },
            );
            if ($mutationError !== '') {
                // The statement may have committed before the driver returned
                // false. Purge caches, but do not apply a guessed count delta.
                ABJ404_Solution_RedirectMutationCompletion::complete($steps);
                return $mutationError;
            }
            $steps['count-sync'] = function () use ($before, $cleanedID): void {
                $this->counts->syncSince($before, 'id = %d', array($cleanedID));
            };
            ABJ404_Solution_RedirectMutationCompletion::complete($steps);
            return '';
        }
        return 'Invalid redirect ID.';
    }

    /** Trash every live row sharing a source while the caller holds the graph lock.
     * @param array{id: int, ownership: string} $request
     */
    public function trashSource(array $request): string {
        $read = $this->readStoredRow($request['id']);
        if ($read['last_error'] !== '') { return $read['last_error']; }
        $stored = $read['rows'][0] ?? array();
        if (empty($stored['url']) || !is_string($stored['url'])) { return 'Source redirect not found.'; }
        $lookup = new ABJ404_Solution_RedirectLookupRepository($this->core, $this->functions);
        $result = $lookup->getLiveRowsForNormalizedUrl($stored['url']);
        if ($result['last_error'] !== '') { return $result['last_error']; }
        foreach ($result['rows'] as $row) {
            $rowId = ABJ404_Solution_ExactInteger::readOr($row['id'] ?? null, 1, 0);
            if ($rowId === 0) { return 'Stored source row has an invalid ID.'; }
            $error = $this->changeTrashState(array('id' => $rowId, 'trash' => 1, 'ownership' => $request['ownership']));
            if ($error !== '') { return $error; }
        }
        return '';
    }

    /** @param array{id: int, status: string, ownership: string} $request */
    public function updateStatus(array $request): string {
        $id = absint($request['id']);
        $read = $this->readStoredRow($id);
        // A refused read proves nothing about the row. Treating it as "no row"
        // would skip source-ownership and cycle admission and still run the UPDATE.
        if ($read['last_error'] !== '') { return $read['last_error']; }
        $row = $read['rows'][0] ?? array();
        if ($row !== array()) {
            if (ABJ404_Solution_ExactInteger::readOr($row['disabled'] ?? null, 0, 1) === 0) {
                $error = $this->sourceConflict($row, $id);
                if ($error !== '') { return $error; }
            }
            $this->admission->assertStoredRedirectTerminates(array(
                'row' => $row, 'excludedRedirectId' => $id,
                'status' => (int)$request['status'], 'disabled' => null,
            ));
        }
        $before = $this->counts->snapshot('id = %d', array($id));
        $key = ABJ404_Solution_RedirectQueryKeyStore::statusAssignment($this->core, $row, (int)$request['status']);
        if ($key['last_error'] !== '') { return $key['last_error']; }
        $result = $this->core->queryAndGetResults(
            'UPDATE {wp_abj404_redirects} SET status = %s' . $key['sql'] . ' WHERE id = %d AND ' . $request['ownership'],
            array('query_params' => array_merge(array($request['status']), $key['params'], array($id)))
        );
        $error = ABJ404_Solution_DatabaseMutationResultValidator::errorOf($result, 'Redirect status update did not confirm success.');
        if ($error !== '') {
            if (!array_key_exists('query_succeeded', $result) || $result['query_succeeded'] !== true) {
                ABJ404_Solution_RedirectMutationCompletion::complete(array(
                    'invalidate-caches' => function (): void { $this->invalidateCaches(); },
                    'page-purge' => static function () use ($row, $request): void {
                        if ($row !== array()) {
                            ABJ404_Solution_RedirectPageCachePurge::queueRows(array(
                                $row, array_merge($row, array('status' => $request['status']))
                            ));
                        }
                    },
                ));
            }
            return $error;
        }
        if (!($this->isOwned)()) {
            return 'Redirect graph lock lost: database connection changed during admission or mutation.';
        }
        ABJ404_Solution_RedirectMutationCompletion::complete(array(
            'invalidate-caches' => function (): void { $this->invalidateCaches(); },
            'count-sync' => function () use ($before, $id): void {
                $this->counts->syncSince($before, 'id = %d', array($id));
            },
            'page-purge' => static function () use ($row, $request): void {
                if ($row !== array()) {
                    ABJ404_Solution_RedirectPageCachePurge::queueRows(array($row, array_merge($row, array('status' => $request['status']))));
                }
            },
        ));
        return is_string($result['last_error']) ? $result['last_error'] : '';
    }

    /**
     * Complete the post-write coherence workflow for an admitted redirect edit.
     * The caller holds the outer graph lock across this workflow.
     *
     * An edit changes what the form's fields name and nothing else: a row that was in the trash stays there
     * (bringing it back is the Restore action's job, which runs its own admission), so no step here touches the
     * trash flag.
     *
     * @param array{id: int, before: array<int, array{status:int,disabled:int,count:int}>|null,
     *   storedRow: array<string, mixed>, newSourceUrl: string, status: int|string} $request
     * @return void
     */
    public function completeAdmittedEdit(array $request): void {
        $id = absint($request['id']);
        ABJ404_Solution_RedirectMutationCompletion::complete(array(
            'invalidate-caches' => function (): void { $this->invalidateCaches(); },
            'count-sync' => function () use ($request, $id): void {
                $this->counts->syncSince($request['before'], 'id = %d', array($id));
            },
            'page-purge' => static function () use ($request): void {
                ABJ404_Solution_RedirectPageCachePurge::queueRows(array(
                    $request['storedRow'], array('url' => $request['newSourceUrl'], 'status' => $request['status']),
                ));
            },
            'denorm-recompute' => function () use ($id): void {
                // Step 3c: an edit can change the destination type/target, so recompute
                // the row's denorm display columns from the new final_dest.
                $this->recomputeDenormColumns(array($id));
            },
        ));
    }

    /** @param array{id: int|string, trash: int|string, ownership: string, status?: int|null} $request
     *   Presence of status selects an atomic restore; null preserves the stored status.
     */
    public function changeTrashState(array $request): string {
        $id = $request['id'];
        $trash = $request['trash'];
        $error = '';
        if ($this->functions->regexMatch('[0-9]+', '' . $id)) {
            // Read on trash too: the row is the page-cache purge target either way.
            $read = $this->readStoredRow(absint($id));
            $row = $read['rows'][0] ?? array();
            if (absint($trash) === 0) {
                // Restore is an admission decision: a refused read is not "no row to check".
                // Trash is not (disabling a row cannot close a cycle), so it proceeds
                // and falls back to a whole-site purge below.
                if ($read['last_error'] !== '') { return $read['last_error']; }
                if ($row === array() && array_key_exists('status', $request)) { return 'Redirect not found for restore.'; }
                if ($row !== array()) {
                    $error = $this->sourceConflict($row, absint($id));
                    if ($error !== '') { return $error; }
                    $this->admission->assertStoredRedirectTerminates(array(
                        'row' => $row, 'excludedRedirectId' => absint($id),
                        'status' => $request['status'] ?? null, 'disabled' => 0,
                    ));
                }
            }
            $before = $this->counts->snapshot('id = %d', array(absint($id)));
            $table = $this->core->doTableNameReplacements('{wp_abj404_redirects}');
            // One statement is atomic on both transactional and legacy engines.
            // Admission above examines the final status, never an intermediate enabled row.
            $statusSql = '';
            $params = array(absint(esc_html((string)$trash)));
            if (isset($request['status'])) {
                $key = ABJ404_Solution_RedirectQueryKeyStore::statusAssignment($this->core, $row, $request['status']);
                if ($key['last_error'] !== '') { return $key['last_error']; }
                $statusSql = ', status = %d' . $key['sql'];
                $params = array_merge($params, array($request['status']), $key['params']);
            }
            $params[] = absint($id);
            $result = $this->core->queryAndGetResults(
                'UPDATE `' . $table . '` SET disabled = %d' . $statusSql . ' WHERE id = %d AND ' . $request['ownership'],
                array('query_params' => $params)
            );
            $error = ABJ404_Solution_DatabaseMutationResultValidator::errorOf($result, 'Redirect trash-state update did not confirm success.');
            if ($error !== '') {
                // A false native return does not prove that the row stayed
                // unchanged. Invalidate conservatively, but do not publish a
                // count delta or report the transition as successful.
                ABJ404_Solution_RedirectMutationCompletion::complete(array(
                    'invalidate-caches' => function (): void { $this->invalidateCaches(); },
                    'page-purge' => static function () use ($read): void {
                        ABJ404_Solution_RedirectPageCachePurge::queueRead($read);
                    },
                ));
                return $error;
            }
            // A fenced write may affect no rows after a reconnect. Do not publish
            // cache/count effects against another writer's state without ownership.
            if (!($this->isOwned)()) {
                return 'Redirect graph lock lost: database connection changed during admission or mutation.';
            }
            ABJ404_Solution_RedirectMutationCompletion::complete(array(
                'invalidate-caches' => function (): void { $this->invalidateCaches(); },
                'count-sync' => function () use ($before, $id): void {
                    $this->counts->syncSince($before, 'id = %d', array(absint($id)));
                },
                'page-purge' => static function () use ($read): void {
                    ABJ404_Solution_RedirectPageCachePurge::queueRead($read);
                },
            ));
        } else {
            $error = 'Invalid redirect ID: ' . (string)$id;
        }
        return $error;
    }

    /**
     * Trash every row of the selected statuses (the admin "purge redirects"
     * action). Disabling rows cannot close a cycle, so no graph lock is needed.
     *
     * The admin asked for every row of those statuses, so the request keeps trashing LIMIT-bounded batches
     * (ABJ404_Solution_BoundedWriteSweep) until a batch comes back short. A table too large for the sweep's time
     * budget is not an error: the rows not reached keep their state, rows_affected counts the rows that were trashed,
     * and a repeat purge continues, because the statement matches only live rows (`disabled = 0`) and so never
     * revisits a row it already trashed. One UPDATE over every row of a status would hold its row locks until it
     * finished and be killed half way by a host's statement limit (KD-510).
     *
     * A statement the database refuses ends the purge with status purge_failed: rows_affected is the rows the earlier
     * batches trashed and error is the database's own text, so the notice can say what happened (KD-545). A sweep that
     * ends on its time budget without a refusal ends it with status purge_partial: rows_affected is the rows trashed
     * and the rest of the chosen statuses is still live, so the notice can say another purge continues (KD-584).
     *
     * @param array{types: array<int, int|string>, purgeType: string} $request
     * @return array{status: string, rows_affected: int, redirect_types: array<int, int>, error: string}
     */
    public function trashStatuses(array $request): array {
        $selection = (new ABJ404_Solution_RedirectsRetentionPolicy())->purgeSelection($request);
        if ($selection['status'] === 'invalid_purge_type') {
            $this->logger->debugMessage("Error: An invalid purge type was selected. Type: " .
                    wp_kses_post((string)json_encode($request['purgeType'])));
            return $selection;
        }
        if ($selection['status'] === 'no_valid_types') {
            $this->logger->debugMessage("Error: No valid redirect types were selected. Types: " .
                    wp_kses_post((string)json_encode($selection['redirect_types'])));
            return $selection;
        }
        if ($selection['status'] === 'logs_only') {
            return $selection;
        }

        $redirectTypes = $selection['redirect_types'];
        $affectedRows = "status in (" . implode(',', $redirectTypes) . ")";
        $before = $this->counts->snapshot($affectedRows);
        $sweep = new ABJ404_Solution_BoundedWriteSweep($this->core);
        $purged = $sweep->drain(
            "UPDATE {wp_abj404_redirects} SET disabled = 1 WHERE " . $affectedRows . " AND disabled = 0 LIMIT %d",
            array(),
            'redirect purge'
        );
        $mutationError = $purged['error'];
        if ($mutationError !== '') {
            // Batches that went through before the refusal stay trashed, so the counts follow them (a delta, so zero
            // when the first batch was the one refused) and the administrator is told how many moved and why the rest did not.
            ABJ404_Solution_RedirectMutationCompletion::complete(array(
                'invalidate-caches' => function (): void { $this->invalidateCaches(); },
                'count-sync' => function () use ($before, $affectedRows): void {
                    $this->counts->syncSince($before, $affectedRows);
                },
                'page-purge' => static function () use ($redirectTypes): void {
                    ABJ404_Solution_RedirectPageCachePurge::queueStatuses($redirectTypes);
                },
            ));
            $selection['status'] = 'purge_failed';
            $selection['rows_affected'] = $purged['affected'];
            $selection['error'] = $mutationError;
            $this->logger->warn($mutationError);
            return $selection;
        }

        ABJ404_Solution_RedirectMutationCompletion::complete(array(
            'invalidate-caches' => function (): void { $this->invalidateCaches(); },
            'count-sync' => function () use ($before, $affectedRows): void {
                $this->counts->syncSince($before, $affectedRows);
            },
            'page-purge' => static function () use ($redirectTypes): void {
                ABJ404_Solution_RedirectPageCachePurge::queueStatuses($redirectTypes);
            },
        ));

        // A sweep that spent its time budget with rows still live is not a finished purge: say so, so the notice can
        // tell the administrator that the rest is in place and another purge continues (KD-584).
        $selection['status'] = $purged['complete'] ? 'redirects_purged' : 'purge_partial';
        $selection['rows_affected'] = $purged['affected'];
        return $selection;
    }

    /**
     * The stored row of one id with the read's error kept: empty `rows` plus an
     * empty `last_error` is a row that does not exist, empty `rows` plus an
     * error is a row nobody has seen.
     *
     * @return array{rows: array<int, array<string, mixed>>, last_error: string}
     */
    private function readStoredRow(int $id): array {
        $lookup = new ABJ404_Solution_RedirectLookupRepository($this->core, $this->functions);
        return $lookup->readRedirectsByIDs(array($id));
    }

    /** Fail closed when another row owns the source or the read failed.
     * @param array<string, mixed> $row
     */
    private function sourceConflict(array $row, int $id): string {
        $lookup = new ABJ404_Solution_RedirectLookupRepository($this->core, $this->functions);
        $url = isset($row['url']) && is_string($row['url']) ? $row['url'] : '';
        $other = $lookup->getExistingRedirectForNormalizedUrl($url, $id);
        if (isset($other['last_error']) && is_string($other['last_error']) && $other['last_error'] !== '') { return $other['last_error']; }
        return ABJ404_Solution_ExactInteger::readOr($other['id'] ?? null, 1, 0) > 0
            ? ABJ404_Solution_RedirectWriteAdmissionPolicy::sourceConflictMessage($url) : '';
    }

    /**
     * Finish view and hit updates for confirmed rows even when a later row interrupts the import.
     * @param callable():bool $isOwned The outer graph scope's live check.
     * @param callable():void $operation One bounded import batch.
     */
    public static function runWithImportDenormBatch(string $table, callable $isOwned, callable $operation): void {
        $owner = ABJ404_Solution_RedirectGraphLock::activeOwner();
        if ($owner === null || $owner === (self::$importDenorm['owner'] ?? null)) {
            $operation();
            return;
        }
        $previous = self::$importDenorm;
        self::$importDenorm = array('owner' => $owner, 'table' => $table, 'ids' => array(), 'service' => null);
        try {
            $operation();
        } finally {
            self::completeImportDenorm($previous, $isOwned);
        }
    }

    /**
     * @param ImportDenorm|null $previous
     * @param callable():bool $isOwned
     */
    private static function completeImportDenorm(?array $previous, callable $isOwned): void {
        $batch = self::$importDenorm;
        self::$importDenorm = $previous;
        if ($batch === null || $batch['service'] === null) {
            return;
        }
        $service = $batch['service'];
        try {
            if ($batch['table'] === $service->core->doTableNameReplacements('{wp_abj404_redirects}') && $isOwned()) {
                $service->recomputeDenormColumns($batch['ids']);
            }
        } catch (Throwable $failure) {
            // These columns are derived. An interrupted write is reported by the import's row handling.
            try {
                $service->logger->warnCaught('Could not update the imported redirects\' view columns and hit counts.', $failure);
            } catch (Throwable $loggingFailure) {
                abj404_logPhpFallback('logger-internal', 'Import view update failed: ' . $failure->getMessage()
                    . '. The plugin logger also failed: ' . $loggingFailure->getMessage());
            }
        }
    }

    /**
     * Recompute the dest_for_view / published_status denorm columns for the
     * given redirect ids via the Step 3c maintenance service, built from this
     * service's own injected core + logger. The maintenance write degrades
     * gracefully on a schema-drifted / read-only host, so no extra guard is
     * needed here.
     *
     * A new or re-pointed redirect also gets the hits its URL already has from the logs_hits rollup
     * ($seedHits), so it does not read 0 until the next full rollup pass. The high-frequency captured-404
     * insert opts out: its URL was just first requested, so the rollup's own tail pass counts it.
     *
     * @param array<int, int> $ids
     * @param bool $seedHits Whether to show the redirects the hits their URL already has.
     * @return void
     */
    public function recomputeDenormColumns(array $ids, bool $seedHits = true): void {
        if ($seedHits && self::$importDenorm !== null
                && self::$importDenorm['owner'] === ABJ404_Solution_RedirectGraphLock::activeOwner()
                && self::$importDenorm['table'] === $this->core->doTableNameReplacements('{wp_abj404_redirects}')) {
            foreach ($ids as $id) {
                if ($id > 0) {
                    self::$importDenorm['ids'][$id] = $id;
                    self::$importDenorm['service'] = $this;
                }
            }
            return;
        }
        if ($this->denormMaintenance === null) {
            $this->denormMaintenance = new ABJ404_Solution_RedirectsDenormMaintenanceService(
                $this->core,
                $this->logger
            );
        }
        $this->denormMaintenance->recomputeByRedirectIds($ids);
        if ($seedHits) {
            $this->denormMaintenance->seedHitsForRedirectIds($ids);
        }
    }

    /** Invalidate shared redirect mutation caches after a row changes. */
    public function invalidateCaches(): void {
        ABJ404_Solution_RedirectMutationCompletion::complete(array(
            'status-count-caches' => static function (): void {
                ABJ404_Solution_ServiceLocator::get('view_read_service')->invalidateStatusCountsCache();
            },
            'regex-cache' => function (): void { $this->regexCache->clear(); },
        ));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectLifecycleService::class);
}
