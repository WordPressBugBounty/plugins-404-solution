<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Aggregate "redirects grouped by status" tallies with transient caching.
 *
 * Owns the SUM(CASE WHEN ...) aggregation queries that previously lived
 * inline in ViewReadService:
 *   - Active/manual/auto/regex/trash counts (admin redirects list badges)
 *   - Captured/ignored/later/trash counts (admin captures list badges)
 *   - High-impact captured count (logs-joined; gated by hits table presence)
 *
 * Extracted in the i805 ViewReadService decomposition. The cache TTLs and
 * key names are reused verbatim from ViewReadRuntimeState so existing
 * invalidation paths continue to delete the same keys.
 */
class ABJ404_Solution_StatusCountsRepository {

    const CACHE_KEY_REDIRECT_STATUS = ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_REDIRECT_STATUS;
    const CACHE_KEY_CAPTURED_STATUS = ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_CAPTURED_STATUS;
    const CACHE_KEY_REDIRECT_STATUS_LAST_KNOWN = ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_REDIRECT_STATUS_LAST_KNOWN;
    const CACHE_KEY_CAPTURED_STATUS_LAST_KNOWN = ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_CAPTURED_STATUS_LAST_KNOWN;
    const CACHE_KEY_HIGH_IMPACT_CAPTURED = ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_HIGH_IMPACT_CAPTURED;
    const CACHE_KEY_HIGH_IMPACT_CAPTURED_LAST_KNOWN = ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_HIGH_IMPACT_CAPTURED_LAST_KNOWN;
    const STATUS_CACHE_TTL = ABJ404_Solution_ViewReadRuntimeState::STATUS_CACHE_TTL;
    const STATUS_LAST_KNOWN_CACHE_TTL = ABJ404_Solution_ViewReadRuntimeState::STATUS_LAST_KNOWN_CACHE_TTL;

    // Upgrade-only: 4.4.2's refresh coordinator, still in memory during an update, passes these to its cron event as the
    // query budget in seconds. Nothing in this release reads them. Delete with 4.4.2 update support.
    const STATUS_QUERY_TIMEOUT_SECONDS = 20;
    const HIGH_IMPACT_QUERY_TIMEOUT_SECONDS = 60;

    /** @var callable(string,array<string,mixed>,callable):mixed|null */
    private static $operationTracer = null;

    /** @var ABJ404_Solution_DatabaseQueryInterface */
    private $dbCore;

    /** @var string See lastRecomputeFailure(). */
    private $lastRecomputeFailure = '';

    /** @var ABJ404_Solution_LogsRepository */
    private $logsRepo;

    /** @var ABJ404_Solution_ViewQueryBuilder */
    private $queryBuilder;

    /** @var ABJ404_Solution_TableReadinessGate */
    private $readiness;

    /**
     * @param ABJ404_Solution_DatabaseQueryInterface $dbCore
     * @param ABJ404_Solution_LogsRepository $logsRepo
     * @param ABJ404_Solution_ViewQueryBuilder $queryBuilder
     * @param ABJ404_Solution_TableReadinessGate $readiness
     */
    public function __construct(
        ABJ404_Solution_DatabaseQueryInterface $dbCore,
        ABJ404_Solution_LogsRepository $logsRepo,
        ABJ404_Solution_ViewQueryBuilder $queryBuilder,
        ABJ404_Solution_TableReadinessGate $readiness
    ) {
        $this->dbCore = $dbCore;
        $this->logsRepo = $logsRepo;
        $this->queryBuilder = $queryBuilder;
        $this->readiness = $readiness;
    }

    /** @param callable(string,array<string,mixed>,callable):mixed|null $tracer */
    public static function setOperationTracer($tracer): void {
        self::$operationTracer = $tracer;
    }

    /**
     * Why the most recent recompute*() returned false ('' after a success). The
     * bool flattens "table absent", "timed out" and "query error"; the caller
     * that logs (the refresh coordinator) knows the scope, this class the cause.
     */
    public function lastRecomputeFailure(): string {
        return $this->lastRecomputeFailure;
    }

    /** Record a failed recompute and return false, so each exit stays one line. */
    private function failRecompute(string $reason): bool {
        $this->lastRecomputeFailure = $reason;
        return false;
    }

    /** @param mixed $result A queryAndGetResults() result. */
    private function describeQueryFailure($result, int $timeoutSeconds): string {
        if (is_array($result) && !empty($result['timed_out'])) {
            return 'aggregate timed out (budget ' . $timeoutSeconds . 's)';
        }
        $error = (is_array($result) && isset($result['last_error']) && is_string($result['last_error']))
            ? $result['last_error'] : '';
        if ($error !== '') {
            return 'aggregate query error: ' . substr($error, 0, 300);
        }
        return 'aggregate query did not confirm success.';
    }

