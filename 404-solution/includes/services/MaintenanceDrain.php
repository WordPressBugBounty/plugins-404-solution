<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: public daily-listener convergence, replay and refusal coverage in tests/MaintenanceContinuationIntegrationTest.php.
/**
 * Runs bounded maintenance phases under a shared pass lock.
 * tick() remains one unit; scheduled and admin recovery share a timed drain.
 * Cron arms a durable continuation BEFORE work; admin recovery relies on the
 * saved pass and the next eligible page load. If a worker dies after a SQL
 * commit, the same phase resumes against live data and cannot replay a saved
 * deletion count. Finished phases are checkpointed before the lock is released.
 * @phpstan-import-type MaintenancePass from ABJ404_Solution_MaintenancePass
 */
final class ABJ404_Solution_MaintenanceDrain {
    private const AFTER_RESPONSE_BUDGET_SECONDS = 5.0;
    private const MAX_RUNS = 4096;
    private const LOCK = ABJ404_Solution_BackgroundLockNames::MAINTENANCE_PASS;
    /** Public visits that cannot detach share one loopback send per window. */
    private const LOOPBACK_WINDOW = 'maintenance_loopback';
    private const LOOPBACK_WINDOW_SECONDS = 65;
    private ABJ404_Solution_MaintenancePassRepository $store;
    private ABJ404_Solution_SynchronizationUtils $sync;
    private ABJ404_Solution_CronScheduler $cron;
    private ABJ404_Solution_Logging $logger;
    /** @var array<string,callable(array<string,mixed>,float):array<string,mixed>> */
    private array $stages;
    private ABJ404_Solution_RedirectsRetentionService $retention;
    /** @var ABJ404_Solution_DatabaseUpgradeDailyMaintenance */
    private $database;
    private bool $adminContinuationArmed = false;

    /**
     * @param array{store:ABJ404_Solution_MaintenancePassRepository,sync:ABJ404_Solution_SynchronizationUtils,
     * cron:ABJ404_Solution_CronScheduler,logger:ABJ404_Solution_Logging,
     * retention:ABJ404_Solution_RedirectsRetentionService,database:ABJ404_Solution_DatabaseUpgradeDailyMaintenance} $dependencies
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
     * Bind the saved pass's phases to their retention and database callbacks.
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
        return array_merge($retention, $database, [
                // Calls the recovery class, not the cron listener function: a listener
                // added in a later release is undefined in a request whose boot is an
                // earlier one (BootDefinedFunctionConsumersTest). A failure is logged
                // and the phase still completes, as the listener's own catch did.
                'legacy_pages' => static function (): array {
                    try {
                        (new ABJ404_Solution_LegacySuggestionPageRecovery())->continuePendingBatch();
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
            $admission = $this->readAdmission($expectedId, $context);
            if ($admission === null) { return null; }
            return $this->runAdmittedTick($admission['pass'], $admission['previous_id'], false);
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
            || !ABJ404_Solution_RequestKind::isAdminPageRender()
            || !ABJ404_Solution_PluginAdminAccessPolicy::isRequestForPluginAdminPage()
            || !ABJ404_Solution_PluginAdminAuthorization::currentUserCanAccessPluginAdmin()) { return false; }
        try {
            if (!$this->adminMaintenanceDue($this->store->read())) { return false; }
            $this->adminContinuationArmed = true;
            ABJ404_Solution_GuardedHooks::addAction('shutdown', [$this, 'runAdminAfterResponse'], PHP_INT_MAX, 0);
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
            ABJ404_Solution_ResponseDetach::detach();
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
        if (ABJ404_Solution_RequestKind::current() !== ABJ404_Solution_RequestKind::KIND_FRONT_END) { return; }
        if (ABJ404_Solution_PublicMaintenanceDispatch::isAuthenticRequest()) { return; }
        ABJ404_Solution_GuardedHooks::addAction('shutdown', [$this, 'runPublicAfterResponse'], PHP_INT_MAX, 0);
    }

    /** Advance or dispatch overdue work after an ordinary public response. */
    public function runPublicAfterResponse(): void {
        try {
            $pass = $this->store->read();
            if (!$this->publicMaintenanceDue($pass)) { return; }
            // Detaching also keeps a visitor who leaves from aborting the work or the send below.
            $canDetach = ABJ404_Solution_ResponseDetach::detach() !== ABJ404_Solution_ResponseDetach::FUNCTION_NONE;
            $lock = $this->sync->synchronizerAcquireLockTry(self::LOCK);
            if (empty($lock)) { return; }
            try {
                // A competing checkpoint can change eligibility between the first read and the lock claim.
                $pass = $this->store->read();
                if (!$this->publicMaintenanceDue($pass)) { return; }
                if ($canDetach) {
                    $this->runLockedDrain(null, [], true);
                    return;
                }
            } finally {
                $this->sync->synchronizerReleaseLock($lock, self::LOCK);
            }
            $this->dispatchOncePerWindow();
        } catch (Throwable $error) {
            $this->logger->warn('Maintenance public continuation failed: ' . $error->getMessage());
        }
    }

