<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Decides whether the asynchronous N-gram cache rebuild needs to be started
 * or resumed, and arms the WP-Cron chain when it does.
 *
 * Arming is a decision with many callers -- the 404 request path on an empty
 * cache, the daily reconciler when its backlog is beyond incremental repair,
 * the admin rebuild button, the activation/upgrade initializer -- and it is
 * the half of the rebuild lifecycle where the "is a rebuild already running?"
 * question has to be answered correctly. Running the batches once armed is a
 * separate concern with exactly one caller (the cron callback) and lives in
 * {@see ABJ404_Solution_NGramCacheRebuildBatchRunner}.
 *
 * Lock acquisition is owned by the orchestrator
 * (DatabaseUpgradeNGram). This collaborator assumes the appropriate
 * SyncUtils lock is already held when its methods are called.
 *
 * Cross-component caller note: `countTotalPagesForRebuild()` is
 * reachable from outside (a multisite race-condition test invokes it
 * through the upgrade dispatcher) so it must remain a stable public
 * surface on this collaborator.
 */
class ABJ404_Solution_NGramCacheRebuildScheduler {

    /** WP-Cron hook this scheduler enqueues. */
    const REBUILD_CRON_HOOK = 'abj404_rebuild_ngram_cache_hook';

    /**
     * How far out the first tick of a chain is queued. Named rather than
     * repeated as a literal because it is quoted back to the admin and used in
     * the failure diagnostic, and three copies of a number that has to agree is
     * three chances for them not to.
     */
    const START_DELAY_SECONDS = 30;

    /** Limit repeated attempts to schedule the same incremental backlog. */
    const BACKLOG_REBUILD_COOLDOWN_KEY = 'abj404_ngram_backlog_rebuild_cooldown';

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_NGramNetworkOptionStore */
    private $optionStore;

    /** @var ABJ404_Solution_CronScheduler */
    private $cronScheduler;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_NGramNetworkOptionStore $optionStore
     * @param ABJ404_Solution_CronScheduler|null $cronScheduler
     */
    public function __construct($dbCore, $logger, $optionStore, ?ABJ404_Solution_CronScheduler $cronScheduler = null) {
        $this->dbCore = $dbCore;
        $this->logger = $logger;
        $this->optionStore = $optionStore;
        $this->cronScheduler = $cronScheduler instanceof ABJ404_Solution_CronScheduler
            ? $cronScheduler
            : ABJ404_Solution_ServiceLocator::cronScheduler();
    }

    /**
     * Hand a backlog incremental reconciliation cannot close to the bulk
     * rebuild, which processes 1,000 rows per cron run until it catches up.
     * The caller's scheduling entry point acquires the scheduler lock and
     * no-ops for an armed chain. The existing one-hour cooldown also limits
     * attempts when a chain cannot make progress.
     *
     * @param mixed $remainingCount Reconciler's remaining post count, if known.
     * @param ABJ404_Solution_Logging $logger
     * @param callable():bool $schedule
     */
    public static function scheduleBackloggedRebuild($remainingCount, $logger, callable $schedule): void {
        if (function_exists('get_transient') && get_transient(self::BACKLOG_REBUILD_COOLDOWN_KEY)) {
            $logger->debugMessage(
                "N-gram backlog rebuild already armed within the cooldown window. Skipping.");
            return;
        }

        $count = ABJ404_Solution_ExactInteger::read($remainingCount, 0);
        $remaining = $count === null ? 'an unknown number of' : (string)$count;
        $logger->infoMessage(
            "N-gram cache backlog of {$remaining} posts is beyond incremental sync capacity. "
            . "Handing off to the bulk rebuild.");

        $scheduled = $schedule();

        if (function_exists('set_transient')) {
            $ttl = defined('HOUR_IN_SECONDS') ? (int) HOUR_IN_SECONDS : 3600;
            // @cache-write-audit: opt-out - escalation cooldown marker, not query result data.
            // allow-cache-empty: fixed rate-limit marker, not a cached query payload.
            set_transient(self::BACKLOG_REBUILD_COOLDOWN_KEY, 1, $ttl);
        }

        if (!$scheduled) {
            $logger->warn(
                "N-gram cache backlog rebuild could not be scheduled; the incremental sync "
                . "keeps draining it until the next attempt.");
        }
    }

