<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Public contract for stats aggregation, dashboard snapshots, and digest data.
 *
 * Extracted from DataAccess in Phase 4 of the DataAccess refactor. Callers that
 * need stats counts, periodic summaries, dashboard snapshots, digest data,
 * or content-keyword operations program against this interface.
 *
 * The placeholder implementation used by legacy construction paths lives in
 * {@see ABJ404_Solution_UnavailableStatsRepository}.
 */
interface ABJ404_Solution_StatsRepositoryInterface {

    // =========================================================================
    // Core stats queries
    // =========================================================================

    /**
     * @param string $query
     * @param array<int|string, mixed> $valueParams
     * @return int
     */
    public function getStatsCount($query, array $valueParams);

    /**
     * @throws RuntimeException Code 503 while the requested threshold has no publication.
     * @param int $sinceTimestamp
     * @return array{
     *   disp404:int,
     *   distinct404:int,
     *   visitors404:int,
     *   refer404:int,
     *   redirected:int,
     *   distinctredirected:int,
     *   distinctvisitors:int,
     *   distinctrefer:int
     * }
     */
    public function getPeriodicStatsSummary($sinceTimestamp);

    /**
     * @throws RuntimeException Code 503 before the first periodic publication.
     * @return array{
     *   today:array<string,int>,
     *   month:array<string,int>,
     *   year:array<string,int>,
     *   all:array<string,int>
     * }
     */
    public function getPeriodicStatsSummariesCached();

    // =========================================================================
    // Dashboard snapshot
    // =========================================================================

    /**
     * @param bool $allowStale
     * @return array{refreshed_at:int,hash:string,data:array<string, mixed>}
     */
    public function getStatsDashboardSnapshot($allowStale = true);

    /**
     * @param bool $force
     * @return array{refreshed_at:int,hash:string,data:array<string, mixed>}
     */
    public function refreshStatsDashboardSnapshot($force = false);

    // =========================================================================
    // Log timestamp
    // =========================================================================

    /** @return int */
    public function getEarliestLogTimestamp();

    // =========================================================================
    // Match-confidence distribution
    // =========================================================================

    /**
     * Redirect-row counts grouped into match-confidence bands for the stats
     * page. NULL score = manual; scored rows are high/medium/low per
     * {@see ABJ404_Solution_ScoreThresholds}.
     *
     * @return array{high:int,medium:int,low:int,manual:int,avg:float|null,total:int}|null
     *   Band counts plus rounded average score, or null on query failure.
     */
    public function getConfidenceBandCounts();

    // =========================================================================
    // Email digest
    // =========================================================================

    /**
     * @param int $limit
     * @return array<int, array<string, mixed>>
     */
    public function getTopCapturedForDigest(int $limit): array;

    /**
     * @param int $limit
     * @return string
     */
    public function buildTopCapturedForDigestQuery(int $limit): string;

    /**
     * @return array{total_captured: int, total_manual: int, total_auto: int}
     */
    public function getDigestSummaryStats(): array;

    /** @return int */
    public function getCapturedCountForNotification(): int;

    // =========================================================================
    // Content keywords (permalink cache)
    // =========================================================================

    /**
     * @param int $limit
     * @return array<int, object>
     */
    public function getPostsNeedingContentKeywords(int $limit = 500): array;

    /**
     * @param array<int, string> $idToKeywords
     * @return void
     */
    public function bulkUpdateContentKeywords(array $idToKeywords): void;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_StatsRepositoryInterface::class);
}
