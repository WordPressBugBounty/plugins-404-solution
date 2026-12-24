<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/CronExactEventConsumer.php';

/**
 * Owns WordPress cron primitive access for plugin scheduling code.
 *
 * Domain services decide whether work is needed; this adapter owns hook names,
 * schedule checks, wall-clock offsets, and clearing/unscheduling around the
 * WordPress cron API.
 *
 * It performs the writes but does not judge them: what a refused write means,
 * and what gets said about it, belongs to
 * {@see ABJ404_Solution_CronWriteOutcome} (whose reads go through
 * {@see ABJ404_Solution_ScheduledEventInspector}), because WordPress reports
 * several already-satisfied outcomes as failures and believing them mails the
 * plugin author an ERROR about work that was already done.
 */
class ABJ404_Solution_CronScheduler {

    const HOOK_CLEANUP = 'abj404_cleanupCronAction';
    const HOOK_GSC_FETCH = 'abj404_gsc_fetch_cron';
    const HOOK_GSC_BACKGROUND_REFRESH = 'abj404_gsc_background_refresh';
    const HOOK_UPDATE_PERMALINK_CACHE = 'abj404_updatePermalinkCacheAction';
    const HOOK_UPDATE_LOGS_HITS_TABLE = 'abj404_updateLogsHitsTableAction';
    const HOOK_SEND_DIGEST = 'abj404_send_digest';
    const HOOK_REBUILD_NGRAM_CACHE = 'abj404_rebuild_ngram_cache_hook';
    const HOOK_LOGSV2_CANONICAL_BACKFILL = 'abj404_logsv2_canonical_backfill';
    const HOOK_LOGSV2_MIN_LOG_ID_BACKFILL = 'abj404_logsv2_min_log_id_backfill';
    const HOOK_REDIRECTS_DENORM_BACKFILL = 'abj404_redirects_denorm_backfill';
    const HOOK_REDIRECTS_DENORM_RECONCILE_RESUME = 'abj404_redirects_denorm_reconcile_resume';
    const HOOK_REDIRECTS_SORT_KEY_BACKFILL = 'abj404_redirects_sort_key_backfill';
    /** Package outbox wakeup. Legacy events with a UUID are removed by the upgrade. */
    const HOOK_SEND_QUEUED_REPORT = ABJ404_Solution_WordPressRequestHooks::QUEUED_REPORT_HOOK;
    const HOOK_REFRESH_STATUS_COUNTS = 'abj404_refresh_status_counts';
    const HOOK_REPAIR_COLLATIONS = 'abj404_repair_collations';
    const HOOK_REPAIR_ADMIN_TABLES = 'abj404_admin_table_repair';
    const HOOK_LEGACY_PAGE_RECOVERY = 'abj404_legacy_page_recovery';
    const HOOK_NETWORK_ACTIVATION = 'abj404_network_activation_hook';
    const HOOK_NETWORK_ACTIVATION_BACKGROUND = 'abj404_network_activation_background';
    const HOOK_NETWORK_UPGRADE_BACKGROUND = 'abj404_network_upgrade_background';
    const HOOK_DUPLICATE_LEGACY = 'abj404_duplicateCronAction';
    const HOOK_REMOVE_DUPLICATES_LEGACY = 'removeDuplicatesCron';
    const HOOK_DELETE_OLD_REDIRECTS_LEGACY = 'deleteOldRedirectsCron';
    // The staged view_done rebuild cron was removed in the denorm chain, but
    // sites upgrading from a build that scheduled it may still carry the event;
    // Deactivation and uninstall clear it through the shared runtime inventory.
    const HOOK_REBUILD_VIEW_DONE_LEGACY = 'abj404_rebuildViewDone';

    /** @var callable(string,array<string,mixed>,callable):mixed|null */
    private static $statusCountOperationTracer = null;

    /** @var ABJ404_Solution_Clock */
    private $clock;

    /** @var ABJ404_Solution_CronWriteOutcome Decides what a refused write meant, and reports it. */
    private $outcome;

