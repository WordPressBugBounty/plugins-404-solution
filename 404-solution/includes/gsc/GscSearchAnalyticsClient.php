<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/GscConfig.php';
require_once __DIR__ . '/GscFetchLock.php';

/**
 * Owns Google Search Console Search Analytics requests, cache writes, fetch
 * locks, and background refresh scheduling.
 */
class ABJ_404_Solution_GscSearchAnalyticsClient {

    /**
     * Recency window scanned by the GSC URL probe (rows from logsv2).
     * Made explicit at the call site so the cap is visible here, not buried in SQL.
     */
    const GSC_URL_PROBE_RECENT_LOG_WINDOW = 5000;

    /** Max distinct URLs the GSC URL probe pulls per fetch. */
    const GSC_URL_PROBE_DISTINCT_URL_CAP = 500;

    /** @var ABJ_404_Solution_Logging */
    private $logger;

    /** @var ABJ_404_Solution_GscOAuthTokenStore */
    private $oauthStore;

    /** @var ABJ_404_Solution_GscFetchLock */
    private $fetchLock;
    /** @var array<string,ABJ_404_Solution_QueuedCronEventAdminContinuation> */
    private array $adminContinuations = [];

    /** @param ABJ_404_Solution_Logging $logger */
    public function __construct($logger, ABJ_404_Solution_GscOAuthTokenStore $oauthStore) {
        $this->logger = $logger;
        $this->oauthStore = $oauthStore;
        $this->fetchLock = new ABJ_404_Solution_GscFetchLock($logger);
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

        $cached = get_transient(ABJ_404_Solution_GscConfig::TRANSIENT_KEY);
        $cachedRows = $this->normalizeRows($cached);
        if ($cachedRows !== false) {
            return $cachedRows;
        }

        $fetchResult = $this->doFetchFromApi($urls, $days);
        $allRows = $fetchResult['rows'];
        // allow-cache-empty: empty GSC result sets are valid recent fetches and drive the explicit no-data UI state.
        set_transient(ABJ_404_Solution_GscConfig::TRANSIENT_KEY, $allRows, ABJ_404_Solution_GscConfig::TRANSIENT_TTL);
        update_option(ABJ_404_Solution_GscConfig::LAST_FETCH_OPTION_KEY, ABJ_404_Solution_ServiceLocator::clock()->now(), false);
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
    private function runFetchSlice(?float $deadline): array {
        if (!$this->oauthStore->isAuthorized()) {
            return ['complete' => true, 'progressed' => false];
        }

        if (!$this->fetchLock->claim()) {
            return ['complete' => false, 'progressed' => false];
        }

        try {
            $before = get_transient(ABJ_404_Solution_GscConfig::FETCH_PROGRESS_TRANSIENT);
            $urls = $this->getUrlsToQuery();
            $fetchResult = $this->doFetchFromApi($urls, 90, $deadline, true);
            if (!$fetchResult['completed']) {
                $after = get_transient(ABJ_404_Solution_GscConfig::FETCH_PROGRESS_TRANSIENT);
                $beforeOffset = is_array($before) ? ABJ_404_Solution_ExactInteger::readOr($before['offset'] ?? null, 0, 0) : 0;
                $afterOffset = is_array($after) ? ABJ_404_Solution_ExactInteger::readOr($after['offset'] ?? null, 0, 0) : 0;
                return ['complete' => false, 'progressed' => $afterOffset > $beforeOffset];
            }
            $allRows = $fetchResult['rows'];
            // Empty GSC results remain a valid completed no-data cache.
            if (!ABJ_404_Solution_TransientStore::store(ABJ_404_Solution_GscConfig::TRANSIENT_KEY, $allRows, ABJ_404_Solution_GscConfig::TRANSIENT_TTL)) {
                $this->logger->warn('GSC completed data cache could not be persisted; keeping the fetch queued.');
                return ['complete' => false, 'progressed' => false];
            }
            update_option(ABJ_404_Solution_GscConfig::LAST_FETCH_OPTION_KEY, ABJ_404_Solution_ServiceLocator::clock()->now(), false);
            delete_transient(ABJ_404_Solution_GscConfig::FETCH_PROGRESS_TRANSIENT);
            return ['complete' => true, 'progressed' => true];
        } finally {
            $this->fetchLock->release();
        }
    }

    /** Admit the optional integration's existing daily and on-demand queued work. */
    public function armAdminContinuations(): void {
        if (!ABJ_404_Solution_RequestKind::isAdminPageRender()
            || !ABJ_404_Solution_PluginAdminAuthorization::currentUserCanAccessPluginAdmin()) { return; }
        $cron = ABJ_404_Solution_ServiceLocator::cronScheduler();
        $cron->refreshStoredEventReads();
        foreach ([ABJ_404_Solution_GscConfig::CRON_HOOK, ABJ_404_Solution_GscConfig::BACKGROUND_REFRESH_HOOK] as $hook) {
            if (isset($this->adminContinuations[$hook])) { continue; }
            $due = $cron->nextScheduled($hook);
            if (!is_int($due) || $due > $cron->now()) { continue; }
            $continuation = new ABJ_404_Solution_QueuedCronEventAdminContinuation([
                'hook' => $hook, 'lockKey' => 'maintenance_pass', 'label' => 'GSC refresh',
                'daily' => $hook === ABJ_404_Solution_GscConfig::CRON_HOOK,
                'sync' => ABJ_404_Solution_ServiceLocator::get('sync_utils'), 'clock' => ABJ_404_Solution_ServiceLocator::clock(), 'cron' => $cron, 'logger' => $this->logger,
                'pending' => static fn(): bool => true,
                'slice' => fn(float $deadline): array => $this->runFetchSlice($deadline),
            ]);
            $this->adminContinuations[$hook] = $continuation;
            $continuation->arm();
        }
    }

    /**
     * Get the list of 404 URLs to query from the logs table.
     *
     * @return string[]
     */
    protected function getUrlsToQuery(): array {
        $logsRepo = ABJ_404_Solution_ServiceLocator::get('logs_repository');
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
        $cached = get_transient(ABJ_404_Solution_GscConfig::TRANSIENT_KEY);
        return $this->normalizeRows($cached);
    }

    /**
     * Whether a background refresh should be triggered.
     *
     * @return bool
     */
    public function isRefreshNeeded(): bool {
        $lastFetch = ABJ_404_Solution_OptionShapeRead::scalar(ABJ_404_Solution_GscConfig::LAST_FETCH_OPTION_KEY, 0);
        $lastFetchTime = ABJ_404_Solution_ExactInteger::readOr($lastFetch, 0, 0);
        return (ABJ_404_Solution_ServiceLocator::clock()->now() - $lastFetchTime) > ABJ_404_Solution_GscConfig::STALE_THRESHOLD;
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
        ABJ_404_Solution_ServiceLocator::cronScheduler()->scheduleSingleIfMissing(
            ABJ_404_Solution_GscConfig::BACKGROUND_REFRESH_HOOK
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
            return ABJ_404_Solution_ExactInteger::readOr($row['clicks'] ?? null, 0, 0) > 0;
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
        $token = ABJ_404_Solution_OptionShapeRead::arrayValue(ABJ_404_Solution_GscConfig::TOKEN_OPTION_KEY, false);
        $accessToken = $this->tokenAccessToken($token);
        if ($accessToken === '') {
            return array('rows' => array(), 'completed' => true);
        }

        $siteUrl = $s['site_url'];
        $now = ABJ_404_Solution_ServiceLocator::clock()->now();
        $endDayIndex = intdiv($now, 86400);
        $startDayIndex = $endDayIndex - $days;
        $endDate = gmdate('Y-m-d', $endDayIndex * 86400);
        $startDate = gmdate('Y-m-d', $startDayIndex * 86400);

        $urls = array_slice($urls, 0, 500);
        $allRows = array();
        $offset = 0;
        // Property IDs: https://developers.google.com/webmaster-tools/v1/searchanalytics/query.
        // allow-url-key: Preserve exact GSC property IDs (including sc-domain:) and days in the resume scope.
        $scope = hash('sha256', $siteUrl . ':' . $days);
        $progress = $resumeProgress ? $this->readFetchProgress($scope) : null;
        if ($progress !== null) {
            $urls = $progress['urls'];
            $allRows = $progress['rows'];
            $offset = $progress['offset'];
            $startDate = $progress['start_date'];
            $endDate = $progress['end_date'];
        }

        foreach (array_slice($urls, $offset) as $url) {
            if ($deadline !== null && ABJ_404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                $saved = ABJ_404_Solution_TransientStore::store(ABJ_404_Solution_GscConfig::FETCH_PROGRESS_TRANSIENT, [
                    'version' => 1, 'type' => 'gsc_fetch', 'scope' => $scope, 'deleted_at' => null,
                    'created_at' => $progress['created_at'] ?? $now, 'updated_at' => ABJ_404_Solution_ServiceLocator::clock()->now(),
                    'urls' => $urls, 'rows' => $allRows, 'offset' => $offset,
                    'start_date' => $startDate, 'end_date' => $endDate,
                ], ABJ_404_Solution_GscConfig::TRANSIENT_TTL);
                if (!$saved) { $this->logger->warn('GSC fetch progress could not be persisted; keeping the event queued.'); }
                return ['rows' => $allRows, 'completed' => false];
            }
            if (!$this->fetchLock->renewIfDue()) {
                return array('rows' => $allRows, 'completed' => false);
            }
            $absoluteUrl = (strpos($url, 'http') === 0) ? $url : rtrim(home_url('/'), '/') . '/' . ltrim($url, '/');
            $body = array(
                'startDate'       => $startDate,
                'endDate'         => $endDate,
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

            $encodedSiteUrl = urlencode($siteUrl);
            $response = wp_remote_post(
                ABJ_404_Solution_GscConfig::API_BASE_URL . "/sites/{$encodedSiteUrl}/searchAnalytics/query",
                array(
                    'headers' => array(
                        'Authorization' => 'Bearer ' . $accessToken,
                        'Content-Type'  => 'application/json',
                    ),
                    'body'    => (string)wp_json_encode($body),
                    'timeout' => 20,
                )
            );

            if (is_wp_error($response)) {
                $this->logger->warn('GSC API transport error: ' . $response->get_error_message());
                break;
            }

            $httpCode = (int) wp_remote_retrieve_response_code($response);
            if ($httpCode !== 200) {
                $this->logger->warn('GSC API returned HTTP ' . $httpCode . ': ' . wp_remote_retrieve_body($response));
                break;
            }

            $data = json_decode(wp_remote_retrieve_body($response), true);
            $offset++;
            if (!is_array($data) || empty($data['rows']) || !is_array($data['rows'])) {
                continue;
            }

            foreach ($data['rows'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $allRows[] = $this->normalizeApiRow($row);
            }
        }

        usort($allRows, function ($a, $b) {
            return $b['clicks'] - $a['clicks'];
        });

        return array('rows' => $allRows, 'completed' => true);
    }

    /**
     * Pin the URL list and date range so incoming hits cannot restart each slice.
     * @return array{urls:list<string>,rows:list<array{url:string,clicks:int,impressions:int,position:float}>,offset:int,start_date:string,end_date:string,created_at:int}|null
     */
    private function readFetchProgress(string $scope): ?array {
        $raw = get_transient(ABJ_404_Solution_GscConfig::FETCH_PROGRESS_TRANSIENT);
        if (!is_array($raw) || ($raw['version'] ?? null) !== 1 || ($raw['scope'] ?? null) !== $scope
            || !is_string($raw['start_date'] ?? null) || !is_string($raw['end_date'] ?? null)) { return null; }
        $urls = $this->readProgressUrls($raw['urls'] ?? null);
        $offset = ABJ_404_Solution_ExactInteger::read($raw['offset'] ?? null, 0);
        $createdAt = ABJ_404_Solution_ExactInteger::read($raw['created_at'] ?? null, 0);
        $rows = $this->readProgressRows($raw['rows'] ?? null);
        if ($urls === null || $rows === null || $offset === null || $createdAt === null || $offset > count($urls)) { return null; }
        return ['urls' => $urls, 'rows' => $rows, 'offset' => $offset,
            'start_date' => $raw['start_date'], 'end_date' => $raw['end_date'], 'created_at' => $createdAt];
    }

    /**
     * @param mixed $raw
     * @return list<string>|null
     */
    private function readProgressUrls($raw): ?array {
        if (!is_array($raw) || count($raw) > 500) { return null; }
        $urls = [];
        foreach ($raw as $url) {
            if (!is_string($url)) { return null; }
            $urls[] = $url;
        }
        return $urls;
    }

    /**
     * @param mixed $raw
     * @return list<array{url:string,clicks:int,impressions:int,position:float}>|null
     */
    private function readProgressRows($raw): ?array {
        if (!is_array($raw)) { return null; }
        $rows = [];
        foreach ($raw as $row) {
            if (!is_array($row) || !is_string($row['url'] ?? null)
                || !is_int($row['clicks'] ?? null) || !is_int($row['impressions'] ?? null)
                || (!is_float($row['position'] ?? null) && !is_int($row['position'] ?? null))) { return null; }
            $rows[] = ['url' => $row['url'], 'clicks' => $row['clicks'],
                'impressions' => $row['impressions'], 'position' => (float)$row['position']];
        }
        return $rows;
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
        return ABJ_404_Solution_ExactInteger::readOr($value, 0, 0);
    }

    /** @param array<mixed, mixed> $row */
    private function rowFloat(array $row, string $key): float {
        $value = $row[$key] ?? 0.0;
        return is_numeric($value) ? (float)$value : 0.0;
    }
}
