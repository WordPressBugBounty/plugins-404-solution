<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: covered by tests/LoggingFeedbackTest.php public Logging feedback entry-point tests.

/**
 * Orchestrates debug-log feedback reports from the Logging facade.
 *
 * Owns the cron-context decisions for developer error reports and heartbeat
 * reports: debug-file presence checks, latest-error dedupe state, update
 * eligibility, feedback payload construction, and weekly heartbeat
 * guarding. File reading/writing and transport delivery remain delegated to
 * their existing collaborators.
 */
class ABJ404_Solution_LoggingFeedbackDispatcher {

    /** @var ABJ404_Solution_Logging */
    private $logging;
    /** @var ABJ404_Solution_ErrorEmailDedupeState|null */
    private $dedupeState = null;
    /** @var ABJ404_Solution_LoggingStateStore|null */
    private $loggingStateStore = null;

    private const HEARTBEAT_MIN_INSTALL_AGE_SECONDS = 5 * 86400;
    private const HEARTBEAT_INTERVAL_SECONDS = 7 * 86400;

    /**
     * @param ABJ404_Solution_Logging $logging Stable facade used for public-path behavior.
     */
    public function __construct(ABJ404_Solution_Logging $logging) {
        $this->logging = $logging;
    }

    /**
     * Queue a developer error report when the debug log contains a new error.
     *
     * @return bool
     */
    public function emailErrorLogIfNecessary(): bool {
        if (!$this->isErrorLogSendingEnabled()) {
            return false;
        }
        $debugFilePath = $this->logging->getDebugFilePath();
        $latestErrorLineFound = $this->logging->getLatestErrorLine();
        if ($latestErrorLineFound['num'] == -1) {
            $this->logging->debugMessage("No errors found in the log file.");
            return false;
        }

        $dedupe = $this->getDedupeState();
        $sentLine = $dedupe->readSentLine();
        $this->logging->debugMessage("Dedupe pointer: sentLine=" . $sentLine);

        if ($dedupe->isAlreadySent($sentLine, $latestErrorLineFound, $debugFilePath)) {
            $this->logging->debugMessage("The latest error line from the log file was already emailed. " .
                $latestErrorLineFound['num'] . ' <= ' . $sentLine);
            return false;
        }

        $pluginUpdateRepo = ABJ404_Solution_ServiceLocator::get('plugin_update_metadata_repository');
        if (!$pluginUpdateRepo->shouldEmailErrorFileFor($pluginUpdateRepo->getLatestPluginVersion())) {
            return false;
        }

        if (!$dedupe->recordSentLine($debugFilePath, $latestErrorLineFound)) {
            $this->logging->warn('Could not verify the error report dedupe pointer in logging settings.');
            return false;
        }

        try {
            return ABJ404_Solution_FeedbackSubmitter::reportError(array(
                'error_signature' => (string)($latestErrorLineFound['line'] ?? ''),
                'previously_sent_line' => (int)$sentLine,
                'error_count_in_log' => (int)$latestErrorLineFound['total_error_count'],
            ));
        } catch (\Throwable $e) {
            // buildPayload() throws if the payload fails its schema
            // contract; a build/transport failure must never escape this
            // cron-context call and crash the rest of the maintenance run.
            // errorMessage()'s second param only accepts Exception (not the
            // wider Throwable an \Error also matches), so the message/class
            // are folded into the log line itself rather than dropped.
            $this->logDispatchFailure('emailErrorLogIfNecessary: report build/send failed', $e);
            return false;
        }
    }

    /**
     * Queue a due heartbeat and acknowledge the exact snapshot delivered.
     *
     * @return bool True if a heartbeat was sent successfully.
     */
    public function sendHeartbeatIfDueWeekly(): bool {
        try {
            $state = $this->getLoggingStateStore();
            $errorCount = $this->heartbeatDue($state)
                ? fn(): int => (int)$this->logging->getLatestErrorLine()['total_error_count'] : null;
            return ABJ404_Solution_FeedbackHeartbeat::advance($state, $errorCount);
        } catch (\Throwable $e) {
            $this->logDispatchFailure('sendHeartbeatIfDueWeekly: report intake/reconciliation failed', $e);
            return false;
        }
    }

