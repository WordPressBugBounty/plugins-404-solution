<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../redirects/RedirectCanonicalUrl.php';
require_once __DIR__ . '/../redirects/RedirectChainTraversal.php';
require_once __DIR__ . '/RedirectsLiveColumnSet.php';
require_once __DIR__ . '/RedirectSourcePersistence.php';
require_once __DIR__ . '/RedirectUpdateStatement.php';
require_once __DIR__ . '/RedirectGraphLock.php';
require_once __DIR__ . '/RedirectLifecycleService.php';
require_once __DIR__ . '/RedirectEditWriter.php';

/**
 * Application service for redirect row mutations.
 *
 * This keeps write validation, status-count invalidation, and regex-cache
 * invalidation out of the frontend redirect lookup repository.
 */
class ABJ404_Solution_RedirectWriteService {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_RedirectRegexCacheStore */
    private $regexCacheStore;

    /** @var ABJ404_Solution_RedirectChainTraversal|null */
    private $chainWalker;

    /** @var string Request-local error for the int-returning insert API. */
    private $lastWriteError = '';

    /** @var ''|'source-owned' Structured admission refusal, separate from database errors. */
    private $lastWriteRefusalReason = '';

    /** @var ABJ404_Solution_RedirectGraphLock|null Held across admission and persistence. */
    private $graphLock = null;

    /** @var ABJ404_Solution_PluginLogicUrlNormalization|null */
    private $urlNormalization;

    /** @var ABJ404_Solution_RedirectLifecycleService|null Memoized lifecycle service. */
    private $lifecycle = null;

    /** @var ABJ404_Solution_RedirectEditWriter|null Memoized admitted-edit persister. */
    private $editWriter = null;

    /** @var ABJ404_Solution_StatusCountsMutationSync|null Memoized cached-count delta writer. */
    private $countsSync = null;

    /** @var ABJ404_Solution_RedirectWriteAdmissionPolicy|null Memoized write-admission rules. */
    private $admissionPolicy = null;

    /**
     * Memoized view of the columns the live redirects table actually has, so
     * an install whose upgrade never added engine/score/canonical_url loses
     * those values instead of the whole row.
     *
     * @var ABJ404_Solution_RedirectsLiveColumnSet|null
     */
    private $liveColumns = null;

    private ?ABJ404_Solution_RedirectSourcePersistence $sourcePersistence = null;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param array{functions?: ABJ404_Solution_Functions, logging?: ABJ404_Solution_Logging,
     *   regexCacheStore?: ABJ404_Solution_RedirectRegexCacheStore,
     *   urlNormalization?: ABJ404_Solution_PluginLogicUrlNormalization|null,
     *   chainWalker?: ABJ404_Solution_RedirectChainTraversal|null} $dependencies Omitted or null keys resolve lazily.
     */
    public function __construct(ABJ404_Solution_DatabaseCore $dbCore, array $dependencies = array()) {
        $this->dbCore = $dbCore;
        $this->f = $dependencies['functions'] ?? ABJ404_Solution_ServiceLocator::get('functions');
        $this->logger = $dependencies['logging'] ?? ABJ404_Solution_ServiceLocator::get('logging');
        $this->regexCacheStore = $dependencies['regexCacheStore'] ?? new ABJ404_Solution_RedirectRegexCacheStore();
        $this->urlNormalization = $dependencies['urlNormalization'] ?? null;
        $this->chainWalker = $dependencies['chainWalker'] ?? null;
    }

    /** @return ABJ404_Solution_PluginLogicUrlNormalization */
    private function urlNormalization() {
        if ($this->urlNormalization !== null) {
            return $this->urlNormalization;
        }
        return ABJ404_Solution_ServiceLocator::get('plugin_logic')->urlNormalization();
    }

    /**
     * @param int|string $id
     * @return string Empty when the delete was confirmed, else the database's own error text.
     */
    public function deleteRedirect($id): string {
        return $this->lifecycleService()->deleteRedirect($id);
    }

    public function setupRedirect(ABJ404_Solution_RedirectSpec $spec): int {
        $status = ABJ404_Solution_ExactInteger::readOr($spec->getStatus(), PHP_INT_MIN, -1);
        return $this->setupRedirectWithPolicy($spec, array(
            'source_conflict_scope' => $status === ABJ404_STATUS_AUTO ? 'manual' : 'none',
        ));
    }

