<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/RedirectsRetentionPolicy.php';
require_once __DIR__ . '/RedirectsCleanupRepository.php';

/**
 * Scheduled-maintenance workflow for the redirects table.
 *
 * Owns the redirect/log retention pruning, auto-redirect expiry, junk
 * auto-trash, orphan cleanup, and the coordinated cron run. Previously fronted
 * by RedirectsRetentionServiceInterface, but that
 * interface had a single implementer and no narrowing consumer, so it was
 * inlined to remove the unrealized abstraction.
 * @phpstan-import-type MaintenancePass from ABJ_404_Solution_MaintenanceDrain
 */
class ABJ_404_Solution_RedirectsRetentionService {

    /** @var ABJ_404_Solution_Functions */
    private $f;

    /** @var ABJ_404_Solution_Logging */
    private $logger;

    /** @var ABJ_404_Solution_RedirectsRetentionPolicy */
    private $retentionPolicy;

    /** @var ABJ_404_Solution_RedirectsCleanupRepository */
    private $cleanupRepository;

    private ABJ_404_Solution_TableStorageRepository $tableStorage;

    private ABJ_404_Solution_TableSpaceReclaimer $spaceReclaimer;

    /**
     * @param ABJ_404_Solution_DatabaseCore $dbCore
     * @param ABJ_404_Solution_RedirectsRepositoryInterface $redirectsRepo
     * @param ABJ_404_Solution_Functions|null $functions
     * @param ABJ_404_Solution_Logging|null $logging
     * @param ABJ_404_Solution_RedirectsRetentionPolicy|null $retentionPolicy
     * @param ABJ_404_Solution_RedirectsCleanupRepository|null $cleanupRepository
     */
    public function __construct(
        ABJ_404_Solution_DatabaseCore $dbCore,
        ABJ_404_Solution_RedirectsRepositoryInterface $redirectsRepo,
        $functions = null,
        $logging = null,
        ?ABJ_404_Solution_RedirectsRetentionPolicy $retentionPolicy = null,
        ?ABJ_404_Solution_RedirectsCleanupRepository $cleanupRepository = null
    ) {
        $this->f = $functions !== null ? $functions : abj_service('functions');
        $this->logger = $logging !== null ? $logging : abj_service('logging');
        $this->tableStorage = new ABJ_404_Solution_TableStorageRepository($dbCore);
        $this->spaceReclaimer = new ABJ_404_Solution_TableSpaceReclaimer(
            $this->tableStorage, $this->logger, abj_clock()
        );
        $this->retentionPolicy = $retentionPolicy !== null
            ? $retentionPolicy
            : new ABJ_404_Solution_RedirectsRetentionPolicy();
        $this->cleanupRepository = $cleanupRepository !== null
            ? $cleanupRepository
            : new ABJ_404_Solution_RedirectsCleanupRepository(
                $dbCore,
                $redirectsRepo,
                $this->f,
                $this->logger,
                $this->retentionPolicy
            );
    }

    /** @return int Number of orphaned auto redirects removed. */
    public function cleanupOrphanedAutoRedirects(): int {
        return $this->cleanupRepository->cleanupOrphanedAutoRedirects();
    }

    /**
     * @param array<string, mixed> $options
     * @param int $now
     * @param string $optionKey
     * @param string $statusList
     * @param string $debugMessageType
     * @return int
     */
    public function deleteOldRedirectsByType($options, $now, $optionKey, $statusList, $debugMessageType) {
        return $this->cleanupRepository->deleteOldRedirectsByType($options, $now, $optionKey, $statusList, $debugMessageType);
    }

    /**
     * @param int $daysToKeep
     * @param int $now
     * @return int
     */
    public function deleteOldLogsByAge(int $daysToKeep, int $now): int {
        return $this->cleanupRepository->deleteOldLogsByAge($daysToKeep, $now);
    }

    /**
     * @param mixed $passId
     * @return string Human-readable progress from one bounded cron slice.
     */
    function deleteOldRedirectsCron($passId = null): string {
        $pass = abj_service('maintenance_drain')->tick($passId, ['manual' => $this->isManualMaintenanceRun()]);
        return $this->reportMaintenancePass($pass);
    }

    /** @param mixed $passId @return string Progress from a bounded scheduled drain. */
    public function runScheduledMaintenance($passId = null): string {
        $pass = abj_service('maintenance_drain')->runScheduled($passId);
        return $this->reportMaintenancePass($pass);
    }