    /**
     * Read redirect counts without touching the database.
     *
     * @return array{counts: array<string, int>, needs_refresh: bool, incomplete: bool}
     */
    public function readRedirectStatusCountsCache(): array {
        return self::trace(
            'status_cache_read',
            array('scope' => 'redirects'),
            function (): array {
                return $this->readStatusCountsCache(
                    self::CACHE_KEY_REDIRECT_STATUS,
                    self::CACHE_KEY_REDIRECT_STATUS_LAST_KNOWN,
                    'redirect_current',
                    'redirect_last_known'
                );
            }
        );
    }

    /**
     * Recompute redirect counts. Called from the cron listener and from the
     * coordinator's shutdown backstop, which passes a smaller query budget.
     *
     * @param ABJ404_Solution_StatementTimeout|null $timeout The connected page fallback supplies its own policy.
     */
    public function recomputeRedirectStatusCounts(?ABJ404_Solution_StatementTimeout $timeout = null, ?float $deadline = null): bool {
        return $this->recomputeScope(
            ABJ404_Solution_StatusCountBuckets::SCOPE_REDIRECTS,
            array('timeout' => $timeout, 'deadline' => $deadline)
        );
    }

    /**
     * Read captured counts without touching the database.
     *
     * @return array{counts: array<string, int>, needs_refresh: bool, incomplete: bool}
     */
    public function readCapturedStatusCountsCache(): array {
        return self::trace(
            'status_cache_read',
            array('scope' => 'captured'),
            function (): array {
                return $this->readStatusCountsCache(
                    self::CACHE_KEY_CAPTURED_STATUS,
                    self::CACHE_KEY_CAPTURED_STATUS_LAST_KNOWN,
                    'captured_current',
                    'captured_last_known'
                );
            }
        );
    }

    /**
     * Recompute captured counts. Called from the cron listener and from the
     * coordinator's shutdown backstop, which passes a smaller query budget.
     *
     * @param ABJ404_Solution_StatementTimeout|null $timeout The connected page fallback supplies its own policy.
     */
    public function recomputeCapturedStatusCounts(?ABJ404_Solution_StatementTimeout $timeout = null, ?float $deadline = null): bool {
        return $this->recomputeScope(
            ABJ404_Solution_StatusCountBuckets::SCOPE_CAPTURED,
            array('timeout' => $timeout, 'deadline' => $deadline)
        );
    }

    /**
     * Run one scope's bucket aggregate and cache it.
     *
     * The redirect and captured scopes differ only in which statuses they
     * cover and what the per-status buckets are called, so both the SELECT
     * list and the result mapping are generated from
     * ABJ404_Solution_StatusCountBuckets. That is deliberate rather than
     * merely tidy: the incremental delta path applied at mutation time reads
     * the same definition, and a second hand-written copy of the bucket rules
     * here could disagree with it without any test noticing (the aggregate
     * would just quietly overwrite the delta on the next cron tick).
     *
     * @param string $scope One of the StatusCountBuckets SCOPE_* constants.
     * @param array{timeout:ABJ404_Solution_StatementTimeout|null,deadline:float|null} $policy
     */
    private function recomputeScope(
        string $scope,
        array $policy
    ): bool {
        if ($this->readiness->isKnownAbsent('{wp_abj404_redirects}')) {
            return $this->failRecompute('redirects table not present');
        }

        $windowed = $policy['timeout'] === null || $policy['deadline'] !== null;
        $query = $this->dbCore->doTableNameReplacements(self::buildScopeAggregateQuery($scope, $windowed));
        $budget = $policy['timeout'] ?? ABJ404_Solution_StatementTimeout::safetyNet();
        $result = $this->readAggregate($query, $policy['timeout'], $policy['deadline']);
        $hadError = !array_key_exists('query_succeeded', $result) || $result['query_succeeded'] !== true
            || !empty($result['last_error']) || !empty($result['timed_out']);
        if ($hadError) {
            return $this->failRecompute($this->describeQueryFailure($result, $budget->seconds()));
        }

        $rows = is_array($result['rows']) ? $result['rows'] : array();
        $counts = ABJ404_Solution_StatusCountBuckets::zeroCounts($scope);
        if (!empty($rows)) {
            $row = is_array($rows[0] ?? null) ? $rows[0] : array();
            foreach (array_keys($counts) as $bucket) {
                $counts[$bucket] = self::scalarToInt($row[$bucket] ?? 0);
            }
        }

        if ($scope === ABJ404_Solution_StatusCountBuckets::SCOPE_REDIRECTS) {
            set_transient(ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_REDIRECT_STATUS, $counts, self::STATUS_CACHE_TTL);
            set_transient(ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_REDIRECT_STATUS_LAST_KNOWN, $counts, self::STATUS_LAST_KNOWN_CACHE_TTL);
        } else {
            set_transient(ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_CAPTURED_STATUS, $counts, self::STATUS_CACHE_TTL);
            set_transient(ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_CAPTURED_STATUS_LAST_KNOWN, $counts, self::STATUS_LAST_KNOWN_CACHE_TTL);
        }
        $this->lastRecomputeFailure = '';
        return true;
    }

