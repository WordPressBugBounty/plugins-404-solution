<?php


if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/PermalinkCacheScheduleLock.php';
require_once __DIR__ . '/../services/ContentKeywordBackfill.php';

/* Functions in this class should only be for plugging into WordPress listeners (filters, actions, etc).  */

class ABJ_404_Solution_PermalinkCache {

    /** The name of the hook to use in WordPress. */
    const UPDATE_PERMALINK_CACHE_HOOK = 'abj404_updatePermalinkCacheAction';

    /** The maximum number of times in a row to run the hook. */
    const MAX_EXECUTIONS = 15;
    private const UPDATE_LOCK = 'permalink_cache_update';
    private ?ABJ_404_Solution_QueuedCronEventAdminContinuation $adminContinuation = null;

    /** @var self|null */
    private static $instance = null;

    /** @var ABJ_404_Solution_ContentRepository */
    private $contentRepository;

    /** @var mixed */
    private $statsRepository;

    /** @var ABJ_404_Solution_Logging */
    private $logger;

    /** @var ABJ_404_Solution_NGramFilter|null */
    private $ngramFilter;

    /** @var ABJ_404_Solution_OldPermalinkStructureStore */
    private $oldPermalinkStructureStore;

    /**
     * Constructor with dependency injection.
     *
     * @param ABJ_404_Solution_ContentRepository|null $contentRepository Content repository
     * @param ABJ_404_Solution_Logging|null $logging Logging service
     * @param ABJ_404_Solution_StatsRepository|null $statsRepository Stats repository
     * @param ABJ_404_Solution_NGramFilter|null $ngramFilter NGram filter (null = resolved lazily via ABJ_404_Solution_ServiceLocator::get)
     * @param ABJ_404_Solution_OldPermalinkStructureStore|null $oldPermalinkStructureStore Previous structure store
     */
    public function __construct(
        $contentRepository = null,
        $logging = null,
        $statsRepository = null,
        $ngramFilter = null,
        $oldPermalinkStructureStore = null
    ) {
        // Use injected dependencies or fall back to getInstance() for backward compatibility
        $this->contentRepository = $contentRepository !== null ? $contentRepository : ABJ_404_Solution_ServiceLocator::get('content_repository');
        $this->logger = $logging !== null ? $logging : ABJ_404_Solution_ServiceLocator::get('logging');
        $this->statsRepository = $statsRepository !== null ? $statsRepository :
            (is_object($contentRepository) && method_exists($contentRepository, 'getPostsNeedingContentKeywords')
                ? $contentRepository
                : call_user_func(array('ABJ_404_Solution_StatsRepositoryResolver', 'resolve'), __CLASS__));
        $this->ngramFilter = $ngramFilter;
        $this->oldPermalinkStructureStore = $oldPermalinkStructureStore !== null
            ? $oldPermalinkStructureStore
            : new ABJ_404_Solution_OldPermalinkStructureStore();
    }

    /** @return self */
    public static function getInstance(): self {
    	if (self::$instance == null) {
    		self::$instance = new ABJ_404_Solution_PermalinkCache();
    	}

    	return self::$instance;
    }

    /**
     * Install a singleton instance directly. The canonical seam for tests
     * that need to swap in a test double, and for callers that have
     * already constructed a fully configured instance. Pass `null` to
     * clear the cached singleton.
     *
     * @param self|null $instance
     * @return void
     */
    public static function setInstance($instance) {
        self::$instance = $instance;
    }

    /** Register cache invalidation through the entry that predates 4.3.2. */
    public static function init(): void {
        add_action('update_option_permalink_structure', static function ($oldStructure, $newStructure): void {
            ABJ_404_Solution_ServiceLocator::get('permalink_cache')->permalinkStructureChanged('permalink_structure', $oldStructure, $newStructure);
        }, 10, 2);
    }
    