    /** @var ABJ404_Solution_ScheduledEventInspector Read side of the cron store. */
    private $inspector;

    /**
     * @param ABJ404_Solution_Clock $clock
     * @param ABJ404_Solution_Logging|null $logger
     * @param ABJ404_Solution_ScheduledEventInspector|null $inspector Defaults to a plain one; it owns no state.
     */
    public function __construct(
        ABJ404_Solution_Clock $clock,
        $logger = null,
        ?ABJ404_Solution_ScheduledEventInspector $inspector = null
    ) {
        $this->clock = $clock;
        $this->inspector = $inspector !== null ? $inspector : new ABJ404_Solution_ScheduledEventInspector();
        $this->outcome = new ABJ404_Solution_CronWriteOutcome($logger, $this->inspector);
    }

    /** @param callable(string,array<string,mixed>,callable):mixed|null $tracer */
    public static function setStatusCountOperationTracer($tracer): void {
        self::$statusCountOperationTracer = $tracer;
    }

    /** @return int */
    public function now(): int {
        return $this->clock->now();
    }

    /** @return string */
    public function lastFailureDetail(): string {
        return $this->outcome->lastFailureDetail();
    }

    public function lastScheduleDatabaseError(): ?string {
        return $this->outcome->lastScheduleDatabaseError();
    }

    /**
     * @param string $hook
     * @param array<int, mixed> $args
     * @return int|false
     */
    public function nextScheduled(string $hook, array $args = array()) {
        return self::traceStatusCountOperation(
            $hook,
            'next_scheduled_check',
            function () use ($hook, $args) {
                if (!function_exists('wp_next_scheduled')) {
                    return false;
                }
                return empty($args)
                    ? wp_next_scheduled($hook)
                    : wp_next_scheduled($hook, array_values($args));
            }
        );
    }

    /**
     * Whether anything at all is queued for a hook, whatever arguments it
     * carries.
     *
     * The question {@see nextScheduled()} cannot answer: WordPress identifies
     * an event by hook AND arguments, so a no-args probe is blind to every
     * chain that carries a cursor or a counter in its args. Callers that arm a
     * self-rescheduling chain ask this first, so they recognize their own
     * in-flight link instead of queueing a second one beside it.
     *
     * @param string $hook
     * @return bool
     */
    public function hasAnyScheduledEvent(string $hook): bool {
        return $this->inspector->anyEventIsStored($hook);
    }

    /** Make the next cron-store observation read durable cross-request state. */
    public function refreshStoredEventReads(): void {
        $this->inspector->refreshCronStoreReads();
    }

    /**
     * @param string $hook
     * @param array<int, mixed> $args
     * @return bool
     */
    public function scheduleSingleIfMissing(string $hook, int $delaySeconds = 0, array $args = array()): bool {
        if ($this->nextScheduled($hook, $args) !== false) {
            return true;
        }
        return $this->scheduleSingle($hook, $delaySeconds, $args);
    }

    /** Schedule the wake on the site that owns network maintenance and its lease. */
    public function scheduleNetworkMaintenanceWake(string $hook, int $delaySeconds = 0): bool {
        return ABJ404_Solution_NetworkLockScope::run(ABJ404_Solution_NetworkLockScope::NETWORK_MAINTENANCE_KEY,
            fn(): bool => $this->scheduleSingleIfMissing($hook, $delaySeconds), false);
    }

    /**
     * @param string $hook
     * @param array<int, mixed> $args
     * @return bool
     */
    public function scheduleSingle(string $hook, int $delaySeconds = 0, array $args = array()): bool {
        return $this->scheduleSingleAt($hook, $this->timestampAfter($delaySeconds), $args);
    }

