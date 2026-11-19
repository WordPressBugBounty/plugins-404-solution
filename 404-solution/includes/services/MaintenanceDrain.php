<?php

if (!defined('ABSPATH')) {
    exit;
}

// allow-no-test-found: public daily-listener convergence, replay and refusal coverage in tests/MaintenanceContinuationIntegrationTest.php.
/**
 * Runs bounded maintenance phases under a shared pass lock.
 * tick() remains one unit; scheduled and admin recovery share a timed drain.
 * Cron arms a durable continuation BEFORE work; admin recovery relies on the
 * saved pass and the next eligible page load. If a worker dies after a SQL
 * commit, the same phase resumes against live data and cannot replay a saved
 * deletion count. Finished phases are checkpointed before the lock is released.
 * @phpstan-import-type LogRetentionPlan from ABJ_404_Solution_RedirectsRetentionPolicy
 * @phpstan-type NGramTermCursor array{type:'category'|'tag'|'complete',after_id:non-negative-int}
 * @phpstan-type MaintenancePass array{version:1,type:'maintenance',id:non-empty-string,
 * created_at:int,updated_at:int,deleted_at:int|null,deadline:int,runs:non-negative-int,
 * phase:string,removed:array<array-key,non-negative-int>,log_plan:LogRetentionPlan|null,manual:bool,
 * duplicate_scan?:array{after_id:non-negative-int,max_id:non-negative-int},last_completed_at?:int|null,
 * log_batch_size?:int<1,1000>,ngram_term_cursor?:NGramTermCursor,retry_after?:non-negative-int}
 */
final class ABJ_404_Solution_MaintenanceDrain {
    private const MAX_RUNS = 4096;
    private const LOCK = 'maintenance_pass';
    private ABJ_404_Solution_MaintenancePassRepository $store;
    private ABJ_404_Solution_SynchronizationUtils $sync;
    private ABJ_404_Solution_CronScheduler $cron;
    private ABJ_404_Solution_Logging $logger;
    /** @var array<string,callable(array<string,mixed>,float):array<string,mixed>> */
    private array $stages;
    private ABJ_404_Solution_RedirectsRetentionService $retention;
    /** @var ABJ_404_Solution_DatabaseUpgradeDailyMaintenance */
    private $database;
    private bool $adminContinuationArmed = false;

    /**
     * @param array{store:ABJ_404_Solution_MaintenancePassRepository,sync:ABJ_404_Solution_SynchronizationUtils,
     * cron:ABJ_404_Solution_CronScheduler,logger:ABJ_404_Solution_Logging,
     * retention:ABJ_404_Solution_RedirectsRetentionService,database:ABJ_404_Solution_DatabaseUpgradeDailyMaintenance} $dependencies
     */
    public function __construct(array $dependencies) {
        $this->store = $dependencies['store'];
        $this->sync = $dependencies['sync'];
        $this->cron = $dependencies['cron'];
        $this->logger = $dependencies['logger'];
        $this->retention = $dependencies['retention'];
        $this->database = $dependencies['database'];
        $this->stages = $this->maintenanceStages();
    }

    /**
     * Join retention and DB phase registries into one owned pass.
     *
     * A database stage is one run of its phase and, by default, the whole phase:
     * whatever it returns, the pass moves on. A stage that bounds its own work
     * and has more to do returns `['complete' => false]`, and the pass runs the
     * same phase again through the continuation it already arms before every
     * phase, so a bounded stage is never left for the next night to finish.
     *
     * @return array<string,callable>
     */
    private function maintenanceStages(): array {
        $retention = $this->retention->maintenanceStages();
        $database = [];
        foreach ($this->database->maintenanceStages() as $name => $stage) {
            $database[$name] = static function (array $pass, float $deadline) use ($stage): array {
                $result = $stage($pass, $deadline);
                if (is_array($result) && is_bool($result['complete'] ?? null)) { return $result; }
                return ['complete' => true];
            };
        }
        // Repair schema before a retention predicate can delete rows.
        return array_merge(['tables' => $retention['tables']],
            array_intersect_key($database, ['schema_insurance' => true]), $retention, $database, [
                // Calls the recovery class, not the cron listener function: a listener
                // added in a later release is undefined in a request whose boot is an
                // earlier one (BootDefinedFunctionConsumersTest). A failure is logged
                // and the phase still completes, as the listener's own catch did.
                'legacy_pages' => static function (): array {
                    try {
                        (new ABJ_404_Solution_LegacySuggestionPageRecovery())->continuePendingBatch();
                    } catch (\Throwable $e) {
                        abj404_logRuntimeWarning('Maintenance legacy suggestion page recovery failed', $e);
                    }
                    return ['complete' => true];
                },
            ]);
    }