    /** If the permalink structure changes then truncate the cache table and update some values.
     * @global type $abj404logging
     * @param string $var1
     * @param mixed $oldStructure
     * @param mixed|null $newStructure
     */
    /**
     * @param string $var1
     * @param mixed $oldStructure
     * @param mixed|null $newStructure
     * @return void
     */
    function permalinkStructureChanged($var1, $oldStructure, $newStructure = null): void {
        if ($var1 != 'permalink_structure') {
            return;
        }

        $previousStructure = $newStructure === null ? '' : (is_scalar($oldStructure) ? (string)$oldStructure : '');
        $currentStructure = $newStructure === null
            ? (is_scalar($oldStructure) ? (string)$oldStructure : '')
            : (is_scalar($newStructure) ? (string)$newStructure : '');
        if ($previousStructure !== '' && $previousStructure !== $currentStructure) {
            $this->oldPermalinkStructureStore->recordPreviousStructure($previousStructure);
        }
        
        // we need to truncate the permlink cache since the structure changed
        
        $this->logger->debugMessage(__CLASS__ . "/" . __FUNCTION__ . 
                ": Truncating and updating permalink cache because the permalink structure changed to " . 
                $currentStructure);
        
        $this->contentRepository->truncatePermalinkCacheTable();

        // let's take this opportunity to update some of the values in the cache table.
        $this->updatePermalinkCache(1);
    }
    
    /**
     * Rebuild the permalink cache, bounded by a wall-clock budget.
     *
     * `$maxExecutionTime` is a real budget, not a hint. Callers on user-facing
     * paths (post save/delete listeners, the settings-save handler, the
     * permalink-structure change hook) pass a small one precisely because they
     * are running inside somebody's request; the cron listener passes
     * `max_execution_time - 5`. Before this was honoured, every one of those
     * callers ran an unbounded full-corpus pass -- on a site with thousands of
     * posts, that is seconds to minutes of PHP-side keyword extraction inside a
     * foreground request.
     *
     * What the budget can and cannot bound:
     *   - The cache INSERT..SELECT is a single SQL statement. It cannot be split
     *     mid-flight, so it always runs once; its cost is the database's, not PHP's.
     *   - The parent-page pass is cut into key-range statements run through the
     *     shared write pacer under its own database-seconds budget. A pass that
     *     spends it leaves the rest for the next run, and the run then reports
     *     itself incomplete so the chain re-arms.
     *   - The content-keyword population is a PHP loop over post bodies. That is
     *     the interruptible part, so it is what the deadline gates: batches run
     *     only while budget remains, and never at all once it is already spent.
     *
     * When the budget runs out with keyword work or parent pages still pending, the run
     * re-arms itself via scheduleToRunAgain() so a large corpus converges
     * across successive cron ticks instead of being silently truncated at one
     * batch forever. `$executionCount` caps that chain at MAX_EXECUTIONS.
     *
     * @param int $maxExecutionTime Wall-clock budget in seconds (minimum 1).
     * @param int $executionCount 1-based position in a rescheduled chain.
     * @return int Rows inserted into the permalink cache by this pass.
     * @throws Exception
     */
    function updatePermalinkCache($maxExecutionTime, $executionCount = 1) {
        $budgetSeconds = ABJ_404_Solution_ExactInteger::readOr($maxExecutionTime, 1, 1);
        $executionCount = ABJ_404_Solution_ExactInteger::readOr($executionCount, 1, 1);
        $deadline = ABJ_404_Solution_ServiceLocator::clock()->nowFloat() + $budgetSeconds;
        $sync = ABJ_404_Solution_ServiceLocator::get('sync_utils');
        $lock = $sync->synchronizerAcquireLockTry(self::UPDATE_LOCK);
        if (empty($lock)) {
            $this->scheduleToRunAgain($executionCount);
            return 0;
        }
        try {
            $outcome = $this->runRebuildSlice($deadline, false);
            if (!$outcome['complete'] && $executionCount < self::MAX_EXECUTIONS) {
                $this->scheduleToRunAgain($executionCount + 1);
            }
            return $outcome['inserted'];
        } finally {
            $sync->synchronizerReleaseLock($lock, self::UPDATE_LOCK);
        }
    }