    /**
     * @param string $hook
     * @param array<int, mixed> $args
     * @return bool
     */
    public function scheduleSingleAt(string $hook, int $timestamp, array $args = array()): bool {
        if (!function_exists('wp_schedule_single_event')) {
            $this->outcome->reportScheduleFailure(array(
                'hook' => $hook,
                'recurrence' => null,
                'timestamp' => $timestamp,
                'args' => $args,
                'errorCode' => 'cron_primitive_unavailable',
                'detail' => 'wp_schedule_single_event unavailable',
                'now' => $this->clock->now(),
            ));
            return false;
        }
        $eventArgs = array_values($args);
        $writers = array(
            self::HOOK_CLEANUP => static fn() => wp_schedule_single_event($timestamp, 'abj404_cleanupCronAction', $eventArgs, true),
            self::HOOK_GSC_FETCH => static fn() => wp_schedule_single_event($timestamp, 'abj404_gsc_fetch_cron', $eventArgs, true),
            self::HOOK_GSC_BACKGROUND_REFRESH => static fn() => wp_schedule_single_event($timestamp, 'abj404_gsc_background_refresh', $eventArgs, true),
            self::HOOK_UPDATE_PERMALINK_CACHE => static fn() => wp_schedule_single_event($timestamp, 'abj404_updatePermalinkCacheAction', $eventArgs, true),
            self::HOOK_UPDATE_LOGS_HITS_TABLE => static fn() => wp_schedule_single_event($timestamp, 'abj404_updateLogsHitsTableAction', $eventArgs, true),
            self::HOOK_SEND_DIGEST => static fn() => wp_schedule_single_event($timestamp, 'abj404_send_digest', $eventArgs, true),
            self::HOOK_REBUILD_NGRAM_CACHE => static fn() => wp_schedule_single_event($timestamp, 'abj404_rebuild_ngram_cache_hook', $eventArgs, true),
            self::HOOK_LOGSV2_CANONICAL_BACKFILL => static fn() => wp_schedule_single_event($timestamp, 'abj404_logsv2_canonical_backfill', $eventArgs, true),
            self::HOOK_LOGSV2_MIN_LOG_ID_BACKFILL => static fn() => wp_schedule_single_event($timestamp, 'abj404_logsv2_min_log_id_backfill', $eventArgs, true),
            self::HOOK_REDIRECTS_DENORM_BACKFILL => static fn() => wp_schedule_single_event($timestamp, 'abj404_redirects_denorm_backfill', $eventArgs, true),
            self::HOOK_REDIRECTS_DENORM_RECONCILE_RESUME => static fn() => wp_schedule_single_event($timestamp, 'abj404_redirects_denorm_reconcile_resume', $eventArgs, true),
            self::HOOK_REDIRECTS_SORT_KEY_BACKFILL => static fn() => wp_schedule_single_event($timestamp, 'abj404_redirects_sort_key_backfill', $eventArgs, true),
            self::HOOK_SEND_QUEUED_REPORT => static fn() => wp_schedule_single_event($timestamp, 'abj404_send_queued_report', $eventArgs, true),
            self::HOOK_REFRESH_STATUS_COUNTS => static fn() => wp_schedule_single_event($timestamp, 'abj404_refresh_status_counts', $eventArgs, true),
            self::HOOK_REPAIR_COLLATIONS => static fn() => wp_schedule_single_event($timestamp, 'abj404_repair_collations', $eventArgs, true),
            self::HOOK_REPAIR_ADMIN_TABLES => static fn() => wp_schedule_single_event($timestamp, 'abj404_admin_table_repair', $eventArgs, true),
            self::HOOK_LEGACY_PAGE_RECOVERY => static fn() => wp_schedule_single_event($timestamp, 'abj404_legacy_page_recovery', $eventArgs, true),
            self::HOOK_NETWORK_ACTIVATION => static fn() => wp_schedule_single_event($timestamp, 'abj404_network_activation_hook', $eventArgs, true),
            self::HOOK_NETWORK_ACTIVATION_BACKGROUND => static fn() => wp_schedule_single_event($timestamp, 'abj404_network_activation_background', $eventArgs, true),
            self::HOOK_NETWORK_UPGRADE_BACKGROUND => static fn() => wp_schedule_single_event($timestamp, 'abj404_network_upgrade_background', $eventArgs, true),
        );
        $write = $writers[$hook] ?? null;
        if ($write === null) {
            $this->outcome->reportScheduleFailure(array(
                'hook' => $hook,
                'recurrence' => null,
                'timestamp' => $timestamp,
                'args' => $args,
                'errorCode' => 'cron_hook_not_registered',
                'detail' => 'No single-event writer for this hook',
                'now' => $this->clock->now(),
            ));
            return false;
        }
        $scheduled = self::traceStatusCountOperation($hook, 'scheduling_write', $write);
        if ($this->outcome->reportsFailure($scheduled)) {
            return $this->outcome->resolveSingleWrite(array(
                'writeResult' => $scheduled,
                'hook' => $hook,
                'args' => $args,
                'timestamp' => $timestamp,
                'now' => $this->clock->now(),
            ));
        }
        return true;
    }