    /** @param MaintenancePass|null $pass */
    private function reportMaintenancePass(?array $pass): string {
        if ($pass === null) { return ''; }
        $viewRead = abj_service('view_read_service');
        $manually_fired = $pass['manual'];
        $removed = $pass['removed'];
        $logsSizeBytes = $viewRead->getLogDiskUsage();
        // -1 means the size query failed or timed out: an unknown size.
        $logSizeText = $logsSizeBytes >= 0 ? round($logsSizeBytes / (1024 * 1000), 2) . 'MB' : 'unknown';
        $age = $removed['logs_age'] ?? 0;
        $size = $removed['logs_size'] ?? 0;
        $message = "deleteOldRedirectsCron. Old captured URLs removed: " .
                ($removed['captured'] ?? 0) . ", Old automatic redirects removed: " . ($removed['automatic'] ?? 0) .
                ", Old manual redirects removed: " . ($removed['manual'] ?? 0) .
                ", Orphaned auto redirects removed: " . ($removed['orphaned'] ?? 0) .
                ", Junk URLs auto-trashed: " . ($removed['junk'] ?? 0) .
                ", Old log lines removed: " . ($age + $size) .
                " (age: " . $age . ", size: " . $size . ")" .
                ", New log size: " . $logSizeText .
                ", Duplicate rows deleted: " . ($removed['duplicates'] ?? 0);
        $manually_fired_String = ($manually_fired) ? 'true' : 'false';
        $message .= ", User initiated: " . $manually_fired_String;
        $this->logger->infoMessage($message);
        return $message;
    }

    /** @return array<string,callable> Independent, bounded retention phases. */
    public function maintenanceStages(): array {
        $limits = ['batch_size' => 1000, 'max_batches' => 1, 'timeout' => 5];
        $counted = function (int $count, int $batch = 1000): array {
            return ['removed' => $count, 'complete' => $count < $batch,
                'failure' => $this->cleanupRepository->lastCleanupFailure()];
        };
        return [
            'tables' => static function (): array {
                abj_service('database_upgrades')->components()->bootstrapUpgrade()->repairMissingTables();
                return ['complete' => true];
            },
            'logs_age' => function (array $pass) use ($limits, $counted): array {
                $logLimits = array_replace($limits, ['batch_size' => $pass['log_batch_size'] ?? 1000, 'timeout' => 20]);
                $days = $this->retentionPolicy->daysFromOptions($this->currentMaintenanceOptions(), 'capture_deletion');
                $outcome = $counted($this->cleanupRepository->deleteOldLogsByAge($days, abj_clock()->now(), $logLimits), $logLimits['batch_size']);
                $outcome['timed_out'] = $this->cleanupRepository->lastCleanupTimedOut();
                return $outcome;
            },
            'logs_size' => function (array $pass) use ($limits): array {
                $logLimits = array_replace($limits, ['batch_size' => $pass['log_batch_size'] ?? 1000, 'timeout' => 20]);
                $plan = $pass['log_plan'];
                if ($plan === null) {
                    $outcome = ['complete' => true];
                } else {
                    $current = $this->currentMaintenanceOptions();
                    if (($current['maximum_log_disk_usage'] ?? null) !== $plan['cap_raw']) {
                        return ['complete' => false];
                    }
                    $outcome = $this->cleanupRepository->trimOldestLogsToCount($plan['target_keep'], $logLimits);
                    $outcome['timed_out'] = $this->cleanupRepository->lastCleanupTimedOut();
                    $outcome['failure'] = $this->cleanupRepository->lastCleanupFailure();
                }
                if (($outcome['complete'] ?? false) !== true || !empty($outcome['failure'])) { return $outcome; }
                $options = $this->currentMaintenanceOptions();
                $cap = $this->retentionPolicy->logCapBytes($options);
                if ($cap !== null && ($plan === null || ($options['maximum_log_disk_usage'] ?? null) === $plan['cap_raw'])) {
                    // Include this unit's deletions: the pass is checkpointed after the stage returns.
                    $trimmed = ($pass['removed']['logs_size'] ?? 0) + ($pass['removed']['logs_age'] ?? 0)
                        + ($outcome['removed'] ?? 0) > 0
                        || ($plan !== null && $plan['source_rows'] > $plan['target_keep']);
                    $this->spaceReclaimer->run('logsv2', ['cap_bytes' => $cap, 'trimmed' => $trimmed]);
                }
                return $outcome;
            },
            'captured' => fn() => $this->redirectRetentionSlice(['key' => 'capture_deletion',
                'statuses' => ABJ404_STATUS_CAPTURED . ', ' . ABJ404_STATUS_IGNORED . ', ' . ABJ404_STATUS_LATER,
                'label' => 'Captured 404', 'limits' => $limits]),
            'automatic' => fn() => $this->redirectRetentionSlice(['key' => 'auto_deletion',
                'statuses' => (string)ABJ404_STATUS_AUTO, 'label' => 'Automatic redirect', 'limits' => $limits]),
            'manual' => fn() => $this->redirectRetentionSlice(['key' => 'manual_deletion',
                'statuses' => ABJ404_STATUS_MANUAL . ', ' . ABJ404_STATUS_REGEX, 'label' => 'Manual redirect', 'limits' => $limits]),
            'orphaned' => fn() => $counted($this->cleanupRepository->cleanupOrphanedAutoRedirects($limits)),
            'junk' => fn() => $counted($this->cleanupRepository->autoTrashJunkCapturedUrls($this->currentMaintenanceOptions(), $limits)),
            'duplicates' => fn(array $pass) => $this->cleanupRepository->removeDuplicatesSlice([
                'scan' => $pass['duplicate_scan'] ?? null,
                'limits' => ['batch_size' => 20, 'max_batches' => 1, 'timeout' => 5],
            ]),
            'auto_expiration' => function () use ($counted): array {
                $days = $this->retentionPolicy->daysFromOptions($this->currentMaintenanceOptions(), 'auto_302_expiration_days');
                $outcome = $counted($this->cleanupRepository->expireOldAutoRedirects($days, abj_clock()->now(),
                    ['batch_size' => 100, 'max_batches' => 1, 'timeout' => 5]), 100);
                if ($outcome['complete'] && empty($outcome['failure'])) { $this->spaceReclaimer->run('redirects'); }
                return $outcome;
            },
            'files' => function (): array {
                $this->deleteTempExportFile(abj_service('plugin_logic'));
                $this->limitDebugFileSize();
                $this->spaceReclaimer->run('spelling_cache');
                return ['complete' => true];
            },
            'notifications' => function (array $pass): array {
                $options = $this->currentMaintenanceOptions();
                $message = $this->appendAdminNotificationMessage('', $options, $pass['manual'], abj_service('plugin_logic'));
                $this->logger->infoMessage($this->appendDeveloperLogMessage($message, $options));
                return ['complete' => true];
            },
            'permalinks' => function (array $pass, float $deadline): array {
                $outcome = abj_service('permalink_cache')->runMaintenanceSlice($deadline);
                if (($outcome['complete'] ?? false) === true && empty($outcome['failure'])) {
                    $this->spaceReclaimer->run('permalink_cache');
                }
                return $outcome;
            },
            'updates' => static function (): array {
                abj_service('database_upgrades')->components()->pluginUpdateUpgrade()->updatePluginCheck();
                return ['complete' => true];
            },
        ];
    }