    public function setupRedirectIfSourceAbsent(ABJ404_Solution_RedirectSpec $spec): int {
        return $this->setupRedirectWithPolicy($spec, array('source_conflict_scope' => 'any'));
    }

    /** @param list<string> $spellings @return int|null Null asks the import to use its ordered lookup. */
    public function trySetupNewImportRedirect(ABJ404_Solution_RedirectSpec $spec, string $predicate, array $spellings): ?int {
        $this->lastWriteError = '';
        $this->lastWriteRefusalReason = '';
        try {
            $id = $this->insertAdmittedRedirect($spec, array('source_conflict_scope' => 'none'), array(
                'predicate' => $predicate, 'spellings' => $spellings,
            ));
        } catch (ABJ404_Solution_RedirectCycleException $e) {
            // allow-silent-catch: null sends the row through the import's ordered path, which reports a duplicate first and otherwise raises this cycle again for that row.
            return null;
        }
        return $id === 0 && $this->lastWriteError === '' ? null : $id;
    }

    public function getLastWriteError(): string {
        return $this->lastWriteError;
    }

    /** @return ''|'source-owned' Lets durable delivery distinguish supersession from storage failure. */
    public function getLastWriteRefusalReason(): string {
        return $this->lastWriteRefusalReason;
    }

    /**
     * @param ABJ404_Solution_RedirectSpec $spec
     * @param array{source_conflict_scope: 'any'|'manual'|'none'} $policy
     * @return int
     */
    private function setupRedirectWithPolicy(ABJ404_Solution_RedirectSpec $spec, array $policy): int {
        $this->lastWriteError = '';
        $this->lastWriteRefusalReason = '';
        // All writers share source admission, including capture and automatic
        // redirects. Otherwise a capture can race a manual promotion.
        return $this->serializeGraphMutation(function () use ($spec, $policy): int {
            return $this->insertAdmittedRedirect($spec, $policy);
        }, static function (string $error): int { return 0; });
    }

    /** @param array{source_conflict_scope: 'any'|'manual'|'none'} $policy
     *  @param array{predicate:string,spellings:list<string>}|null $import
     *  @phpstan-impure */
    private function insertAdmittedRedirect(ABJ404_Solution_RedirectSpec $spec, array $policy, ?array $import = null): int {
        $fromURL = $spec->getFromURL();
        $status = $spec->getStatus();
        $statusAsInt = ABJ404_Solution_ExactInteger::read($status, PHP_INT_MIN);
        // A rule a person writes may only carry a code the front end can serve (KD-479). Every writer (the Add
        // form, an import, WP-CLI, the REST routes) reaches this point, so none can store one that is not.
        $codeRefusal = ABJ404_Solution_RedirectCodePolicy::insertRefusal($statusAsInt, $spec->getCode());
        if ($codeRefusal !== '') {
            $this->logger->warn('Redirect refused. ' . $codeRefusal . ' From: ' . esc_url($fromURL));
            $this->lastWriteError = $codeRefusal;
            return 0;
        }
        // The same gate holds an external destination to the shared scheme rule (KD-588): a stored
        // javascript: or data: address is code a visitor's browser would run, so no writer may store one.
        $schemeRefusal = ABJ404_Solution_RedirectDestinationScheme::storageRefusal($spec->getType(), $spec->getFinalDest());
        if ($schemeRefusal !== '') {
            $this->logger->warn('Redirect refused. ' . $schemeRefusal . ' From: ' . esc_url($fromURL));
            $this->lastWriteError = $schemeRefusal;
            return 0;
        }
        // Regex sources are programs, so preserve the raw-input grammar
        // check before URL normalization can erase control bytes. Admission
        // below validates the same pattern again after canonicalization for
        // the pattern that will actually be persisted and matched.
        if (!$this->admissionPolicy()->regexSourceIsAdmissibleForStatus($statusAsInt, $fromURL)) {
            return 0;
        }
        // One write boundary owns generated source identity, including the
        // INSERT...SELECT absence check used by evidence capture. Admission,
        // source ownership, and SQL persistence all share this one key.
        if ($statusAsInt !== null) {
            $fromURL = $this->urlNormalization()->normalizeRedirectSourceForStatus($fromURL, $statusAsInt);
            if ($statusAsInt !== ABJ404_STATUS_REGEX) {
                $fromURL = ABJ404_Solution_ServiceLocator::get('query_string_helper')->redirectSourceKey($fromURL, $spec->getQueryMode(),
                    in_array($statusAsInt, array(ABJ404_STATUS_AUTO, ABJ404_STATUS_CAPTURED), true));
            }
            $spec = $spec->withFromURL($fromURL);
        }
        if (!$this->admissionPolicy()->insertIsAllowed($spec, function (): bool {
            return $this->liveColumns()->has('query_mode');
        })) {
            return 0;
        }
        if ($statusAsInt === null) {
            return 0;
        }
        $insertId = 0;

        if (!ABJ404_Solution_ServiceLocator::get('request_context')->ignore_doprocess) {
            $now = $spec->getTimestamp() ?? ABJ404_Solution_ServiceLocator::clock()->now();
            $redirectsTable = $this->dbCore->doTableNameReplacements("{wp_abj404_redirects}");
            $canonicalUrl = ABJ404_Solution_RedirectCanonicalUrl::compute($fromURL);
            $target = array(
                'table' => $redirectsTable, 'sourceUrl' => $fromURL, 'timestamp' => $now, 'canonicalUrl' => $canonicalUrl,
                'sourceConflictScope' => $policy['source_conflict_scope'], 'liveColumns' => $this->liveColumns(),
                'ownershipPredicate' => $import['predicate'] ?? $this->graphOwnershipPredicate(),
            );
            if ($import !== null) { $target['importSourceSpellings'] = $import['spellings']; }
            $this->sourcePersistence ??= new ABJ404_Solution_RedirectSourcePersistence(
                $this->dbCore, $this->f, $this->admissionPolicy(), $this->countsSync()
            );
            $write = $this->sourcePersistence->store($spec, $target);
            $this->lastWriteRefusalReason = $write['reason'] ?? '';
            if ($write['error'] !== '') { $this->lastWriteError = $write['error']; return 0; }
            $insertId = $write['id'];
            if ($import !== null && $insertId === 0) { return 0; }
            $this->completeInsert($spec, $statusAsInt, $write);
        }

        return $insertId;
    }