    /**
     * A no-args daily event may start a pass. A continuation must identify the
     * active, valid pass exactly; untrusted/malformed arguments never start work.
     * @param mixed $expectedId
     * @param array{manual?:bool} $context
     * @return MaintenancePass|null
     */
    public function tick($expectedId = null, array $context = []): ?array {
        if ($expectedId !== null && (!is_string($expectedId) || $expectedId === '')) {
            $this->logger->warn('Maintenance continuation rejected an invalid pass ID of type ' . gettype($expectedId));
            return null;
        }
        $lock = $this->sync->synchronizerAcquireLockTry(self::LOCK);
        if (empty($lock)) { return null; }
        try {
            return $this->runLockedTick($expectedId, $context);
        } finally {
            $this->sync->synchronizerReleaseLock($lock, self::LOCK);
        }
    }

    /**
     * Advance a scheduled pass for the existing after-response budget. Each
     * unit keeps its own row bounds, pre-work continuation and checkpoint.
     * @param mixed $expectedId
     * @param array{manual?:bool} $context
     * @return MaintenancePass|null
     */
    public function runScheduled($expectedId = null, array $context = []): ?array {
        if ($expectedId !== null && (!is_string($expectedId) || $expectedId === '')) {
            $this->logger->warn('Maintenance continuation rejected an invalid pass ID of type ' . gettype($expectedId));
            return null;
        }
        $lock = $this->sync->synchronizerAcquireLockTry(self::LOCK);
        if (empty($lock)) { return null; }
        try {
            return $this->runLockedDrain($expectedId, $context);
        } finally {
            $this->sync->synchronizerReleaseLock($lock, self::LOCK);
        }
    }

    /** Admit overdue or unfinished maintenance on this plugin's admin page. */
    public function armAdminContinuation(): bool {
        if ($this->adminContinuationArmed || !function_exists('add_action')
            || !ABJ_404_Solution_RequestKind::isAdminPageRender()
            || !ABJ_404_Solution_PluginAdminAccessPolicy::isRequestForPluginAdminPage()
            || !ABJ_404_Solution_PluginAdminAuthorization::currentUserCanAccessPluginAdmin()) { return false; }
        try {
            if (!$this->adminMaintenanceDue($this->store->read())) { return false; }
            $this->adminContinuationArmed = true;
            add_action('shutdown', [$this, 'runAdminAfterResponse'], PHP_INT_MAX, 0);
            return true;
        } catch (Throwable $error) {
            $this->logger->warn('Maintenance admin admission failed: ' . $error->getMessage());
            return false;
        }
    }

    /** Recheck the persisted pass after acquiring the same lock used by cron. */
    public function runAdminAfterResponse(): void {
        if (!$this->adminContinuationArmed) { return; }
        $this->adminContinuationArmed = false;
        try {
            ABJ_404_Solution_ResponseDetach::detach();
            $lock = $this->sync->synchronizerAcquireLockTry(self::LOCK);
            if (empty($lock)) { return; }
            try {
                $before = $this->store->read();
                if (!$this->adminMaintenanceDue($before)) { return; }
                $this->runLockedDrain(null, [], true);
            } finally {
                $this->sync->synchronizerReleaseLock($lock, self::LOCK);
            }
        } catch (Throwable $error) {
            $this->logger->warn('Maintenance admin continuation failed: ' . $error->getMessage());
        }
    }