    /**
     * The SUM(CASE WHEN ...) aggregate for one scope. Every column is aliased
     * to its bucket name so the result maps straight onto the cached shape.
     *
     * @param string $scope One of the StatusCountBuckets SCOPE_* constants.
     */
    private static function buildScopeAggregateQuery(string $scope, bool $windowed): string {
        $statusBuckets = ABJ404_Solution_StatusCountBuckets::bucketsByStatus($scope);
        $statuses = implode(', ', array_map('intval', array_keys($statusBuckets)));
        $statusInScope = 'status IN (' . $statuses . ')';
        $withinScope = $windowed ? ' AND ' . $statusInScope : '';
        $selects = array(
            "SUM(CASE WHEN disabled = 0" . $withinScope . " THEN 1 ELSE 0 END) as `"
                . ABJ404_Solution_StatusCountBuckets::BUCKET_ALL . "`",
        );
        foreach ($statusBuckets as $status => $bucket) {
            $selects[] = "SUM(CASE WHEN disabled = 0 AND status = " . intval($status)
                . " THEN 1 ELSE 0 END) as `" . $bucket . "`";
        }
        $selects[] = "SUM(CASE WHEN disabled = 1" . $withinScope . " THEN 1 ELSE 0 END) as `"
            . ABJ404_Solution_StatusCountBuckets::BUCKET_TRASH . "`";

        $source = '{wp_abj404_redirects} WHERE ' . $statusInScope;
        if ($windowed) {
            // The cursor must see every row in the window, including other scopes.
            $selects[] = 'COUNT(*) AS window_rows';
            $selects[] = 'MAX(id) AS window_last_id';
            // allow-unbounded-select: the concatenated suffix binds the primary-key window LIMIT.
            $source = '(SELECT id, status, disabled FROM {wp_abj404_redirects} FORCE INDEX (PRIMARY)'
                . ' WHERE id > %d ORDER BY id LIMIT %d) abj404_status_window';
        }
        return "SELECT\n            " . implode(",\n            ", $selects) . "\n            FROM " . $source;
    }

    /**
     * @return array{counts: array<string, int>, needs_refresh: bool, incomplete: bool}
     */
    private function readStatusCountsCache(
        string $currentKey,
        string $lastKnownKey,
        string $currentFamily,
        string $lastKnownFamily
    ): array {
        $current = self::trace(
            'transient_read',
            array('family' => $currentFamily, 'expected' => 'array'),
            static fn() => get_transient($currentKey)
        );
        if (is_array($current)) {
            /** @var array<string, int> $current */
            return array('counts' => $current, 'needs_refresh' => false, 'incomplete' => false);
        }

        $lastKnown = self::trace(
            'transient_read',
            array('family' => $lastKnownFamily, 'expected' => 'array'),
            static fn() => get_transient($lastKnownKey)
        );
        if (is_array($lastKnown)) {
            /** @var array<string, int> $lastKnown */
            return array('counts' => $lastKnown, 'needs_refresh' => true, 'incomplete' => false);
        }

        return array('counts' => array(), 'needs_refresh' => true, 'incomplete' => true);
    }

    /**
     * Read the high-impact count without touching the database.
     *
     * @return array{count:?int,needs_refresh:bool}
     */
    public function readHighImpactCapturedCountCache(): array {
        return self::trace(
            'status_cache_read',
            array('scope' => 'high_impact'),
            static function (): array {
                $current = self::trace(
                    'transient_read',
                    array('family' => 'high_impact_current', 'expected' => 'numeric'),
                    static fn() => get_transient(self::CACHE_KEY_HIGH_IMPACT_CAPTURED)
                );
                $currentCount = ABJ404_Solution_ExactInteger::read($current, 0);
                if ($currentCount !== null) {
                    return array('count' => $currentCount, 'needs_refresh' => false);
                }

                $lastKnown = self::trace(
                    'transient_read',
                    array('family' => 'high_impact_last_known', 'expected' => 'numeric'),
                    static fn() => get_transient(self::CACHE_KEY_HIGH_IMPACT_CAPTURED_LAST_KNOWN)
                );
                $lastKnownCount = ABJ404_Solution_ExactInteger::read($lastKnown, 0);
                if ($lastKnownCount !== null) {
                    return array('count' => $lastKnownCount, 'needs_refresh' => true);
                }

                return array('count' => null, 'needs_refresh' => true);
            }
        );
    }

