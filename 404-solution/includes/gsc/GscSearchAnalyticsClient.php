<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/GscConfig.php';
require_once __DIR__ . '/GscFetchLock.php';
require_once __DIR__ . '/GscFetchProgress.php';

/**
 * Owns Google Search Console Search Analytics requests, cache writes, fetch
 * locks, and background refresh scheduling.
 */
class ABJ404_Solution_GscSearchAnalyticsClient {

    /**
     * Recency window scanned by the GSC URL probe (rows from logsv2).
     * Made explicit at the call site so the cap is visible here, not buried in SQL.
     */
    const GSC_URL_PROBE_RECENT_LOG_WINDOW = 5000;

    /** Max distinct URLs the GSC URL probe pulls per fetch. */
    const GSC_URL_PROBE_DISTINCT_URL_CAP = 500;

    /** At most 600 query starts per minute in a fetch. Google allows 1,200 per property and per user. */
    private const QUERY_INTERVAL_SECONDS = 0.1;

    /** How long after a failed query the fetch asks again. */
    private const FAILED_QUERY_RETRY_SECONDS = 3600;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_GscOAuthTokenStore */
    private $oauthStore;

    /** @var ABJ404_Solution_GscFetchLock */
    private $fetchLock;

    /** @param ABJ404_Solution_Logging $logger */
    public function __construct($logger, ABJ404_Solution_GscOAuthTokenStore $oauthStore) {
        $this->logger = $logger;
        $this->oauthStore = $oauthStore;
        $this->fetchLock = new ABJ404_Solution_GscFetchLock($logger);
    }

    /**
     * Fetch search analytics data for a list of URLs.
     *
     * @param string[] $urls Relative or absolute URLs to query.
     * @param int $days Number of days to look back.
     * @return array<int, array<string, mixed>>
     */
    public function getSearchAnalyticsForUrls(array $urls, int $days = 90): array {
        if (!$this->oauthStore->isAuthorized() || empty($urls)) {
            return array();
        }

        $cached = get_transient(ABJ404_Solution_GscConfig::TRANSIENT_KEY);
        $cachedRows = $this->normalizeRows($cached);
        if ($cachedRows !== false) {
            return $cachedRows;
        }

        $fetchResult = $this->doFetchFromApi($urls, $days);
        $allRows = $fetchResult['rows'];
        if (!$fetchResult['completed']) {
            return $allRows;
        }
        // allow-cache-empty: empty GSC result sets are valid recent fetches and drive the explicit no-data UI state.
        set_transient(ABJ404_Solution_GscConfig::TRANSIENT_KEY, $allRows, ABJ404_Solution_GscConfig::TRANSIENT_TTL);
        update_option(ABJ404_Solution_GscConfig::LAST_FETCH_OPTION_KEY, ABJ404_Solution_ServiceLocator::clock()->now(), false);
        return $allRows;
    }

    /**
     * Fetch GSC data and cache it. Called by cron and background refresh.
     *
     * @return void
     */
    public function fetchAndCacheGscData(): void {
        $this->runFetchSlice(null);
    }

    /** @return array{complete:bool,progressed:bool} The shared renewable lease owns each slice. */
    public function runFetchSlice(?float $deadline): array {
        if (!$this->oauthStore->isAuthorized()) {
            // Nothing left for this run without a grant. A paused sign-in
            // service also uses the run up: an unfinished one would be asked
            // again within the hour, and the pause asks for the daily cadence.
            if ($this->oauthStore->getUnansweredRenewalError() === '' || $this->oauthStore->isRenewalPaused()) {
                return ['complete' => true, 'progressed' => true];
            }
            // The grant still stands, so the fetch is still owed.
            $this->scheduleFailedQueryRetry();
            return ['complete' => false, 'progressed' => false];
        }

        if (!$this->fetchLock->claim()) {
            return ['complete' => false, 'progressed' => false];
        }

        try {
            $beforeOffset = ABJ404_Solution_GscFetchProgress::savedOffset();
            $urls = $this->getUrlsToQuery();
            $fetchResult = $this->doFetchFromApi($urls, 90, $deadline, true);
            if (!$fetchResult['completed']) {
                return ['complete' => false, 'progressed' => ABJ404_Solution_GscFetchProgress::savedOffset() > $beforeOffset];
            }
            $allRows = $fetchResult['rows'];
            // Empty GSC results remain a valid completed no-data cache.
            if (!ABJ404_Solution_TransientStore::store(ABJ404_Solution_GscConfig::TRANSIENT_KEY, $allRows, ABJ404_Solution_GscConfig::TRANSIENT_TTL)) {
                $this->logger->warn('GSC completed data cache could not be persisted; keeping the fetch queued.');
                return ['complete' => false, 'progressed' => false];
            }
            update_option(ABJ404_Solution_GscConfig::LAST_FETCH_OPTION_KEY, ABJ404_Solution_ServiceLocator::clock()->now(), false);
            ABJ404_Solution_GscFetchProgress::discard();
            return ['complete' => true, 'progressed' => true];
        } finally {
            $this->fetchLock->release();
        }
    }