    /** Register the frontend backstop before a redirect can end the request. */
    public function armPublicContinuation(): void {
        if (ABJ_404_Solution_RequestKind::current() !== ABJ_404_Solution_RequestKind::KIND_FRONT_END) { return; }
        if (($_POST['action'] ?? null) === 'abj404_public_maintenance') { return; }
        add_action('shutdown', [$this, 'runPublicAfterResponse'], PHP_INT_MAX, 0);
    }

    /** Advance or dispatch overdue work after an ordinary public response. */
    public function runPublicAfterResponse(): void {
        try {
            if (!$this->publicMaintenanceDue($this->store->read())) { return; }
            if (ABJ_404_Solution_ResponseDetach::availableFunction() !== ABJ_404_Solution_ResponseDetach::FUNCTION_NONE) {
                ABJ_404_Solution_ResponseDetach::detach();
                $this->runPublicWorker();
                return;
            }
            $lock = $this->sync->synchronizerAcquireLockTry(self::LOCK);
            if (empty($lock)) { return; }
            try {
                $due = $this->publicMaintenanceDue($this->store->read());
            } finally {
                $this->sync->synchronizerReleaseLock($lock, self::LOCK);
            }
            if ($due) { ABJ_404_Solution_WordPressHookRegistrar::dispatchPublicMaintenance(); }
        } catch (Throwable $error) {
            $this->logger->warn('Maintenance public continuation failed: ' . $error->getMessage());
        }
    }

    /** Run automatic public work under the same lock, without dispatching again. */
    public function runPublicWorker(): void {
        try {
            if (!$this->publicMaintenanceDue($this->store->read())) { return; }
            $lock = $this->sync->synchronizerAcquireLockTry(self::LOCK);
            if (empty($lock)) { return; }
            try {
                if (!$this->publicMaintenanceDue($this->store->read())) { return; }
                $this->runLockedDrain(null, [], true);
            } finally {
                $this->sync->synchronizerReleaseLock($lock, self::LOCK);
            }
        } catch (Throwable $error) {
            $this->logger->warn('Maintenance public continuation failed: ' . $error->getMessage());
        }
    }

    /** Eligibility depends on the clock and is rechecked after lock acquisition.
     * @phpstan-impure
     * @param array<array-key,mixed>|null $pass
     */
    private function publicMaintenanceDue(?array $pass): bool {
        if ($pass !== null && !$this->validPass($pass)) { return false; }
        if ($pass !== null && ($pass['retry_after'] ?? 0) > $this->cron->now()) { return false; }
        if ($pass !== null && $pass['phase'] !== 'complete') { return true; }
        $completed = $pass['last_completed_at'] ?? $pass['deleted_at'] ?? null;
        return $completed === null || $this->cron->now() - $completed >= 172800;
    }

    /** Eligibility depends on the clock and is rechecked after lock acquisition.
     * @phpstan-impure
     * @param array<array-key,mixed>|null $pass
     */
    private function adminMaintenanceDue(?array $pass): bool {
        if ($pass === null) { return true; }
        if (!$this->validPass($pass)) { return false; }
        if (($pass['retry_after'] ?? 0) > $this->cron->now()) { return false; }
        if ($pass['phase'] !== 'complete') { return true; }
        $completed = $pass['last_completed_at'] ?? $pass['deleted_at'];
        return $completed === null || $this->cron->now() - $completed >= 86400;
    }

    /**
     * @param array{manual?:bool} $context
     * @return MaintenancePass|null
     */
    private function runLockedTick(?string $expectedId, array $context, bool $admin = false): ?array {
        $admission = $this->readAdmission($expectedId, $context);
        if ($admission === null) { return null; }
        return $this->runAdmittedTick($admission['pass'], $admission['previous_id'], $admin);
    }