    /** @param array{id:int,existingId:int,before:array<int,array{status:int,disabled:int,count:int}>|null} $write */
    private function completeInsert(ABJ404_Solution_RedirectSpec $spec, int $status, array $write): void {
        $fromURL = $spec->getFromURL();
        $insertId = $write['id'];
        $existingId = $write['existingId'];
        $before = $write['before'];

        // Front-end captures only change the captured and high-impact counts. Debounce that invalidation so the
        // admin aggregate stays warm. Admin-driven inserts keep immediate invalidation.
        $completion = array('status-count-invalidation' => $status === ABJ404_STATUS_CAPTURED
            ? static function (): void { ABJ404_Solution_ViewCacheInvalidator::invalidateCapturedStatusCountsCacheDebounced(); }
            : static function (): void { ABJ404_Solution_ServiceLocator::get('view_read_service')->invalidateStatusCountsCache(); });
        if ($insertId > 0) {
            $completion['count-sync'] = $existingId > 0
                ? function () use ($before, $existingId): void { $this->countsSync()->syncSince($before, 'id = %d', array($existingId)); }
                : function () use ($status, $spec): void { $this->countsSync()->syncInserted($status, absint($spec->getDisabled())); };
            $completion['page-purge'] = static function () use ($fromURL, $status): void {
                ABJ404_Solution_RedirectPageCachePurge::queueRows(array(array('url' => $fromURL, 'status' => $status)));
            };
        }
        if ($status === ABJ404_STATUS_REGEX || strpbrk($fromURL, '*[]|^\\{}') !== false) {
            $completion['regex-cache'] = function (): void { $this->regexCacheStore->clear(); };
        }
        if ($insertId > 0) {
            $completion['denorm-recompute'] = function () use ($insertId, $status): void {
                $this->lifecycleService()->recomputeDenormColumns(array($insertId), $status !== ABJ404_STATUS_CAPTURED);
            };
        }
        $this->dbCore->transactionExecutor()->afterCommit(static function () use ($completion): void {
            ABJ404_Solution_RedirectMutationCompletion::complete($completion);
        });
    }

    /**
     * @param array<int, int|string> $types
     * @return array{status: string, rows_affected: int, redirect_types: array<int, int>, error: string}
     */
    public function deleteSpecifiedRedirects(array $types, string $purgeType): array {
        return $this->lifecycleService()->trashStatuses(array('types' => $types, 'purgeType' => $purgeType));
    }