    /** Upgrade-only: a 4.4.x admin view calls this after an update swapped the files. The next request recovers the queued event. */
    public function armAdminContinuations(): void {
    }

    /**
     * Get the list of 404 URLs to query from the logs table.
     *
     * @return string[]
     */
    protected function getUrlsToQuery(): array {
        $logsRepo = ABJ404_Solution_ServiceLocator::get('logs_repository');
        return $logsRepo->getDistinctLoggedUrls(
            self::GSC_URL_PROBE_RECENT_LOG_WINDOW,
            self::GSC_URL_PROBE_DISTINCT_URL_CAP
        );
    }

    /**
     * Return cached GSC data, or false if the cache is empty.
     *
     * @return array<int, array<string, mixed>>|false
     */
    public function getCachedData() {
        $cached = get_transient(ABJ404_Solution_GscConfig::TRANSIENT_KEY);
        return $this->normalizeRows($cached);
    }

    /**
     * Whether a background refresh should be triggered.
     *
     * @return bool
     */
    public function isRefreshNeeded(): bool {
        // An immediate fetch would only repeat an unanswered renewal; the
        // daily run stays queued.
        if ($this->oauthStore->getUnansweredRenewalError() !== '') {
            return false;
        }
        $lastFetch = ABJ404_Solution_OptionShapeRead::scalar(ABJ404_Solution_GscConfig::LAST_FETCH_OPTION_KEY, 0);
        $lastFetchTime = ABJ404_Solution_ExactInteger::readOr($lastFetch, 0, 0);
        return (ABJ404_Solution_ServiceLocator::clock()->now() - $lastFetchTime) > ABJ404_Solution_GscConfig::STALE_THRESHOLD;
    }

    /**
     * Schedule an immediate single-event background refresh via WP-Cron.
     *
     * @return void
     */
    public function scheduleBackgroundRefresh(): void {
        $this->fetchLock->initializeAtomicLockMigrationState();
        if ($this->fetchLock->isHeld()) {
            return;
        }
        ABJ404_Solution_ServiceLocator::cronScheduler()->scheduleSingleIfMissing(
            ABJ404_Solution_GscConfig::BACKGROUND_REFRESH_HOOK
        );
    }

    /**
     * Fetch top 404 URLs that also have GSC search traffic.
     *
     * @param string[] $capturedUrls Array of captured 404 URL strings.
     * @param int $days Number of days for GSC data.
     * @return array<int, array<string, mixed>>
     */
    public function getTrafficDataForCaptured404s(array $capturedUrls, int $days = 90): array {
        if (empty($capturedUrls)) {
            return array();
        }
        $data = $this->getSearchAnalyticsForUrls($capturedUrls, $days);
        return array_values(array_filter($data, function ($row) {
            return ABJ404_Solution_ExactInteger::readOr($row['clicks'] ?? null, 0, 0) > 0;
        }));
    }