    /**
     * Enqueue a single cron-driven rebuild if one is not already
     * pending or in progress.
     *
     * "In progress" is decided by whether the cron chain is still armed, NOT
     * by whether the offset is non-zero. A partially-advanced offset with no
     * queued event is a rebuild whose chain DIED (cron refused, request
     * killed, plugin update mid-walk); reading that as "already in progress"
     * is what left wedged rebuilds unrecoverable for months, because every
     * caller that asked for a rebuild -- the 404 request path, the daily
     * reconciler, the activation initializer -- was told one was already
     * running. A stalled chain is resumed from its own offset rather than
     * restarted from zero, so no completed work is repeated.
     *
     * @return bool true when scheduling succeeded or was a no-op
     *              because a rebuild is already pending/in progress;
     *              false when WP-Cron rejected the schedule call.
     */
    public function scheduleRebuild() {
        $currentOffset = $this->currentRebuildOffset();

        $hookName = self::REBUILD_CRON_HOOK;
        $armedAt = $this->armedRebuildTimestamp();
        if ($armedAt !== false) {
            // Site-local, not date(): date() renders in whatever timezone the
            // host process happens to default to, so the same event reads
            // differently on two hosts and the line cannot be compared against
            // anything else in the log.
            $this->logger->debugMessage(
                "N-gram cache rebuild already scheduled for "
                . ABJ404_Solution_SiteLocalTimestamp::format('Y-m-d H:i:s T', $armedAt));
            return true;
        }

        $totalPages = $this->countTotalPagesForRebuild();

        // A positive offset with nothing queued is a stalled walk. Resume it
        // where it stopped. If total-page counting is unavailable we cannot
        // tell "stalled mid-walk" from "finished", so treat in-flight state as
        // resumable rather than discarding it.
        $resuming = $currentOffset > 0 && ($totalPages <= 0 || $currentOffset < $totalPages);

        if ($resuming) {
            $this->logger->infoMessage(
                "N-gram cache rebuild stalled at offset {$currentOffset} of {$totalPages} with no queued event. Resuming.");
        } else {
            $this->optionStore->updateOption(ABJ404_Solution_NGramRebuildProgressState::OPTION_REBUILD_PAGE_ID, 0);
            $this->optionStore->updateOption('abj404_ngram_rebuild_offset', 0);
        }

        // Resolved to an absolute second ONCE, then used both to ask and to
        // report. Computing it twice against the clock let the reported
        // schedule time differ from the requested one whenever the two reads
        // straddled a second boundary.
        $scheduleTime = $this->cronScheduler->timestampAfter(self::START_DELAY_SECONDS);
        // Resumed events carry the offset as their cron argument, exactly like
        // the chain's own reschedules, so armedRebuildTimestamp() recognizes
        // them and a second caller cannot start a parallel chain.
        $scheduled = $this->cronScheduler->scheduleSingleAt(
            $hookName, $scheduleTime, $resuming ? [$currentOffset] : []);

        if ($scheduled === false) {
            $this->reportScheduleFailure($hookName, $scheduleTime);
            return false;
        }

        $context = is_multisite() ? ' (network-wide)' : '';
        $this->logger->infoMessage(
            "N-gram cache rebuild scheduled to start in " . self::START_DELAY_SECONDS . " seconds{$context}.");
        return true;
    }

