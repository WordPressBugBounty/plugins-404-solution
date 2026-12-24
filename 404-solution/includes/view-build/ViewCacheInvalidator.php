<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Cache invalidation orchestration for admin view queries. Coordinates
 * status-count cache invalidation, view snapshot invalidation, and regex
 * cache clearing when redirects mutate.
 */
class ABJ404_Solution_ViewCacheInvalidator {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_RedirectsRepository */
    private $redirectsRepo;

    /** @var string */
    private $viewDoneFreshnessOptionName;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_RedirectsRepository $redirectsRepo
     * @param string $viewDoneFreshnessOptionName
     */
    public function __construct(
        ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_RedirectsRepository $redirectsRepo,
        string $viewDoneFreshnessOptionName
    ) {
        $this->dbCore = $dbCore;
        $this->redirectsRepo = $redirectsRepo;
        $this->viewDoneFreshnessOptionName = $viewDoneFreshnessOptionName;
    }

    /** @return void */
    public function setSqlBigSelects(): void {
        $ignoreErrorsOptions = array('log_errors' => false);
        $this->dbCore->queryAndGetResults("set session max_join_size = 18446744073709551615",
            $ignoreErrorsOptions);
        $this->dbCore->queryAndGetResults("set session sql_big_selects = 1", $ignoreErrorsOptions);
    }

    /**
     * Open/close the bulk-mutation window.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    public function runWithDeferredInvalidation(callable $work) {
        $prior = ABJ404_Solution_ViewReadRuntimeState::$bulkMutationInProgress;
        ABJ404_Solution_ViewReadRuntimeState::$bulkMutationInProgress = true;
        $failure = null;
        try {
            return $work();
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            ABJ404_Solution_ViewReadRuntimeState::$bulkMutationInProgress = $prior;
            // A partially successful import also changes the next table read.
            // Do not load new modules into a request using an older class map.
            if (class_exists('ABJ404_Solution_AdminTableFlight', false)) {
                try {
                    ABJ404_Solution_AdminTableFlight::flushDeferredMutation();
                } catch (Throwable $storageError) {
                    if ($failure === null) { throw $storageError; }
                    ABJ404_Solution_ServiceLocator::get('logging')->warnCaught('Could not invalidate table snapshots after a failed bulk mutation.', $storageError);
                }
            }
        }
    }

    /**
     * Invalidate cached status counts.
     * Call this when redirects are created, updated, or deleted.
     *
     * @return void
     */
    public function invalidateStatusCountsCache(): void {
        // Flight policy also invalidates response snapshots and defers bulk writes.
        ABJ404_Solution_RedirectMutationCompletion::complete(array(
            'table-flight-generation' => static function (): void { if (class_exists('ABJ404_Solution_AdminTableFlight')) { ABJ404_Solution_AdminTableFlight::invalidate(); } },
            'status-count-caches' => function (): void { $this->invalidateOrdinaryStatusCountsCache(); },
        ));
    }

    /** @return void */
    private function invalidateOrdinaryStatusCountsCache(): void {
        if (ABJ404_Solution_ViewReadRuntimeState::$bulkMutationInProgress) {
            return;
        }
        self::markTransientStale(array(
            'current' => ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_REDIRECT_STATUS,
            'kind' => 'array',
        ));
        self::markTransientStale(array(
            'current' => ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_CAPTURED_STATUS,
            'kind' => 'array',
        ));
        self::markTransientStale(array(
            'current' => ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_HIGH_IMPACT_CAPTURED,
            'kind' => 'count',
        ));
        $this->invalidateViewSnapshotCache();
    }

    /**
     * Debounced, captured-scoped status-count invalidation for the
     * high-frequency captured-insert path (report.md Finding 4).
     *
     * A captured 404 insert only changes the captured + high-impact counts; it
     * never changes the redirect (manual/auto/regex) counts, so this leaves the
     * REDIRECT status-count cache intact (the redirects tab stays warm through a
     * capture burst). It also collapses a burst into at most one invalidation per
     * cooldown window, so the SUM(CASE) captured-count aggregate is recomputed at
     * most once per window instead of cold on every admin load.
     *
     * It does NOT clear the view snapshot: the admin table read is live off
     * wp_abj404_redirects (Denorm Step 3b -- no snapshot result cache), so a new
     * captured row appears on the next read regardless. The detect-only poll
     * (Finding 3) reads the same live source, so staleness is still detected.
     *
     * Static + pure transient ops: holds no instance state, so the
     * frontend-capture hot path can call it without a fully-wired invalidator.
     *
     * @return void
     */
    public static function invalidateCapturedStatusCountsCacheDebounced(): void {
        if (ABJ404_Solution_ViewReadRuntimeState::$bulkMutationInProgress) {
            return;
        }
        if (!self::claimCapturedCountInvalidateCooldown()) {
            return;
        }
        self::invalidateCapturedStatusCountsCache();
    }