    /**
     * @template T
     * @param callable():T $work
     * @return T
     */
    private static function traceStatusCountOperation(
        string $hook,
        string $operation,
        callable $work
    ) {
        if ($hook !== self::HOOK_REFRESH_STATUS_COUNTS
                || self::$statusCountOperationTracer === null) {
            return $work();
        }
        return (self::$statusCountOperationTracer)(
            $operation,
            array('family' => 'status_refresh_cron'),
            $work
        );
    }

    /**
     * Removes one identified occurrence without affecting sibling events.
     *
     * @param array{timestamp: int, hook: string, args: array<int, mixed>, expectedNextTimestamp: int} $request
     *        expectedNextTimestamp is what nextScheduled() must report afterwards on
     *   WordPress builds whose unschedule primitive returns no status of its own.
     */
    public function unscheduleAt(array $request): bool {
        $timestamp = $request['timestamp'];
        $hook = $request['hook'];
        $args = $request['args'];
        $expectedNextTimestamp = $request['expectedNextTimestamp'];
        if (!function_exists('wp_unschedule_event')) {
            $this->outcome->reportUnavailablePrimitive(array(
                'verb' => 'unschedule',
                'hook' => $hook,
                'primitive' => 'wp_unschedule_event',
            ));
            return false;
        }
		$result = wp_unschedule_event($timestamp, $hook, array_values($args), true);
        if ($this->outcome->reportsFailure($result)) {
            return $this->outcome->resolveRemoval(array(
                'writeResult' => $result,
                'hook' => $hook,
                'args' => $args,
                'timestamp' => $timestamp,
            ));
        }
        if ($result === null && $this->nextScheduled($hook, $args) !== $expectedNextTimestamp) {
            return $this->outcome->reportRemovalNotVerified($hook, $timestamp);
        }
        return true;
    }

    /** @param array{timestamp:int,hook:string,args:array<int,mixed>} $request */
    public function consumeExactEvent(array $request): bool {
        return (new ABJ404_Solution_CronExactEventConsumer($this->inspector, $this->outcome))->consume($request);
    }

    /** Choose the first daily occurrence in the site's local off-peak window. */
    public static function dailyWindowTimestamp(int $startHour, int $endHour): int {
        $timeForEvent = sprintf('%02d:%02d:%02d', random_int($startHour, $endHour), random_int(10, 59), random_int(10, 59));
        return (new DateTimeImmutable('today ' . $timeForEvent, ABJ404_Solution_SiteTimezone::resolve()))->getTimestamp();
    }

    /** Upgrade-only: 4.4.x activation code calls this after an update swapped the files. The current schedule is applied by the next request. */
    public function scheduleDailyInWindowIfMissing(string $hook, int $startHour, int $endHour): bool {
        return false;
    }

    /**
     * Upgrade-only: the 4.4.x recurrence code calls this after an update swapped the files. Nothing is written.
     *
     * @param array<string, mixed> $request
     */
    public function scheduleRecurringAt(array $request): bool {
        return false;
    }