    public function updateRedirect(ABJ404_Solution_RedirectUpdate $update): string {
        $this->lastWriteError = '';
        $type = $update->getType();
        $idForUpdate = $update->getId();
        if (($type < 0) || ($idForUpdate <= 0)) {
            $this->logger->errorMessage("Bad data passed for update redirect request. Type: " .
                esc_html((string)$type) . ", Dest: " . esc_html($update->getDestination()) .
                ", ID(s): " . esc_html((string)$idForUpdate));
            return 'bad_update_request';
        }
        // Same rule as the insert: an edit may only leave the rule with a code the front end can serve (KD-479).
        $codeRefusal = ABJ404_Solution_RedirectCodePolicy::refusal($update->getCode());
        if ($codeRefusal !== '') {
            return $this->recordWriteFailure($codeRefusal);
        }
        $schemeRefusal = ABJ404_Solution_RedirectDestinationScheme::storageRefusal($type, $update->getDestination());
        if ($schemeRefusal !== '') {
            return $this->recordWriteFailure($schemeRefusal);
        }
        return $this->serializeGraphMutation(function () use ($update): string {
            return $this->editWriter()->write($update);
        }, static function (string $error): string { return $error; });
    }

    /**
     * @param callable(array<string, mixed>): (ABJ404_Solution_RedirectUpdate|non-empty-string) $buildUpdate Build the same-id update from the locked row.
     */
    public function updateRedirectFromStoredRow(int $id, callable $buildUpdate): string {
        if ($id <= 0) { return 'bad_update_request'; }
        return $this->serializeGraphMutation(function () use ($id, $buildUpdate): string {
            $read = (new ABJ404_Solution_RedirectLookupRepository($this->dbCore, $this->f))->readRedirectsByIDs(array($id));
            if ($read['last_error'] !== '') { return $read['last_error']; }
            if (empty($read['rows'][0]) || !is_array($read['rows'][0])) { return ABJ404_Solution_RedirectsRepositoryInterface::ROW_NOT_FOUND; }
            $built = $buildUpdate($read['rows'][0]);
            if (is_string($built)) { return $built !== '' ? $built : 'bad_update_request'; }
            if (!($built instanceof ABJ404_Solution_RedirectUpdate) || $built->getId() !== $id) { return 'bad_update_request'; }
            return $this->updateRedirect($built);
        }, static function (string $error): string { return $error; });
    }

    private function recordWriteFailure(string $message): string {
        $this->lastWriteError = $message;
        $this->logger->warn($this->lastWriteError);
        return $this->lastWriteError;
    }

    /**
     * @param int $id
     * @param string $newstatus
     */
    public function updateRedirectTypeStatus($id, $newstatus): string {
        return $this->serializeGraphMutation(function () use ($id, $newstatus): string {
            return $this->lifecycleService()->updateStatus(array(
                'id' => $id, 'status' => $newstatus, 'ownership' => $this->graphOwnershipPredicate(),
            ));
        }, static function (string $error): string { return $error; });
    }

    /** Restore a row and optionally reset its captured status in one graph mutation.
     * @param array{id: mixed, status?: int|null} $request Null status preserves the stored status.
     * @return string Empty on success, otherwise the refusal cause. Both fields share one SQL statement.
     */
    public function restoreRedirect(array $request): string {
        $id = ABJ404_Solution_ExactInteger::read($request['id'] ?? null, 1);
        if ($id === null) { return 'Invalid redirect ID for restore.'; }
        $status = $request['status'] ?? null;
        if ($status !== null && !ABJ404_Solution_EvidenceRedirectStatus::is($status)) {
            return 'Invalid captured status for restore.';
        }
        return $this->serializeGraphMutation(function () use ($id, $status): string {
            return $this->lifecycleService()->changeTrashState(array(
                'id' => $id, 'trash' => 0, 'status' => $status, 'ownership' => $this->graphOwnershipPredicate(),
            ));
        }, static function (string $error): string { return $error; });
    }

    /**
     * @param int|string $id
     * @param int|string $trash
     */
    public function moveRedirectsToTrash($id, $trash): string {
        if (absint($trash) === 0) {
            return $this->serializeGraphMutation(function () use ($id, $trash): string {
                return $this->lifecycleService()->changeTrashState(array(
                    'id' => $id, 'trash' => $trash, 'ownership' => $this->graphOwnershipPredicate(),
                ));
            }, static function (string $error): string { return $error; });
        }
        $this->lastWriteError = '';
        return $this->lifecycleService()->changeTrashState(array(
            'id' => $id, 'trash' => $trash, 'ownership' => $this->graphOwnershipPredicate(),
        ));
    }