    /**
     * Admit once so a new/renewed pass is the actual progress baseline. Stop
     * before another unit when its checkpoint was refused, ownership changed,
     * no useful work was reported or the shared request budget was spent.
     * @param array{manual?:bool} $context
     * @return MaintenancePass|null
     */
    private function runLockedDrain(?string $expectedId, array $context, bool $admin = false): ?array {
        $deadline = abj_clock()->nowFloat() + ABJ_404_Solution_QueuedCronEventAdminContinuation::AFTER_RESPONSE_BUDGET_SECONDS;
        $admission = $this->readAdmission($expectedId, $context);
        if ($admission === null) { return null; }
        $before = $admission['pass'];
        $previousId = $admission['previous_id'];
        do {
            $progressed = false;
            $result = $this->runAdmittedTick($before, $previousId, $admin, $deadline, $progressed);
            if ($result === null) { return null; }
            $after = $this->store->read();
            if ($after === null || !$this->validPass($after) || $after !== $result) { return null; }
            $advanced = $before['phase'] !== $after['phase']
                || array_sum($after['removed']) > array_sum($before['removed'])
                || ($before['duplicate_scan'] ?? null) !== ($after['duplicate_scan'] ?? null)
                || $progressed;
            if (!$advanced || $after['phase'] === 'complete' || $after['runs'] >= self::MAX_RUNS
                || $this->cron->now() >= $after['deadline']) { return $after; }
            $before = $after;
            $previousId = $after['id'];
        } while (abj_clock()->nowFloat() < $deadline);
        return $after;
    }

    /**
     * @param array{manual?:bool} $context
     * @return array{pass:MaintenancePass,previous_id:?string}|null
     */
    private function readAdmission(?string $expectedId, array $context): ?array {
        $stored = $this->store->read();
        if ($stored !== null && !$this->validPass($stored)) {
            $this->logger->warn('Maintenance saved pass is invalid or uses an unsupported version; preserving data.');
            return null;
        }
        $pass = $this->admitPass($stored, $expectedId, $context);
        if ($pass !== null && empty($context['manual']) && ($pass['retry_after'] ?? 0) > $this->cron->now()) {
            $this->arm($pass);
            return null;
        }
        return $pass === null ? null : ['pass' => $pass, 'previous_id' => $stored['id'] ?? null];
    }