    /**
     * Persist a stable size target before the first destructive size slice.
     * @param MaintenancePass $pass
     * @return MaintenancePass
     */
    public function prepareMaintenanceStage(string $phase, array $pass): array {
        if ($phase !== 'logs_size' || $pass['log_plan'] === null) { return $pass; }
        $pass['log_plan'] = $this->retentionPolicy->retargetSizePlan(
            $this->currentMaintenanceOptions(), $pass['log_plan'],
            abj_service('view_read_service')->getLogsCount(0, ['_abj404_throw_on_view_query_error' => 1]), $pass['removed']);
        return $pass;
    }

    /** Capture the size baseline after schema insurance and before age deletion.
     * @param MaintenancePass $pass
     * @return MaintenancePass
     */
    public function captureLogSizeBaseline(array $pass): array {
        $options = $this->currentMaintenanceOptions();
        $view = abj_service('view_read_service');
        $metadata = null;
        $size = -1;
        try {
            $metadata = $this->tableStorage->metadata('logsv2');
            $size = $metadata === null ? 0 : $metadata['allocated_bytes'];
        } catch (Throwable $failure) {
            $this->logger->warnCaught('Log table allocation could not be read; size-based retention was skipped.', $failure);
        }
        if ($metadata !== null && function_exists('apply_filters')) {
            $size = (int)apply_filters('abj404_log_disk_usage', $size);
        }
        $pass['log_plan'] = $this->retentionPolicy->sizeRetentionPlan($options, $pass['log_plan'],
            $size, static function () use ($view): int { return $view->getLogsCount(0, ['_abj404_throw_on_view_query_error' => 1]); });
        return $pass;
    }

    /** @return array<string,mixed> Re-read settings before every destructive slice. */
    private function currentMaintenanceOptions(): array {
        $repository = abj_service('options_repository');
        $repository->clearCache();
        $options = $repository->getOptions(true);
        foreach (['capture_deletion', 'auto_deletion', 'manual_deletion', 'maximum_log_disk_usage',
            'auto_302_expiration_days', 'auto_trash_junk_urls', 'auto_trash_junk_patterns'] as $key) {
            $options[$key] = $repository->getRawSettingValue($key, $options[$key] ?? null);
        }
        return $options;
    }