    /**
     * @param array<int, mixed> $args
     * @return void
     */
    public function clearHook(string $hook, array $args = array()): void {
        if (!function_exists('wp_clear_scheduled_hook')) {
            $this->outcome->reportUnavailablePrimitive(array(
                'verb' => 'clear',
                'hook' => $hook,
                'primitive' => 'wp_clear_scheduled_hook',
            ));
            return;
        }
        empty($args) ? wp_clear_scheduled_hook($hook) : wp_clear_scheduled_hook($hook, array_values($args));
    }

    /**
     * @param array<int, mixed> $args
     * @return void
     */
    public function unscheduleAllOccurrences(string $hook, array $args = array()): void {
        if (!function_exists('wp_unschedule_event')) {
            $this->outcome->reportUnavailablePrimitive(array(
                'verb' => 'unschedule',
                'hook' => $hook,
                'primitive' => 'wp_unschedule_event',
            ));
            return;
        }
        $timestamp = $this->nextScheduled($hook, $args);
        while ($timestamp !== false) {
		$result = wp_unschedule_event($timestamp, $hook, array_values($args), true);

            // A refused removal leaves the occurrence exactly where it was, so
            // the next read returns the same timestamp and asking again can
            // only produce the same refusal. wp_unschedule_event() refuses on a
            // failed cron-store write, and since WordPress 5.7 any plugin on
            // the `pre_unschedule_event` filter can short-circuit it without
            // removing anything.
            if ($this->outcome->reportsFailure($result)) {
                $this->outcome->resolveRemoval(array(
                    'writeResult' => $result,
                    'hook' => $hook,
                    'args' => $args,
                    'timestamp' => $timestamp,
                ));
                return;
            }

            $next = $this->nextScheduled($hook, $args);

            // Terminate on lack of progress rather than on the primitive's
            // answer alone. A short-circuiting filter can return a truthy value
            // while removing nothing, and builds before 5.7 report no status at
            // all, so "it said it worked" is not evidence the occurrence is
            // gone. Advancing is.
            if ($next === $timestamp) {
                $this->outcome->reportRemovalNotVerified($hook, $timestamp);
                return;
            }

            $timestamp = $next;
        }
    }

    /**
     * @param array<int, string>|null $hooks
     * @return void
     */
    public function clearRegisteredHooks(?array $hooks = null): void {
        foreach ($hooks ?? self::registeredHooks() as $hook) {
            if (!function_exists('wp_unschedule_hook')) {
                $this->outcome->reportUnavailablePrimitive([
                    'verb' => 'clear', 'hook' => $hook, 'primitive' => 'wp_unschedule_hook',
                ]);
                continue;
            }
            $this->outcome->resolveHookRemoval([
                'writeResult' => wp_unschedule_hook($hook, true), 'hook' => $hook,
            ]);
        }
    }

    /**
     * @return array<int, string>
     */
    public static function registeredHooks(): array {
        if (ABJ404_Solution_ReleaseBoundary::replaced()) {
            return array();
        }
        $cron = require dirname(__DIR__) . '/data/cron-listeners.php';
        return array_merge(array_keys($cron['listeners']), $cron['runtimeHooks'], array(
            self::HOOK_DUPLICATE_LEGACY,
            self::HOOK_REMOVE_DUPLICATES_LEGACY,
            self::HOOK_DELETE_OLD_REDIRECTS_LEGACY,
            self::HOOK_REBUILD_VIEW_DONE_LEGACY,
        ));
    }

    /**
     * The wall-clock second a delay of $delaySeconds lands on, measured against
     * the same clock every write here uses.
     *
     * Public so a caller that has to SAY which timestamp it asked for can hold
     * the one value and hand it to both {@see scheduleSingleAt()} and its own
     * diagnostics, rather than re-deriving it. A diagnostic that recomputes the
     * request it is describing is free to describe a request nobody made, which
     * is how a stalled n-gram rebuild reported a schedule time ten seconds out
     * while the chain had actually backed off (production report 294).
     *
     * @param int $delaySeconds Negative delays are clamped to now.
     */
    public function timestampAfter(int $delaySeconds): int {
        return $this->clock->now() + max(0, $delaySeconds);
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_CronScheduler::class);
}