    /**
     * @param MaintenancePass $pass
     * @param-out bool $progressed
     * @return MaintenancePass|null
     */
    private function runAdmittedTick(array $pass, ?string $previousId, bool $admin, ?float $deadline = null, ?bool &$progressed = null): ?array {
        $progressed = false;
        $unitId = $pass['id'];
        try {
            unset($pass['retry_after']);
            $pass = $this->retention->prepareMaintenanceStage($pass['phase'], $pass);
            $pass['runs']++;
            $pass['updated_at'] = $this->cron->now();
            if (!$this->store->save($pass, $previousId)) {
                $this->logger->warn('Maintenance pass checkpoint refused before work: ' . $pass['id']
                    . ': ' . $this->store->lastFailureDetail());
                return null;
            }
            if (!$admin && !$this->arm($pass)) { return null; }
            $phasePass = $pass;
            $notificationConsumed = $phasePass['phase'] === 'notifications';
            $consumedRecord = null;
            if ($notificationConsumed) {
                // Mail is an informational, non-replayable callout. Consume this
                // phase while its original pass is still captured, so a checkpoint
                // failure after mail cannot make a later continuation send it again.
                $consumedRecord = $this->recordPhaseOutcome($pass, ['complete' => true, 'removed' => 0]);
                $pass = $consumedRecord['pass'];
                if (!$this->store->save($pass, $phasePass['id'])) {
                    $this->logger->warn('Maintenance checkpoint refused before notification callout: ' . $phasePass['id']
                        . ': ' . $this->store->lastFailureDetail());
                    return $phasePass;
                }
            }
            $deadline = $deadline ?? (abj_clock()->nowFloat() + ABJ_404_Solution_QueuedCronEventAdminContinuation::AFTER_RESPONSE_BUDGET_SECONDS);
            $outcome = ($this->stages[$phasePass['phase']])($phasePass, $deadline);
            if (!is_array($outcome) || !isset($outcome['complete']) || !is_bool($outcome['complete'])) {
                throw new UnexpectedValueException('Maintenance phase returned no completion outcome: ' . $phasePass['phase']);
            }
            $failure = $outcome['failure'] ?? '';
            if (!is_string($failure) || $failure !== '') {
                return $this->holdFailedPhase($pass, $outcome, $failure);
            }
            $progressed = ($outcome['progressed'] ?? false) === true;
            if ($notificationConsumed) {
                /** @var array{pass:MaintenancePass,removed:non-negative-int} $consumedRecord */
                $this->logger->infoMessage('Maintenance slice: pass=' . $pass['id'] . ' next_phase=' . $pass['phase']
                    . ' removed=' . $consumedRecord['removed'] . ' run=' . $pass['runs']);
                return $pass;
            }
            if ($phasePass['phase'] === 'schema_insurance' && $outcome['complete']) {
                $pass = $this->retention->captureLogSizeBaseline($pass);
            }
            $recorded = $this->recordPhaseOutcome($pass, $outcome);
            $pass = $recorded['pass'];
            if (!$this->store->save($pass, $pass['id'])) {
                $this->logger->warn('Maintenance checkpoint refused after phase work; live rows will be re-read: ' . $pass['id']
                    . ': ' . $this->store->lastFailureDetail());
            }
            $this->logger->infoMessage('Maintenance slice: pass=' . $pass['id'] . ' next_phase=' . $pass['phase']
                . ' removed=' . $recorded['removed'] . ' run=' . $pass['runs']);
            return $pass;
        } catch (Throwable $error) {
            $this->checkpointThrownFailure($unitId, $error);
            throw $error;
        }
    }

    /** Preserve the authoritative checkpoint after a thrown admitted unit. */
    private function checkpointThrownFailure(string $unitId, Throwable $error): void {
        try {
            $stored = $this->store->read();
            if ($stored !== null && $this->validPass($stored) && $stored['id'] === $unitId) {
                $this->holdFailedPhase($stored, [], $error->getMessage());
            }
        } catch (Throwable $ignored) {
            // allow-silent-catch: runAdmittedTick rethrows the original unit exception;
            // a secondary cooldown read/save failure must not replace that primary failure.
        }
    }

    /**
     * Keep a failed phase pending; a native log timeout reduces the next slice.
     * @param MaintenancePass $pass
     * @param array<string,mixed> $outcome
     * @param mixed $failure
     * @return MaintenancePass
     */
    private function holdFailedPhase(array $pass, array $outcome, $failure): array {
        $batchSize = $pass['log_batch_size'] ?? 1000;
        $shrinks = in_array($pass['phase'], ['logs_age', 'logs_size'], true)
            && ($outcome['timed_out'] ?? false) === true && $batchSize > 1;
        $updated = $pass;
        if ($shrinks) {
            $updated['log_batch_size'] = min(1000, max(1, intdiv($batchSize, 2)));
        } else {
            $updated['retry_after'] = max(0, $this->cron->now() + 300);
        }
        if ($this->store->save($updated, $pass['id'])) {
            $pass = $updated;
        } else {
            $this->logger->warn('Maintenance failure checkpoint refused: ' . $pass['id']
                . ': ' . $this->store->lastFailureDetail());
        }
        $this->logger->warn('Maintenance phase held for retry: ' . $pass['phase'] . ': '
            . (is_string($failure) ? $failure : 'unreadable failure outcome'));
        return $pass;
    }