    private function heartbeatDue(ABJ404_Solution_LoggingStateStore $state): bool {
        if (!$this->isErrorLogSendingEnabled()) {
            $this->logging->debugMessage("Weekly heartbeat skipped: send_error_logs is disabled or unavailable.");
            return false;
        }
        $now = ABJ404_Solution_ServiceLocator::clock()->now();
        $installedAt = $this->installedAt();
        if ($installedAt <= 0) {
            $this->logging->debugMessage("Weekly heartbeat skipped: installed time unavailable.");
            return false;
        }

        $installAgeSeconds = $now - $installedAt;
        if ($installAgeSeconds < self::HEARTBEAT_MIN_INSTALL_AGE_SECONDS) {
            $this->logging->debugMessage("Weekly heartbeat skipped: plugin active for {$installAgeSeconds}s (< " .
                self::HEARTBEAT_MIN_INSTALL_AGE_SECONDS . "s).");
            return false;
        }

        $lastSentAt = $state->getLastHeartbeatSentAt();
        if ($lastSentAt > 0 && ($now - $lastSentAt) < self::HEARTBEAT_INTERVAL_SECONDS) {
            $this->logging->debugMessage("Weekly heartbeat skipped: last sent at {$lastSentAt}.");
            return false;
        }

        return file_exists($this->logging->getDebugFilePath());
    }

    /**
     * Record a report build/send failure at the severity its cause deserves.
     *
     * These run in the async maintenance (cron) context, which is also where a
     * plugin self-update lands on a live request: WordPress swaps the plugin
     * directory underneath the running process, and a class the incoming
     * release added cannot be resolved (production report 266). That is a
     * hosting event which fixes itself on the next run, so it degrades to a
     * warning; a real schema-contract or transport failure still reports as an
     * error.
     *
     * @param string $context Already-composed prefix naming the failed step.
     * @param \Throwable $e
     * @return void
     */
    private function logDispatchFailure($context, \Throwable $e) {
        $message = $context . ': ' . get_class($e) . ': ' . $e->getMessage();
        if (function_exists('abj404_logCallbackFailure')) {
            abj404_logCallbackFailure($this->logging, $message, $e);
            return;
        }
        $this->logging->errorMessage($message, $e instanceof \Exception ? $e : null);
    }

    /**
     * Drain any pending crash beacon and report it as a post-mortem `error`
     * report. Runs in the same async maintenance context as the error-log and
     * heartbeat dispatch (and under the same send_error_logs opt-in), so a fatal
     * or OOM that could not phone home at the time gets reported on the next
     * healthy maintenance run (after a plugin update, for an every-request OOM).
     *
     * A request that booted on 4.4.2 while the plugin was being updated may hold that release's reporter (FeedbackTransport
     * requires it), which has no drainCurrentSite(), and this dispatcher is built after the files were swapped. The beacon is
     * still on disk and the next maintenance pass runs on current classes, so the drain waits for it instead of ending in an
     * Error. The check asks the class in memory rather than trapping the missing method.
     *
     * Delete with 4.4.2 update support: call ABJ404_Solution_CrashBeaconReporter::drainCurrentSite() directly.
     *
     * @return bool True when the crash report was accepted for delivery.
     */
    public function drainCrashBeaconIfNecessary(): bool {
        if (!(new ReflectionClass('ABJ404_Solution_CrashBeaconReporter'))->hasMethod('drainCurrentSite')) {
            return false;
        }
        return ABJ404_Solution_CrashBeaconReporter::drainCurrentSite();
    }

    /**
     * @return ABJ404_Solution_ErrorEmailDedupeState
     */
    private function getDedupeState(): ABJ404_Solution_ErrorEmailDedupeState {
        if ($this->dedupeState === null) {
            $this->dedupeState = new ABJ404_Solution_ErrorEmailDedupeState(
                $this->getLoggingStateStore());
        }
        return $this->dedupeState;
    }

    private function getLoggingStateStore(): ABJ404_Solution_LoggingStateStore {
        if ($this->loggingStateStore === null) {
            $this->loggingStateStore = ABJ404_Solution_LoggingStateStore::resolve();
        }
        return $this->loggingStateStore;
    }

    private function installedAt(): int {
        if (!function_exists('get_option')) {
            return 0;
        }
        $installedAt = ABJ404_Solution_OptionShapeRead::scalar('abj404_installed_time', null);
        return ABJ404_Solution_ExactInteger::readOr($installedAt, 0, 0);
    }

    private function isErrorLogSendingEnabled(): bool {
        return function_exists('abj404_report_consent') && abj404_report_consent();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LoggingFeedbackDispatcher::class);
}