    /** Admit the exact cursor-bearing event; the shared consumer owns refusal cooldowns. */
    public function armAdminContinuation(): bool {
        if ($this->adminContinuation !== null || !ABJ_404_Solution_RequestKind::isAdminPageRender()
            || !ABJ_404_Solution_PluginAdminAuthorization::currentUserCanAccessPluginAdmin()) { return false; }
        $cron = ABJ_404_Solution_ServiceLocator::cronScheduler();
        $cron->refreshStoredEventReads();
        $event = (new ABJ_404_Solution_ScheduledEventInspector())->nextEventWithArgs(self::UPDATE_PERMALINK_CACHE_HOOK);
        if ($event === null || $event['timestamp'] > $cron->now()) { return false; }
        $args = $event['args'];
        if (count($args) < 1 || count($args) > 2
            || ABJ_404_Solution_ExactInteger::read($args[0], 1) === null
            || (isset($args[1]) && ABJ_404_Solution_ExactInteger::read($args[1], 1) === null)) { return false; }
        $this->adminContinuation = new ABJ_404_Solution_QueuedCronEventAdminContinuation([
            'hook' => self::UPDATE_PERMALINK_CACHE_HOOK, 'args' => $args,
            'lockKey' => self::UPDATE_LOCK, 'label' => 'permalink cache',
            'sync' => ABJ_404_Solution_ServiceLocator::get('sync_utils'), 'clock' => ABJ_404_Solution_ServiceLocator::clock(), 'cron' => $cron, 'logger' => $this->logger,
            'pending' => static fn(): bool => true,
            'slice' => fn(float $deadline): array => $this->runRebuildSlice($deadline),
        ]);
        return $this->adminContinuation->arm();
    }

    /** Advance the existing rebuild under the same lock used by cron.
     * @return array{complete:bool,progressed:bool,inserted:int,failure?:string}
     */
    public function runMaintenanceSlice(float $deadline): array {
        if (!is_object($this->statsRepository)
            || !method_exists($this->statsRepository, 'lastKeywordOperationSucceeded')) {
            return ['complete' => false, 'progressed' => false, 'inserted' => 0];
        }
        $sync = ABJ_404_Solution_ServiceLocator::get('sync_utils');
        $owner = $sync->synchronizerAcquireLockTry(self::UPDATE_LOCK);
        if (empty($owner)) { return ['complete' => false, 'progressed' => false, 'inserted' => 0]; }
        try {
            return $this->runRebuildSlice($deadline);
        } finally {
            $sync->synchronizerReleaseLock($owner, self::UPDATE_LOCK);
        }
    }