    /**
     * Validate and apply a successful phase's progress before its durable checkpoint.
     * @param MaintenancePass $pass
     * @param array{complete:bool,removed?:mixed,duplicate_scan?:mixed,ngram_term_cursor?:mixed} $outcome
     * @return array{pass:MaintenancePass,removed:non-negative-int}
     */
    private function recordPhaseOutcome(array $pass, array $outcome): array {
        $removed = ABJ_404_Solution_ExactInteger::read($outcome['removed'] ?? 0, 0);
        if ($removed === null || $removed < 0) { throw new UnexpectedValueException('Maintenance phase reported an invalid removed count.'); }
        if (array_key_exists('duplicate_scan', $outcome)) {
            if ($pass['phase'] !== 'duplicates' || !$this->validDuplicateScan($outcome['duplicate_scan'])) {
                throw new UnexpectedValueException('Maintenance duplicate phase returned an invalid scan checkpoint.');
            }
            $pass['duplicate_scan'] = $outcome['duplicate_scan'];
        }
        if (array_key_exists('ngram_term_cursor', $outcome)) {
            if ($pass['phase'] !== 'ngram_sync' || !$this->validNGramTermCursor($outcome['ngram_term_cursor'])) {
                throw new UnexpectedValueException('Maintenance ngram phase returned an invalid term checkpoint.');
            }
            $pass['ngram_term_cursor'] = $outcome['ngram_term_cursor'];
        }
        $pass['removed'][$pass['phase']] = ($pass['removed'][$pass['phase']] ?? 0) + $removed;
        if ($outcome['complete']) { $pass = $this->advance($pass); }
        return ['pass' => $pass, 'removed' => $removed];
    }

    /**
     * @param MaintenancePass|null $stored
     * @param array{manual?:bool} $context
     * @return MaintenancePass|null
     */
    private function admitPass(?array $stored, ?string $expectedId, array $context): ?array {
        if ($stored !== null) {
            if ($expectedId !== null && $expectedId !== $stored['id']) { return null; }
            if ($stored['deleted_at'] === null && $stored['deadline'] > $this->cron->now()
                && $stored['runs'] < self::MAX_RUNS) { return $stored; }
            if ($expectedId !== null) { return null; }
            if ($stored['deleted_at'] !== null && empty($context['manual']) && !$this->adminMaintenanceDue($stored)) { return null; }
            if ($stored['deleted_at'] === null) {
                // A daily tick renews the SAME live predicate/size target. Starting
                // over from allocated InnoDB bytes would over-trim an interrupted
                // size pass whose deletion had already committed.
                $stored['deadline'] = $this->cron->now() + 86400;
                $stored['runs'] = 0;
                return $stored;
            }
        } elseif ($expectedId !== null) { return null; }
        $now = $this->cron->now();
        return ['version' => 1, 'type' => 'maintenance', 'id' => uniqid('maintenance-', true),
            'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null,
            'deadline' => $now + 86400, 'runs' => 0, 'phase' => 'tables',
            'removed' => [], 'log_plan' => $stored['log_plan'] ?? null,
            'manual' => ($context['manual'] ?? false) === true,
            'last_completed_at' => $stored['deleted_at'] ?? $stored['last_completed_at'] ?? null];
    }

    /**
     * @param array<array-key,mixed> $pass
     * @phpstan-assert-if-true =MaintenancePass $pass
     */
    private function validPass(array $pass): bool {
        if (!$this->validRetryAfter($pass)) { return false; }
        if (!$this->validPassHeader($pass) || !is_array($pass['removed'] ?? null)) { return false; }
        if (!$this->validRemovedCounts($pass['removed'])) { return false; }
        if (array_key_exists('duplicate_scan', $pass) && !$this->validDuplicateScan($pass['duplicate_scan'])) {
            return false;
        }
        if (array_key_exists('ngram_term_cursor', $pass) && !$this->validNGramTermCursor($pass['ngram_term_cursor'])) {
            return false;
        }
        return (!array_key_exists('log_batch_size', $pass) || (is_int($pass['log_batch_size'])
                && $pass['log_batch_size'] >= 1 && $pass['log_batch_size'] <= 1000))
            && (!isset($pass['last_completed_at']) || (is_int($pass['last_completed_at']) && $pass['last_completed_at'] >= 0))
            && array_key_exists('log_plan', $pass)
            && ABJ_404_Solution_RedirectsRetentionPolicy::storedSizePlanIsValid($pass['log_plan'])
            && (($pass['phase'] === 'complete') === ($pass['deleted_at'] !== null));
    }