    /**
     * Query the GSC Search Analytics API for each URL individually.
     *
     * @param string[] $urls Relative or absolute URLs to query.
     * @param int $days Number of days to look back.
     * @return array{rows: array<int, array<string, mixed>>, completed: bool}
     */
    private function doFetchFromApi(array $urls, int $days = 90, ?float $deadline = null, bool $resumeProgress = false): array {
        $s = $this->oauthStore->getSettings();
        $token = ABJ404_Solution_OptionShapeRead::arrayValue(ABJ404_Solution_GscConfig::TOKEN_OPTION_KEY, false);
        $accessToken = $this->tokenAccessToken($token);
        if ($accessToken === '') {
            return array('rows' => array(), 'completed' => true);
        }

        $siteUrl = $s['site_url'];
        $clock = ABJ404_Solution_ServiceLocator::clock();
        $now = $clock->now();
        $endDayIndex = intdiv($now, 86400);
        $startDayIndex = $endDayIndex - $days;
        $endDate = gmdate('Y-m-d', $endDayIndex * 86400);
        $startDate = gmdate('Y-m-d', $startDayIndex * 86400);

        // Property IDs: https://developers.google.com/webmaster-tools/v1/searchanalytics/query.
        // allow-url-key: Preserve exact GSC property IDs (including sc-domain:) and days in the resume scope.
        $scope = hash('sha256', $siteUrl . ':' . $days);
        $progress = $resumeProgress ? ABJ404_Solution_GscFetchProgress::resume($scope) : null;
        $progress = $progress ?? ABJ404_Solution_GscFetchProgress::begin($scope, $urls, $startDate, $endDate, $now);

        $query = array('site_url' => $siteUrl, 'access_token' => $accessToken,
            'start_date' => $progress->startDate(), 'end_date' => $progress->endDate());
        $nextQueryAt = 0.0;
        while (($url = $progress->nextUrl()) !== null) {
            $wait = $nextQueryAt - $clock->nowFloat();
            if ($wait > 0 && ($deadline === null || $nextQueryAt < $deadline)) {
                usleep((int)ceil($wait * 1000000));
            }
            if ($deadline !== null && max($nextQueryAt, $clock->nowFloat()) >= $deadline) {
                $this->saveFetchProgress($progress);
                return ['rows' => $progress->rows(), 'completed' => false];
            }
            if (!$this->fetchLock->renewIfDue()) {
                return array('rows' => $progress->rows(), 'completed' => false);
            }
            $nextQueryAt = $clock->nowFloat() + self::QUERY_INTERVAL_SECONDS;
            $answer = $this->queryPageTraffic($query, $url);
            if ($answer['outcome'] === 'refused') {
                return ['rows' => [], 'completed' => false];
            }
            if ($answer['outcome'] === 'answered') {
                $progress->recordAnswer($answer['rows']);
                continue;
            }
            // A direct fetch has no later run to resume in: its failure just leaves it incomplete.
            if (!$resumeProgress) {
                return ['rows' => $progress->rows(), 'completed' => false];
            }
            if (!$progress->recordFailure()) {
                $this->saveFetchProgress($progress);
                $this->scheduleFailedQueryRetry();
                return ['rows' => $progress->rows(), 'completed' => false];
            }
            $this->logger->warn('GSC query for one URL kept failing; this fetch continues without it.');
        }

        if ($progress->nothingAnswered()) {
            // Publishing now would read as "no search traffic". Start over later.
            ABJ404_Solution_GscFetchProgress::discard();
            $this->scheduleFailedQueryRetry();
            return ['rows' => [], 'completed' => false];
        }

        $allRows = $progress->rows();
        usort($allRows, function ($a, $b) {
            return $b['clicks'] - $a['clicks'];
        });

        return array('rows' => $allRows, 'completed' => true);
    }

    private function saveFetchProgress(ABJ404_Solution_GscFetchProgress $progress): void {
        if (!$progress->save(ABJ404_Solution_ServiceLocator::clock()->now())) {
            $this->logger->warn('GSC fetch progress could not be persisted; keeping the event queued.');
        }
    }

    /** Cron listeners do not requeue an unfinished fetch, so a failed query queues its own retry. */
    private function scheduleFailedQueryRetry(): void {
        ABJ404_Solution_ServiceLocator::cronScheduler()->scheduleSingleIfMissing(
            ABJ404_Solution_GscConfig::BACKGROUND_REFRESH_HOOK, self::FAILED_QUERY_RETRY_SECONDS
        );
    }