    /**
     * Start the loopback worker for a server that cannot finish a response early.
     * The send can hold this request for a second, so one visit per window pays:
     * the window is claimed before the send and left to expire, which also covers
     * the worker's boot and a loopback that never reaches the site.
     */
    private function dispatchOncePerWindow(): void {
        if (ABJ404_Solution_SharedLocks::lease(self::LOOPBACK_WINDOW, self::LOOPBACK_WINDOW_SECONDS) === null) { return; }
        // Hand the visitor the finished page before the send holds the request open.
        if (PhpRuntime::isFunctionAvailable('flush')) { flush(); }
        ABJ404_Solution_PublicMaintenanceDispatch::send();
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
        return ABJ404_Solution_MaintenancePass::isPublicDue($pass, $this->cron->now());
    }

    /** Eligibility depends on the clock and is rechecked after lock acquisition.
     * @phpstan-impure
     * @param array<array-key,mixed>|null $pass
     */
    private function adminMaintenanceDue(?array $pass): bool {
        if ($pass === null) { return true; }
        if (!ABJ404_Solution_MaintenancePass::isValid($pass)) { return false; }
        if (($pass['retry_after'] ?? 0) > $this->cron->now()) { return false; }
        if ($pass['phase'] !== 'complete') { return true; }
        $completed = $pass['last_completed_at'] ?? $pass['deleted_at'];
        return $completed === null || $this->cron->now() - $completed >= 86400;
    }

    /**
     * Admit once so a new/renewed pass is the actual progress baseline. Stop
     * before another unit when its checkpoint was refused, ownership changed,
     * no useful work was reported or the shared request budget was spent.
     * @param array{manual?:bool} $context
     * @return MaintenancePass|null
     */
    private function runLockedDrain(?string $expectedId, array $context, bool $admin = false): ?array {
        $deadline = ABJ404_Solution_ServiceLocator::clock()->nowFloat() + self::AFTER_RESPONSE_BUDGET_SECONDS;
        $admission = $this->readAdmission($expectedId, $context);
        if ($admission === null) { return null; }
        $before = $admission['pass'];
        $previousId = $admission['previous_id'];
        do {
            $progressed = false;
            $result = $this->runAdmittedTick($before, $previousId, $admin, $deadline, $progressed);
            if ($result === null) { return null; }
            $after = $this->store->read();
            if ($after === null || !ABJ404_Solution_MaintenancePass::isValid($after) || $after !== $result) { return null; }
            $advanced = $before['phase'] !== $after['phase']
                || array_sum($after['removed']) > array_sum($before['removed'])
                || ($before['duplicate_scan'] ?? null) !== ($after['duplicate_scan'] ?? null)
                || $progressed;
            if (!$advanced || $after['phase'] === 'complete' || $after['runs'] >= self::MAX_RUNS
                || $this->cron->now() >= $after['deadline']) { return $after; }
            $before = $after;
            $previousId = $after['id'];
        } while (ABJ404_Solution_ServiceLocator::clock()->nowFloat() < $deadline);
        return $after;
    }