    /**
     * An absent cursor is an older pass; a present malformed cursor must never restart destructive work.
     * @param mixed $scan
     * @phpstan-assert-if-true array{after_id:non-negative-int,max_id:non-negative-int} $scan
     */
    private function validDuplicateScan($scan): bool {
        return is_array($scan) && is_int($scan['after_id'] ?? null) && is_int($scan['max_id'] ?? null)
            && $scan['after_id'] >= 0 && $scan['max_id'] >= $scan['after_id'];
    }

    /**
     * Older passes have no term cursor; a present cursor must be readable before any work.
     * @param mixed $cursor
     * @phpstan-assert-if-true NGramTermCursor $cursor
     */
    private function validNGramTermCursor($cursor): bool {
        return is_array($cursor) && in_array($cursor['type'] ?? null, ['category', 'tag', 'complete'], true)
            && is_int($cursor['after_id'] ?? null) && $cursor['after_id'] >= 0;
    }

    /** @param array<array-key,mixed> $pass Older passes may omit the failure cooldown. */
    private function validRetryAfter(array $pass): bool {
        return !array_key_exists('retry_after', $pass)
            || (is_int($pass['retry_after']) && $pass['retry_after'] >= 0);
    }

    /** @param array<array-key,mixed> $removed */
    private function validRemovedCounts(array $removed): bool {
        foreach ($removed as $count) {
            if (!is_int($count) || $count < 0) { return false; }
        }
        return true;
    }

    /** @param array<array-key,mixed> $pass Check identity and lifecycle independently of payloads. */
    private function validPassHeader(array $pass): bool {
        foreach (['created_at', 'updated_at', 'deadline', 'runs'] as $key) {
            if (!is_int($pass[$key] ?? null)) { return false; }
        }
        return ($pass['version'] ?? null) === 1 && ($pass['type'] ?? null) === 'maintenance'
            && is_string($pass['id'] ?? null) && $pass['id'] !== ''
            && array_key_exists('deleted_at', $pass) && ($pass['deleted_at'] === null || is_int($pass['deleted_at']))
            && $pass['runs'] >= 0
            && is_string($pass['phase'] ?? null) && ($pass['phase'] === 'complete' || isset($this->stages[$pass['phase']]))
            && is_bool($pass['manual'] ?? null);
    }

    /** @param MaintenancePass $pass */
    private function arm(array $pass): bool {
        $delay = max(10, ($pass['retry_after'] ?? 0) - $this->cron->now());
        $ok = $this->cron->scheduleSingleIfMissing(ABJ_404_Solution_CronScheduler::HOOK_CLEANUP, $delay, [$pass['id']]);
        if (!$ok) {
            $this->logger->warn('Maintenance continuation refused before work: ' . $pass['id'] . ': ' . $this->cron->lastFailureDetail());
        }
        return $ok;
    }

    /**
     * @param MaintenancePass $pass
     * @return MaintenancePass
     */
    private function advance(array $pass): array {
        $phases = array_keys($this->stages);
        $index = array_search($pass['phase'], $phases, true);
        $pass['phase'] = $phases[$index + 1] ?? 'complete';
        if ($pass['phase'] === 'complete') {
            $pass['deleted_at'] = $this->cron->now();
            $pass['last_completed_at'] = $pass['deleted_at'];
        }
        return $pass;
    }
}