    /**
     * Timestamp of the queued rebuild event, or false when the chain is not
     * armed.
     *
     * Two probes are needed because WP-Cron identifies an event by hook AND
     * arguments: the first tick of a chain (and every multisite reschedule) is
     * enqueued with no arguments, while a single-site chain in flight
     * reschedules itself as scheduleSingle($hook, <retry delay>, [$offset]) --
     * the delay varies with the chain's backoff, the arguments do not. A no-args
     * probe alone cannot see an in-flight chain, so it would report every
     * healthy mid-walk rebuild as unarmed and spawn a second chain beside it.
     *
     * Public, and reading the offset itself rather than taking it as a
     * parameter, because it is the ONE place that knows how this chain is
     * identified in the cron store. Every other "is a rebuild queued?" question
     * -- the failure diagnostic below, the Tools-tab rebuild button -- routes
     * through here instead of issuing its own probe. Each private copy of that
     * question was a single no-args probe, and each therefore answered "not
     * queued" for a healthy in-flight single-site chain.
     *
     * @return int|false
     */
    public function armedRebuildTimestamp() {
        $event = $this->queuedRebuildEvent();
        return $event === false ? false : $event['timestamp'];
    }

    /**
     * Whether this site has proved WP-Cron is not dispatching (any hook).
     *
     * @param int|null $observedEventTimestamp This chain's own stored event, already read.
     */
    public function cronDispatchStallProven(?int $observedEventTimestamp = null): bool {
        return (new ABJ404_Solution_CronDispatchStallEvidence($this->cronScheduler))
            ->isProven($observedEventTimestamp);
    }

    /** Refresh the durable cron option before selecting this chain's event. */
    public function refreshCronStoreReads(): void {
        $this->cronScheduler->refreshStoredEventReads();
    }

    /**
     * Select the one event identity this rebuild chain can own.
     *
     * The no-argument initial event is preferred; once the authoritative
     * cursor is positive, the continuation carries that exact offset. All
     * consumers use this selected timestamp and argument list together so a
     * fallback cannot unschedule a different hook occurrence.
     *
     * @return array{timestamp:int,args:array<int,mixed>}|false
     */
    public function queuedRebuildEvent() {
        $hookName = self::REBUILD_CRON_HOOK;
        $nextScheduled = $this->cronScheduler->nextScheduled($hookName);
        if ($nextScheduled !== false) {
            $event = $this->normalizeQueuedEvent($nextScheduled, array());
            return $event === null ? false : $event;
        }
        $currentOffset = $this->currentRebuildOffset();
        if ($currentOffset > 0) {
            $nextForOffset = $this->cronScheduler->nextScheduled($hookName, [$currentOffset]);
            if ($nextForOffset !== false) {
                $event = $this->normalizeQueuedEvent($nextForOffset, [$currentOffset]);
                return $event === null ? false : $event;
            }
        }
        return false;
    }

    /**
     * Consume the exact event selected by queuedRebuildEvent().
     *
     * @param array{timestamp:int,hook:string,args:array<int,mixed>} $request
     * @return bool
     */
    public function consumeExactEvent(array $request): bool {
        return $this->cronScheduler->consumeExactEvent($request);
    }

    /**
     * @param mixed $timestamp
     * @param array<int,mixed> $args
     * @return array{timestamp:int,args:array<int,mixed>}|null
     */
    private function normalizeQueuedEvent($timestamp, array $args): ?array {
        $normalizedTimestamp = ABJ404_Solution_ExactInteger::read($timestamp, 1);
        if ($normalizedTimestamp === null) {
            $this->logger->warn('N-gram rebuild cron event had an unreadable timestamp; refusing fallback admission.');
            return null;
        }
        return array('timestamp' => $normalizedTimestamp, 'args' => array_values($args));
    }

    /**
     * The rebuild cursor as stored, coerced to an offset.
     *
     * @return int
     */
    private function currentRebuildOffset(): int {
        $raw = $this->optionStore->getOption('abj404_ngram_rebuild_offset', 0);
        return is_scalar($raw) ? (int)$raw : 0;
    }