    /**
     * @param array{manual?:bool} $context
     * @return array{pass:MaintenancePass,previous_id:?string}|null
     */
    private function readAdmission(?string $expectedId, array $context): ?array {
        $stored = $this->store->read();
        if ($stored !== null && !ABJ404_Solution_MaintenancePass::isValid($stored)) {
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
                $consumedRecord = ABJ404_Solution_MaintenancePass::applyOutcome(
                    $pass, ['complete' => true, 'removed' => 0], [$this->cron, 'now']
                );
                $pass = $consumedRecord['pass'];
                if (!$this->store->save($pass, $phasePass['id'])) {
                    $this->logger->warn('Maintenance checkpoint refused before notification callout: ' . $phasePass['id']
                        . ': ' . $this->store->lastFailureDetail());
                    return $phasePass;
                }
            }
            $outcome = $this->runStage($phasePass, $deadline);
            $smallerBatch = $this->smallerBatchSize($outcome);
            if ($smallerBatch !== null) {
                $pass['log_batch_size'] = min($pass['log_batch_size'] ?? 1000, $smallerBatch);
            }
            $failure = $outcome['failure'] ?? '';
            if (!is_string($failure) || $failure !== '') {
                return $this->holdFailedPhase($pass, $failure,
                    $smallerBatch !== null && ($outcome['timed_out'] ?? false) === true);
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
            $recorded = ABJ404_Solution_MaintenancePass::applyOutcome($pass, $outcome, [$this->cron, 'now']);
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

    /**
     * @param MaintenancePass $pass
     * @return array{complete:bool, ...}
     */
    private function runStage(array $pass, ?float $deadline): array {
        $clock = ABJ404_Solution_ServiceLocator::clock();
        $deadline = $deadline ?? ($clock->nowFloat() + self::AFTER_RESPONSE_BUDGET_SECONDS);
        $outcome = ($this->stages[$pass['phase']])($pass, $deadline);
        if (!is_array($outcome) || !is_bool($outcome['complete'] ?? null)) {
            throw new UnexpectedValueException('Maintenance phase returned no completion outcome: ' . esc_html((string)$pass['phase']));
        }
        // Incomplete with nothing done while time was left: an immediate repeat would find the same thing, so it is
        // held like a failure. A unit cut off by its deadline was still working and keeps the fast continuation.
        $idle = !$outcome['complete'] && ($outcome['progressed'] ?? false) !== true && empty($outcome['removed'])
            && ($outcome['duplicate_scan'] ?? $pass['duplicate_scan'] ?? null) === ($pass['duplicate_scan'] ?? null);
        if ($idle && ($outcome['failure'] ?? '') === '' && $clock->nowFloat() < $deadline) {
            $outcome['failure'] = 'made no progress';
        }
        return $outcome;
    }

    /**
     * A slow completion also informs the next batch. A smaller retry can be
     * scheduled normally after a timeout because the failed unit changed size.
     * @param array<array-key,mixed> $outcome
     * @return int<1,500>|null
     */
    private function smallerBatchSize(array $outcome): ?int {
        $batch = $outcome['batch_size'] ?? null;
        if (!is_int($batch) || $batch <= 1 || $batch > 1000) { return null; }
        $timedOut = ($outcome['timed_out'] ?? false) === true;
        $elapsed = $outcome['elapsed_time'] ?? null;
        if ($timedOut || ((is_float($elapsed) || is_int($elapsed)) && $elapsed > 5.0)) {
            return min(500, max(1, intdiv($batch, 2)));
        }
        return null;
    }

    /** Preserve the authoritative checkpoint after a thrown admitted unit. */
    private function checkpointThrownFailure(string $unitId, Throwable $error): void {
        try {
            $stored = $this->store->read();
            if ($stored !== null && ABJ404_Solution_MaintenancePass::isValid($stored) && $stored['id'] === $unitId) {
                $this->holdFailedPhase($stored, $error->getMessage());
            }
        } catch (Throwable $checkpointError) {
            abj404_logRuntimeWarning('Maintenance retry checkpoint failed.', $checkpointError);
        }
    }

    /**
     * Keep a failed or stalled phase pending. A smaller timeout retry need not wait for cooldown.
     * @param MaintenancePass $pass
     * @param mixed $failure
     * @return MaintenancePass
     */
    private function holdFailedPhase(array $pass, $failure, bool $smallerTimeoutRetry = false): array {
        $updated = $pass;
        if (!$smallerTimeoutRetry) {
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
            'deadline' => $now + 86400, 'runs' => 0, 'phase' => ABJ404_Solution_MaintenanceCheckpoint::PHASES[0],
            'removed' => [], 'log_plan' => $stored['log_plan'] ?? null,
            'manual' => ($context['manual'] ?? false) === true,
            'last_completed_at' => $stored['deleted_at'] ?? $stored['last_completed_at'] ?? null];
    }

    /** @param MaintenancePass $pass */
    private function arm(array $pass): bool {
        $delay = max(10, ($pass['retry_after'] ?? 0) - $this->cron->now());
        $ok = $this->cron->scheduleSingleIfMissing(ABJ404_Solution_CronScheduler::HOOK_CLEANUP, $delay, [$pass['id']]);
        if (!$ok) {
            $this->logger->warn('Maintenance continuation refused before work: ' . $pass['id'] . ': ' . $this->cron->lastFailureDetail());
        }
        return $ok;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_MaintenanceDrain::class);
}