    /**
     * Ask Search Console for one page's traffic. A refusal is recorded against the token here.
     *
     * @param array{site_url: string, access_token: string, start_date: string, end_date: string} $query What every
     *     page of one fetch shares.
     * @param string $url Relative or absolute page URL.
     * @return array{outcome: 'answered'|'refused'|'failed', rows: list<array{url:string,clicks:int,impressions:int,position:float}>}
     */
    private function queryPageTraffic(array $query, string $url): array {
        $absoluteUrl = (strpos($url, 'http') === 0) ? $url : rtrim(home_url('/'), '/') . '/' . ltrim($url, '/');
        $body = array(
            'startDate'       => $query['start_date'],
            'endDate'         => $query['end_date'],
            'dimensions'      => array('page'),
            'dimensionFilterGroups' => array(
                array(
                    'filters' => array(
                        array(
                            'dimension'  => 'page',
                            'operator'   => 'equals',
                            'expression' => $absoluteUrl,
                        ),
                    ),
                ),
            ),
            'rowLimit'        => 1000,
        );

        $encodedSiteUrl = urlencode($query['site_url']);
        $response = wp_remote_post(
            ABJ404_Solution_GscConfig::API_BASE_URL . "/sites/{$encodedSiteUrl}/searchAnalytics/query",
            array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $query['access_token'],
                    'Content-Type'  => 'application/json',
                ),
                'body'    => (string)wp_json_encode($body),
                'timeout' => 20,
                'user-agent' => ABJ404_Solution_GscHttpPolicy::USER_AGENT,
            )
        );

        if (is_wp_error($response)) {
            $this->logger->warn('GSC API transport error.');
            return array('outcome' => 'failed', 'rows' => array());
        }

        $httpCode = (int) wp_remote_retrieve_response_code($response);
        if ($httpCode !== 200) {
            $this->logger->warn('GSC API returned HTTP ' . $httpCode . '.');
            if (in_array($httpCode, ABJ404_Solution_GscHttpPolicy::REFUSAL_HTTP_CODES, true)) {
                $this->oauthStore->recordHttpRefusal($httpCode, $query['access_token']);
                return array('outcome' => 'refused', 'rows' => array());
            }
            return array('outcome' => 'failed', 'rows' => array());
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data)) {
            // A proxy or captive-portal page is not Google saying "no traffic".
            $this->logger->warn('GSC API returned an unreadable reply.');
            return array('outcome' => 'failed', 'rows' => array());
        }
        $rows = array();
        if (isset($data['rows']) && is_array($data['rows'])) {
            foreach ($data['rows'] as $row) {
                if (is_array($row)) {
                    $rows[] = $this->normalizeApiRow($row);
                }
            }
        }
        return array('outcome' => 'answered', 'rows' => $rows);
    }

    /**
     * @param mixed $cached
     * @return array<int, array<string, mixed>>|false
     */
    private function normalizeRows($cached) {
        if (!is_array($cached)) {
            return false;
        }
        $rows = array();
        foreach ($cached as $row) {
            if (is_array($row)) {
                $normalized = array();
                foreach ($row as $key => $value) {
                    if (is_string($key)) {
                        $normalized[$key] = $value;
                    }
                }
                $rows[] = $normalized;
            }
        }
        return $rows;
    }

    /** @param mixed $token */
    private function tokenAccessToken($token): string {
        if (!is_array($token)) {
            return '';
        }
        $accessToken = $token['access_token'] ?? '';
        return is_scalar($accessToken) ? (string)$accessToken : '';
    }

    /**
     * @param array<mixed, mixed> $row
     * @return array{url: string, clicks: int, impressions: int, position: float}
     */
    private function normalizeApiRow(array $row): array {
        return array(
            'url'         => $this->rowUrl($row),
            'clicks'      => $this->rowInt($row, 'clicks'),
            'impressions' => $this->rowInt($row, 'impressions'),
            'position'    => round($this->rowFloat($row, 'position'), 1),
        );
    }

    /** @param array<mixed, mixed> $row */
    private function rowUrl(array $row): string {
        $keys = $row['keys'] ?? array();
        if (!is_array($keys)) {
            return '';
        }
        $url = $keys[0] ?? '';
        return is_scalar($url) ? (string)$url : '';
    }

    /** @param array<mixed, mixed> $row */
    private function rowInt(array $row, string $key): int {
        $value = $row[$key] ?? 0;
        return ABJ404_Solution_ExactInteger::readOr($value, 0, 0);
    }

    /** @param array<mixed, mixed> $row */
    private function rowFloat(array $row, string $key): float {
        $value = $row[$key] ?? 0.0;
        return is_numeric($value) ? (float)$value : 0.0;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_GscSearchAnalyticsClient::class);
}