    public function moveSourceRedirectsToTrash(int $id): string {
        return $this->serializeGraphMutation(function () use ($id): string {
            return $this->lifecycleService()->trashSource(array('id' => $id, 'ownership' => $this->graphOwnershipPredicate()));
        }, static function (string $error): string { return $error; });
    }

    /**
     * @template T of int|string
     * @param callable(): T $operation
     * @param callable(string): T $onFailure Inserts use 0, string-returning APIs carry the error.
     * @return T
     */
    private function serializeGraphMutation(callable $operation, callable $onFailure) {
        if ($this->graphLock !== null) { return $operation(); }
        $this->lastWriteError = '';
        $lock = new ABJ404_Solution_RedirectGraphLock($this->dbCore->doTableNameReplacements('{wp_abj404_redirects}'));
        return $lock->withOwnership(function () use ($lock, $operation, $onFailure) {
            $this->graphLock = $lock;
            try {
                try { return $operation(); }
                catch (ABJ404_Solution_RedirectCycleException $e) { return $onFailure($this->recordWriteFailure($e->getMessage())); }
            } finally {
                $this->graphLock = null;
            }
        }, array(
            'onFailure' => fn(string $error) => $onFailure($this->recordWriteFailure($error)),
        ));
    }

    private function lifecycleService(): ABJ404_Solution_RedirectLifecycleService {
        return $this->lifecycle ??= new ABJ404_Solution_RedirectLifecycleService(array(
            'core' => $this->dbCore, 'functions' => $this->f,
            'admission' => $this->admissionPolicy(), 'counts' => $this->countsSync(),
            'regexCache' => $this->regexCacheStore, 'logger' => $this->logger,
            'isOwned' => function (): bool { return $this->graphMutationStillOwned(); },
        ));
    }

    private function editWriter(): ABJ404_Solution_RedirectEditWriter {
        return $this->editWriter ??= new ABJ404_Solution_RedirectEditWriter(array(
            'core' => $this->dbCore, 'functions' => $this->f,
            'admission' => $this->admissionPolicy(), 'counts' => $this->countsSync(),
            'lifecycle' => $this->lifecycleService(),
            'urlNormalization' => function () { return $this->urlNormalization(); },
            'hasQueryModeColumn' => function (): bool { return $this->liveColumns()->has('query_mode'); },
            'hasCanonicalUrlColumn' => function (): bool { return $this->liveColumns()->has('canonical_url'); },
            'ownershipPredicate' => function (): string { return $this->graphOwnershipPredicate(); },
            'isOwned' => function (): bool { return $this->graphMutationStillOwned(); },
            'recordFailure' => function (string $message): string { return $this->recordWriteFailure($message); },
        ));
    }

    /** Verify held ownership; disabling mutations that require no lock remain valid. */
    private function graphMutationStillOwned(): bool {
        return $this->graphLock === null || $this->graphLock->isOwned();
    }

    private function graphOwnershipPredicate(): string {
        return $this->graphLock !== null ? $this->graphLock->ownershipPredicate() : '1=1';
    }

    /** @return ABJ404_Solution_RedirectsLiveColumnSet */
    private function liveColumns(): ABJ404_Solution_RedirectsLiveColumnSet {
        if (!($this->liveColumns instanceof ABJ404_Solution_RedirectsLiveColumnSet)) {
            $this->liveColumns = new ABJ404_Solution_RedirectsLiveColumnSet(array(
                'tableMetadata' => $this->dbCore->tableNameResolver(),
                'logger' => $this->logger,
            ));
        }
        return $this->liveColumns;
    }

    /** @return ABJ404_Solution_StatusCountsMutationSync */
    private function countsSync() {
        return $this->countsSync ??= new ABJ404_Solution_StatusCountsMutationSync($this->dbCore);
    }

    /** @return ABJ404_Solution_RedirectWriteAdmissionPolicy */
    private function admissionPolicy() {
        if ($this->admissionPolicy === null) {
            $this->admissionPolicy = new ABJ404_Solution_RedirectWriteAdmissionPolicy(
                $this->f, $this->logger, $this->chainWalker
            );
        }
        return $this->admissionPolicy;
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectWriteService::class);
}