    /**
     * @param array{key:string,statuses:string,label:string,limits:array<string,int>} $request
     * @return array{removed:int,complete:bool,failure:string}
     */
    private function redirectRetentionSlice(array $request): array {
        $count = $this->cleanupRepository->deleteOldRedirectsByType($this->currentMaintenanceOptions(), abj_clock()->now(),
            $request['key'], $request['statuses'], $request['label'], $request['limits']);
        return ['removed' => $count, 'complete' => $count < $request['limits']['batch_size'],
            'failure' => $this->cleanupRepository->lastCleanupFailure()];
    }

    private function isManualMaintenanceRun(): bool {
        $manuallyFired = ABJ_404_Solution_RequestInputNormalizer::getPostOrGetSanitize('manually_fired', 'false');
        return $this->f->strtolower($manuallyFired) == 'true';
    }

    /**
     * @param mixed $abj404logic
     * @return void
     */
    private function deleteTempExportFile($abj404logic): void {
        $tempFile = null;
        if (is_object($abj404logic) && method_exists($abj404logic, 'importExport')) {
            $importExport = $abj404logic->importExport();
            if (is_object($importExport) && method_exists($importExport, 'getExportFilename')) {
                $tempFile = $importExport->getExportFilename();
            }
        }
        if (is_string($tempFile) && $tempFile !== '' && file_exists($tempFile)) {
            ABJ_404_Solution_FileSystemService::safeUnlink($tempFile);
        }
    }

    /**
     * @param string $message
     * @param array<string, mixed> $options
     * @param bool $manuallyFired
     * @param mixed $abj404logic
     * @return string
     */
    private function appendAdminNotificationMessage(string $message, array $options, bool $manuallyFired, $abj404logic): string {
        $adminEmailVal = array_key_exists('admin_notification_email', $options) ? $options['admin_notification_email'] : '';
        $adminEmail = is_string($adminEmailVal) ? $adminEmailVal : '';
        if ($this->f->strlen(trim($adminEmail)) <= 5) {
            return $message . ', Admin email notification option turned off.';
        }

        if ($manuallyFired) {
            return $message . ', The admin email notification option is skipped for user initiated maintenance runs.';
        }

        if (!is_object($abj404logic) || !method_exists($abj404logic, 'pageOrdering')) {
            $this->logger->warn('Admin email notification skipped: plugin logic pageOrdering unavailable.');
            return $message . ', Admin email notification option unavailable.';
        }

        $pageOrdering = $abj404logic->pageOrdering();
        if (!is_object($pageOrdering) || !method_exists($pageOrdering, 'emailCaptured404Notification')) {
            $this->logger->warn('Admin email notification skipped: page ordering email sender unavailable.');
            return $message . ', Admin email notification option unavailable.';
        }

        return $message . ', ' . $pageOrdering->emailCaptured404Notification();
    }

    /**
     * @param string $message
     * @param array<string, mixed> $options
     * @return string
     */
    private function appendDeveloperLogMessage(string $message, array $options): string {
        if (!isset($options['send_error_logs']) || $options['send_error_logs'] != '1') {
            return $message;
        }

        // Drain any pending crash beacon first: a fatal/OOM that could not phone
        // home at the time is the highest-value signal, and it is independent of
        // whether there is also a fresh error line to email this run.
        if ($this->logger->drainCrashBeaconIfNecessary()) {
            $message .= ", Crash beacon reported to developer.";
        }

        if ($this->logger->emailErrorLogIfNecessary()) {
            return $message . ", Log file emailed to developer.";
        }

        if ($this->logger->sendHeartbeatIfDueWeekly()) {
            return $message . ", Heartbeat log emailed to developer.";
        }

        return $message;
    }

    /** @return bool Whether the debug log file was rotated. */
    function limitDebugFileSize(): bool {
        $renamed = false;

        $mbFileSize = $this->logger->getDebugFileSize() / 1024 / 1000;
        if ($mbFileSize > 10) {
            $this->logger->limitDebugFileSize();
            $renamed = true;
        }

        return $renamed;
    }

    /** @return int Number of duplicate redirect rows removed. */
    function removeDuplicatesCron(): int {
        return $this->cleanupRepository->removeDuplicatesCron();
    }

    /**
     * @param array<string, mixed> $options Plugin options array.
     * @return int Number of captured URLs auto-trashed.
     */
    function autoTrashJunkCapturedUrls(array $options): int {
        return $this->cleanupRepository->autoTrashJunkCapturedUrls($options);
    }

    /**
     * Move auto-created redirects to trash if they are older than the configured expiration.
     *
     * @return int Number of redirects moved to trash.
     */
    public function expireOldAutoRedirects(): int {
        $options = abj_service('options_repository')->getOptions();
        $days = $this->retentionPolicy->daysFromOptions(is_array($options) ? $options : array(), 'auto_302_expiration_days');
        return $this->cleanupRepository->expireOldAutoRedirects($days, abj_clock()->now());
    }
}