    /**
     * One rebuild under UPDATE_LOCK, without scheduling or consuming its event.
     * @return array{complete:bool,progressed:bool,inserted:int,failure?:string}
     */
    private function runRebuildSlice(float $deadline, bool $observeProgress = true): array {
    	// check to see if we need to upgrade the database.
        // we must pass "true" here to avoid an infinite loop when updating the database.
        ABJ_404_Solution_ServiceLocator::get('options_repository')->getOptions(true);

        // insert the new rows.
        $results = $this->contentRepository->updatePermalinkCache();
        $rowsInserted = (is_array($results) && isset($results['rows_affected']) && is_int($results['rows_affected'])) ? $results['rows_affected'] : 0;
        if (!$this->cacheMutationSucceeded($results)) {
            return ['complete' => false, 'progressed' => false, 'inserted' => 0, 'failure' => 'Permalink cache insert failed'];
        }

        // Invalidate coverage ratio if rows were inserted (new permalinks may lack N-grams)
        if ($rowsInserted > 0) {
            $ngramFilter = $this->ngramFilter !== null ? $this->ngramFilter : ABJ_404_Solution_ServiceLocator::get('ngram_filter');
            $ngramFilter->invalidateCoverageCaches();
        }

        // now we have to update the the pages that have parents to include the parent
        // part of the URL.
        // wherever the post_parent != 0, prepend the parent ID URL onto the current URL
        // and update the post_parent to be the parent ID of the parent.
        $parents = $this->contentRepository->updatePermalinkCacheParentPages();
        if (!$this->cacheMutationSucceeded($parents)) {
            return ['complete' => false, 'progressed' => $rowsInserted > 0, 'inserted' => $rowsInserted, 'failure' => 'Permalink parent update failed'];
        }

        $parentPass = self::parentPassOutcome($parents);

        // Only the stalled-cron consumer needs a live progress witness. Foreground
        // rebuilds retain the single one-row probe when their budget is exhausted.
        $beforeId = $observeProgress
            ? ABJ_404_Solution_ContentKeywordBackfill::firstPendingKeywordId($this->statsRepository) : null;
        if ($observeProgress && !ABJ_404_Solution_ContentKeywordBackfill::operationSucceeded($this->statsRepository)) {
            return ['complete' => false, 'progressed' => false, 'inserted' => $rowsInserted, 'failure' => 'Permalink keyword read or update failed'];
        }
        $keywordWorkRemains = ABJ_404_Solution_ContentKeywordBackfill::populateWithinBudget(
            $this->statsRepository, $deadline, [$this, 'populateContentKeywords']
        );
        if ($keywordWorkRemains === null) {
            return ['complete' => false, 'progressed' => false, 'inserted' => $rowsInserted, 'failure' => 'Permalink keyword read or update failed'];
        }
        $afterId = $observeProgress
            ? ABJ_404_Solution_ContentKeywordBackfill::firstPendingKeywordId($this->statsRepository) : null;
        if ($observeProgress && !ABJ_404_Solution_ContentKeywordBackfill::operationSucceeded($this->statsRepository)) {
            return ['complete' => false, 'progressed' => false, 'inserted' => $rowsInserted, 'failure' => 'Permalink keyword read or update failed'];
        }

        $this->checkPermalinkCacheStaleness();

        return ['complete' => !$keywordWorkRemains && !$parentPass['pending'], 'progressed' => $rowsInserted > 0
            || $parentPass['moved'] || $beforeId !== $afterId, 'inserted' => $rowsInserted];
    }

    /**
     * What a parent-page pass means for the rebuild: a pass that stopped on its budget left pages to move, so the
     * rebuild is not complete, and the pages it did move are progress.
     *
     * @param mixed $parents The pass's receipt (ABJ_404_Solution_PermalinkCacheRepository::updatePermalinkCacheParentPages).
     * @return array{pending: bool, moved: bool}
     */
    private static function parentPassOutcome($parents): array {
        if (!is_array($parents)) {
            return ['pending' => false, 'moved' => false];
        }
        $moved = ABJ_404_Solution_ExactInteger::read($parents['rows_affected'] ?? null, 0);
        return ['pending' => ($parents['complete'] ?? true) === false, 'moved' => $moved !== null && $moved > 0];
    }

    const MAX_KEYWORD_BATCHES_PER_RUN = ABJ_404_Solution_ContentKeywordBackfill::MAX_KEYWORD_BATCHES_PER_RUN;

    /** @return void */
    private function checkPermalinkCacheStaleness(): void {
        $cacheCount = $this->contentRepository->getPermalinkCacheCount();
        if ($cacheCount > 0) {
            return;
        }
        $postCount = function_exists('wp_count_posts') ? (int) (wp_count_posts('post')->publish ?? 0) : 0;
        $pageCount = function_exists('wp_count_posts') ? (int) (wp_count_posts('page')->publish ?? 0) : 0;
        if ($postCount + $pageCount === 0 || !function_exists('set_transient')) {
            return;
        }
        ABJ_404_Solution_DeferredTranslation::whenReady(static function (): void {
            // allow-cache-empty: notice payload is constructed locally and intentionally persisted as-is.
            set_transient('abj404_plugin_db_notice', array(
                'type'      => 'stale_permalink_cache',
                'message'   => __('Permalink cache appears empty after rebuild - suggestions may be degraded. Try rebuilding again or check available disk space.', '404-solution'),
                'guidance'  => __('The permalink cache appears to be empty. Try rebuilding it from the Tools tab, or check that your site has enough disk space.', '404-solution'),
                'timestamp' => ABJ_404_Solution_ServiceLocator::clock()->now(),
            ), 86400);
        });
    }