    /**
     * Count the total number of permalink-cache rows the rebuild has
     * to cover. In a network-activated multisite install this sums
     * across every site; in single-site it returns the current site
     * only.
     *
     * @return int
     */
    public function countTotalPagesForRebuild() {
        if (!$this->optionStore->isNetworkActivated()) {
            $permalinkCacheTable = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_permalink_cache');
            return $this->dbCore->queryScalarInt("SELECT COUNT(*) AS c FROM {$permalinkCacheTable}");
        }

        $sites = get_sites(array('fields' => 'ids', 'number' => 0));
        $totalPages = 0;

        foreach ($sites as $blog_id) {
            switch_to_blog($blog_id);
            try {
                $permalinkCacheTable = $this->dbCore->tableNameResolver()->getPrefixedTableName('abj404_permalink_cache');
                // A site created after the network activation has no plugin tables until its
                // activation reaches it: it has no pages to count, and asking the engine for its
                // missing table writes a database error to debug.log on every network each time.
                // Only a proven absence skips the read; an unanswerable probe still reads and the
                // query handler reports whatever is wrong. The count must not bootstrap its tables.
                $tableStatus = $this->dbCore->tableNameResolver()->tableExistenceStatus($permalinkCacheTable);
                if ($tableStatus === ABJ404_Solution_DatabaseTableNameResolver::TABLE_ABSENT) {
                    continue;
                }
                $totalPages += $this->dbCore->queryScalarInt("SELECT COUNT(*) AS c FROM {$permalinkCacheTable}",
                    array('skip_repair' => true));
            } finally {
                restore_current_blog();
            }
        }

        return $totalPages;
    }

    /**
     * Initial schedule failed: emit a diagnostic error log and, if a
     * concurrent infra DB error is in play, surface it through the
     * plugin-page admin-notice classifier.
     */
    private function reportScheduleFailure(string $hookName, int $scheduleTime): void {
        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            $this->logger->errorMessage(
                "Cannot schedule N-gram cache rebuild: WP-Cron is disabled (DISABLE_WP_CRON=true). " .
                "Consider enabling WP-Cron or using server-side cron with a fallback mechanism."
            );
            return;
        }

        $dbError = ABJ404_Solution_CronSchedulerFallback::lastScheduleDatabaseError($this->cronScheduler);
        $cronDisabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        // Asked through the armed check rather than probed directly: WP-Cron
        // identifies an event by hook AND args, and a resumed chain carries its
        // offset as an argument, so a bare no-args probe here reported
        // "Already scheduled: no" for a hook that had an event queued. Same
        // defect, same hook, as production report 294 on the batch runner's own
        // refusal report.
        $alreadyScheduled = $this->armedRebuildTimestamp();
        $rawRebuildOffset = $this->optionStore->getOption('abj404_ngram_rebuild_offset', 'not set');
        $rebuildOffset = is_scalar($rawRebuildOffset) ? (string)$rawRebuildOffset : 'not set';
        $rawCacheInit = $this->optionStore->getOption('abj404_ngram_cache_initialized', 'not set');
        $cacheInitialized = is_scalar($rawCacheInit) ? (string)$rawCacheInit : 'not set';

        $errorMsg = sprintf(
            "Failed to schedule N-gram cache rebuild. Hook: %s, Schedule time: %d (current: %d), " .
            "Already scheduled: %s, WP-Cron disabled: %s, DB error: %s, " .
            "Rebuild offset: %s, Cache initialized: %s, Multisite: %s, Blog ID: %d",
            $hookName,
            $scheduleTime,
            $this->cronScheduler->now(),
            // Site-local, not date(), for the same reason the batch runner's
            // refusal report is: date() renders in the host process's default
            // timezone, so the same event reads differently on two hosts.
            $alreadyScheduled
                ? ABJ404_Solution_SiteLocalTimestamp::format('Y-m-d H:i:s T', (int)$alreadyScheduled)
                : 'no',
            $cronDisabled ? 'yes' : 'no',
            $dbError ?? 'none',
            $rebuildOffset,
            $cacheInitialized,
            is_multisite() ? 'yes' : 'no',
            get_current_blog_id()
        );

        // Pattern 7 (defense-in-depth): a concurrent infra-level DB
        // error (disk full, read-only, crashed table) may have
        // contributed to wp_schedule_single_event() failing: surface
        // the hosting cause as an admin notice while keeping the cron
        // failure ERROR level so the user must act on it.
        if ($dbError !== null) {
            $this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($dbError);
        }

        $this->logger->errorMessage($errorMsg);
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramCacheRebuildScheduler::class);
}