    /**
     * Single-flight claim on the captured-count invalidation cooldown.
     * Returns true only for the caller that wins the race.
     *
     * A plain get_transient()/set_transient() pair is check-then-act: under
     * a burst of near-simultaneous captured-URL inserts (bot-scanner flood
     * traffic across parallel PHP-FPM workers -- the exact profile this
     * debounce exists for), multiple requests can each read an empty
     * cooldown before any of them writes it, so the "collapse a burst to
     * one invalidation" guarantee silently fails under real concurrency.
     * Same TOCTOU shape as Ajax_Php::consumeRateLimit(), fixed the same way:
     * wp_cache_add() only succeeds in creating the key if it doesn't already
     * exist, so concurrent callers on a persistent object cache serialize on
     * that add. Sites without a persistent object cache keep the narrower
     * pre-existing transient race rather than gain a DB dependency in this
     * intentionally zero-dependency method (called from the frontend
     * capture hot path without a wired invalidator instance).
     */
    private static function claimCapturedCountInvalidateCooldown(): bool {
        $key = ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_CAPTURED_COUNT_INVALIDATE_COOLDOWN;
        $ttl = ABJ404_Solution_ViewReadRuntimeState::CAPTURED_COUNT_INVALIDATE_COOLDOWN_SECONDS;
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()
            && function_exists('wp_cache_add')) {
            return (bool)wp_cache_add($key, 1, 'abj404_view_cache_invalidate', $ttl);
        }
        if (get_transient($key)) {
            return false;
        }
        set_transient(ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_CAPTURED_COUNT_INVALIDATE_COOLDOWN, 1, $ttl);
        return true;
    }

    /**
     * Mark captured-scoped count caches stale without applying a debounce.
     */
    public static function invalidateCapturedStatusCountsCache(): void {
        if (ABJ404_Solution_ViewReadRuntimeState::$bulkMutationInProgress) {
            return;
        }
        self::markTransientStale(array(
            'current' => ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_CAPTURED_STATUS,
            'kind' => 'array',
        ));
        self::markTransientStale(array(
            'current' => ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_HIGH_IMPACT_CAPTURED,
            'kind' => 'count',
        ));
    }

    /**
     * Preserve a trustworthy current value before expiring its fresh cache key.
     *
     * @param array{current:string,kind:'array'|'count'} $cache
     */
    private static function markTransientStale(array $cache): void {
        $current = get_transient($cache['current']);
        $ttl = ABJ404_Solution_ViewReadRuntimeState::STATUS_LAST_KNOWN_CACHE_TTL;
        if ($cache['kind'] === 'count') {
            $count = ABJ404_Solution_ExactInteger::read($current, 0);
            if ($count !== null) {
                set_transient(ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_HIGH_IMPACT_CAPTURED_LAST_KNOWN, $count, $ttl);
            }
        } elseif (is_array($current) && $current !== array()) {
            if ($cache['current'] === ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_REDIRECT_STATUS) {
                set_transient(ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_REDIRECT_STATUS_LAST_KNOWN, $current, $ttl);
            } else {
                set_transient(ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_CAPTURED_STATUS_LAST_KNOWN, $current, $ttl);
            }
        }
        delete_transient($cache['current']);
    }

    /**
     * Expire the view snapshot: mark the built-at freshness marker stale so the
     * next admin read treats the derived view as out of date.
     *
     * The admin table reads live denormalized columns since 4.3.1. The
     * former snapshot table now holds scoped cache keys and census rows.
     * Daily maintenance owns their expiration and census retention.
     *
     * @return void
     */
    public function invalidateViewSnapshotCache(): void {
        if (function_exists('delete_option')) {
            delete_option($this->viewDoneFreshnessOptionName);
        }
    }

    /**
     * @return void
     */
    public function clearRegexRedirectsCache(): void {
        $this->redirectsRepo->clearRegexRedirectsCache();
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ViewCacheInvalidator::class);
}