    /**
     * Arm the next link of the deferred permalink-cache chain, unless the chain
     * is already armed.
     *
     * The guard is the whole point of the method now. WordPress identifies a
     * single event by hook AND arguments (md5(serialize($args))), and this
     * chain's links carry `[$maxExecutionTime, $executionCount]` -- both of
     * which move. So a link the previous cron tick queued as `[25, 7]` is NOT a
     * duplicate of the `[55, 2]` a frontend 404 asks for, and without the probe
     * WordPress dutifully queued a second pass beside the first. That is
     * production report 295 (tv503.com, 7,568 posts + 81 pages): three `cron`
     * option writes in two seconds, one per scanner 404, every one asking for
     * `[55, 2]` because a foreground call always passes execution count 1. The
     * chain was restarted from the front end rather than advanced, so
     * MAX_EXECUTIONS never bounded anything, and the next cron spawn re-ran
     * batches that were already queued to run.
     *
     * Asking the store rather than a known args tuple is deliberate: the budget
     * is recomputed from ini_get() in whatever request arms the link, and a
     * WP-Cron request routinely reports a different max_execution_time than a
     * front-end one, so there is no tuple to probe for.
     *
     * Safe against wedging the chain, in both directions. WordPress removes a
     * single event from the store BEFORE invoking its callback, so a pass
     * re-arming its own successor sees nothing queued and advances normally;
     * and if two links are somehow already queued, the first to run declines to
     * add a third while the second is still there, which collapses the
     * duplicates a pre-fix site accumulated instead of preserving them.
     * The hook probe and WordPress's cron-option write are not atomic by
     * themselves, so one expiring options-row claim encloses both. Otherwise
     * two requests can inspect the same empty store and both add links whose
     * different arguments bypass WordPress's exact-event de-duplication.
     *
     * @param int $executionCount
     * @return void
     */
    function scheduleToRunAgain(int $executionCount): void {
        $scheduleLock = new ABJ_404_Solution_PermalinkCacheScheduleLock();
        $lockValue = $scheduleLock->acquire();
        if ($lockValue === null) {
            $this->logger->debugMessage(__CLASS__ . "/" . __FUNCTION__ .
                ": another request is deciding whether to queue a permalink cache pass.");
            return;
        }

        $scheduler = ABJ_404_Solution_ServiceLocator::cronScheduler();
        try {
            $scheduler->refreshStoredEventReads();
            if ($scheduler->hasAnyScheduledEvent(self::UPDATE_PERMALINK_CACHE_HOOK)) {
                $this->logger->debugMessage(__CLASS__ . "/" . __FUNCTION__ .
                    ": a permalink cache pass is already queued; not queueing another.");
                return;
            }

            $maxExecutionTime = (int)ini_get('max_execution_time') - 5;
            $maxExecutionTime = max($maxExecutionTime, 25);

            $scheduler->scheduleSingleAt(
                ABJ_404_Solution_PermalinkCache::UPDATE_PERMALINK_CACHE_HOOK,
                1,
                array($maxExecutionTime, $executionCount)
            );
        } finally {
            $scheduleLock->release($lockValue);
        }
    }

    /** Maximum unique keywords to store per post. */
    const MAX_CONTENT_KEYWORDS = ABJ_404_Solution_ContentKeywordExtractor::MAX_CONTENT_KEYWORDS;

    /** Minimum word length to keep during keyword extraction. */
    const MIN_KEYWORD_LENGTH = ABJ_404_Solution_ContentKeywordExtractor::MIN_KEYWORD_LENGTH;

    /** @return int Number of permalink-cache rows updated. */
    function populateContentKeywords(int $batchSize = 500): int {
        return ABJ_404_Solution_ContentKeywordBackfill::populate($this->statsRepository, $batchSize);
    }

    /** @param mixed $result Whether the cache write reported a usable mutation receipt. */
    private function cacheMutationSucceeded($result): bool {
        return is_array($result) && empty($result['last_error']) && empty($result['timed_out'])
            && ($result['query_succeeded'] ?? null) === true;
    }

    /** Preserve the existing public text API; extraction is independent of cache work. */
    public static function extractContentKeywords(string $htmlContent): string {
        return ABJ_404_Solution_ContentKeywordExtractor::extract($htmlContent);
    }

}