    /**
     * Recompute the high-impact count. Called from the cron listener and from
     * the coordinator's shutdown backstop, which passes a smaller query budget.
     *
     * @param ABJ404_Solution_StatementTimeout|null $timeout The connected page fallback supplies its own policy.
     */
    public function recomputeHighImpactCapturedCount(?ABJ404_Solution_StatementTimeout $timeout = null, ?float $deadline = null): bool {
        if ($this->readiness->isKnownAbsent('{wp_abj404_redirects}')) {
            return $this->failRecompute('redirects table not present');
        }
        if (!$this->logsRepo->logsHitsTableExists()) {
            $this->logsRepo->scheduleHitsTableRebuild();
            return $this->failRecompute('logs_hits table not present; rebuild scheduled');
        }

        $query = $this->queryBuilder->buildHighImpactCapturedCountQuery($timeout === null || $deadline !== null);

        $budget = $timeout ?? ABJ404_Solution_StatementTimeout::safetyNet();
        $result = $this->readAggregate($query, $timeout, $deadline);
        $timedOut = !empty($result['timed_out']);
        $hadError = !array_key_exists('query_succeeded', $result) || $result['query_succeeded'] !== true
            || !empty($result['last_error']) || $timedOut;
        $rows = is_array($result['rows']) ? $result['rows'] : array();
        $firstRow = (!empty($rows) && is_array($rows[0] ?? null)) ? $rows[0] : array();
        $count = self::scalarToInt($firstRow['cnt'] ?? 0);

        if ($timedOut) {
            $this->logsRepo->scheduleHitsTableRebuild();
            return $this->failRecompute($this->describeQueryFailure($result, $budget->seconds()) . '; rebuild scheduled');
        }

        if ($hadError) {
            return $this->failRecompute($this->describeQueryFailure($result, $budget->seconds()));
        }

        if ($count === 0 && $this->isHitsTableEmpty()) {
            $this->logsRepo->scheduleHitsTableRebuild();
            return $this->failRecompute('logs_hits table empty; rebuild scheduled');
        }

        set_transient(ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_HIGH_IMPACT_CAPTURED, $count, self::STATUS_CACHE_TTL);
        set_transient(ABJ404_Solution_ViewReadRuntimeState::CACHE_KEY_HIGH_IMPACT_CAPTURED_LAST_KNOWN, $count, self::STATUS_LAST_KNOWN_CACHE_TTL);

        $this->lastRecomputeFailure = '';
        return true;
    }

    /**
     * Probe the hits table for "is this rollup empty?" to distinguish a real
     * zero from a not-yet-rebuilt state.
     *
     * @return bool
     */
    private function isHitsTableEmpty(): bool {
        $check = "SELECT 1 FROM {wp_abj404_logs_hits} LIMIT 1";
        $check = $this->dbCore->doTableNameReplacements($check);
        $result = $this->dbCore->queryAndGetResults($check);
        if (!array_key_exists('query_succeeded', $result) || $result['query_succeeded'] !== true
                || !empty($result['last_error']) || !empty($result['timed_out'])) {
            return false;
        }
        $rows = is_array($result['rows'] ?? null) ? $result['rows'] : array();
        return empty($rows);
    }

    /** @return array<string,mixed> */
    private function readAggregate(string $sql, ?ABJ404_Solution_StatementTimeout $timeout, ?float $deadline): array {
        if ($timeout !== null && $deadline === null) {
            return $this->dbCore->queryAndGetResults($sql, array('timeout' => $timeout));
        }
        $reader = new ABJ404_Solution_StatusCountWindowReader($this->dbCore);
        return $reader->read($sql, $deadline);
    }

    /**
     * @param mixed $value
     * @return int
     */
    private static function scalarToInt($value): int {
        return is_scalar($value) ? intval($value) : 0;
    }

    /**
     * @template T
     * @param array<string,mixed> $fields
     * @param callable():T $work
     * @return T
     */
    private static function trace(string $operation, array $fields, callable $work) {
        if (self::$operationTracer === null) {
            return $work();
        }
        return (self::$operationTracer)($operation, $fields, $work);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_StatusCountsRepository::class);
}
