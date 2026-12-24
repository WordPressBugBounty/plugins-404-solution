<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/StatsRepositoryInterface.php';

/**
 * Explicit placeholder for legacy construction paths that do not exercise
 * stats behavior. Calling a stats method without injecting/registering the
 * real repository is a configuration error, not a DataAccess fallback.
 */
class ABJ404_Solution_UnavailableStatsRepository implements ABJ404_Solution_StatsRepositoryInterface {

    /** @var string */
    private $context;

    public function __construct(string $context = '') {
        $this->context = $context;
    }

    public static function resolve(string $context = ''): ABJ404_Solution_StatsRepositoryInterface {
        return new self($context);
    }

    /** @return never */
    private function unavailable() {
        throw new RuntimeException(
            'StatsRepositoryInterface is required'
            . \esc_html($this->context !== '' ? ' for ' . $this->context : '')
            . '; inject stats_repository instead of resolving stats through DataAccess.'
        );
    }

    public function getStatsCount($query, array $valueParams) { $this->unavailable(); }
    public function getPeriodicStatsSummary($sinceTimestamp) { $this->unavailable(); }
    public function getPeriodicStatsSummariesCached() { $this->unavailable(); }
    public function getStatsDashboardSnapshot($allowStale = true) { $this->unavailable(); }
    public function refreshStatsDashboardSnapshot($force = false) { $this->unavailable(); }
    public function getEarliestLogTimestamp() { $this->unavailable(); }
    public function getConfidenceBandCounts() { $this->unavailable(); }
    public function getTopCapturedForDigest(int $limit): array { $this->unavailable(); }
    public function buildTopCapturedForDigestQuery(int $limit): string { $this->unavailable(); }
    public function getDigestSummaryStats(): array { $this->unavailable(); }
    public function getCapturedCountForNotification(): int { $this->unavailable(); }
    public function getPostsNeedingContentKeywords(int $limit = 500): array { $this->unavailable(); }
    public function bulkUpdateContentKeywords(array $idToKeywords): void { $this->unavailable(); }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_UnavailableStatsRepository::class);
}
