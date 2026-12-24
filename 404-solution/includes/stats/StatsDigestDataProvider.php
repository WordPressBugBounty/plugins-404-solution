<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Provides digest-shaped stats rows consumed by email notifications.
 */
class ABJ404_Solution_StatsDigestDataProvider {

    /** @var ABJ404_Solution_DatabaseQueryInterface */
    private $dbCore;
    /** @var ABJ404_Solution_DatabaseCollationHelper */
    private $collationHelper;
    /** @var ABJ404_Solution_LogsRepositoryInterface */
    private $logsRepo;
    /** @var ABJ404_Solution_StatsReadRepository */
    private $statsReadRepository;
    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_DatabaseQueryInterface $dbCore
     * @param ABJ404_Solution_LogsRepositoryInterface $logsRepo
     * @param ABJ404_Solution_StatsReadRepository $statsReadRepository
     * @param ABJ404_Solution_Logging $logging
     * @param ABJ404_Solution_DatabaseCollationHelper $collationHelper
     */
    public function __construct(
        ABJ404_Solution_DatabaseQueryInterface $dbCore,
        ABJ404_Solution_LogsRepositoryInterface $logsRepo,
        ABJ404_Solution_StatsReadRepository $statsReadRepository,
        $logging,
        ABJ404_Solution_DatabaseCollationHelper $collationHelper
    ) {
        $this->dbCore = $dbCore;
        $this->logsRepo = $logsRepo;
        $this->statsReadRepository = $statsReadRepository;
        $this->logger = $logging;
        $this->collationHelper = $collationHelper;
    }

    /**
     * @param int $limit
     * @return array<int, array<string, mixed>>
     */
    public function getTopCapturedForDigest(int $limit): array {
        $limit = max(1, $limit);

        if (!$this->logsRepo->logsHitsTableExists()) {
            $this->logger->warn('getTopCapturedForDigest: logs_hits rollup unavailable; '
                . 'digest top-captured table will be empty until rebuild completes. '
                . 'EmailDigest pre-checks via logsHitsTableExists() to render an "unavailable" message instead.');
            $this->logsRepo->scheduleHitsTableRebuild();
            return array();
        }

        $query = $this->buildTopCapturedForDigestQuery($limit);
        // The optional digest ranking is one ordered result in the server's
        // URL collation. The summary can still be sent if it is unavailable.
        $result = $this->dbCore->queryAndGetResults($query,
            array('timeout' => ABJ404_Solution_StatementTimeout::safetyNet()));

        if (!empty($result['timed_out']) || (isset($result['last_error']) && $result['last_error'] != '')) {
            $errRaw = $result['last_error'] ?? '';
            $errMsg = is_string($errRaw) ? $errRaw : '';
            $timedOut = !empty($result['timed_out']);
            $this->logger->warn('getTopCapturedForDigest: query failed against present rollup; '
                . 'digest top-captured table will be empty. timed_out=' . ($timedOut ? '1' : '0')
                . ', error=' . ($errMsg !== '' ? $errMsg : '(none)'));
            return array();
        }

        $rawRows = is_array($result['rows'] ?? null) ? $result['rows'] : array();
        $rows = array();
        foreach ($rawRows as $row) {
            if (is_array($row)) {
                $rows[] = array_filter($row, 'is_string', ARRAY_FILTER_USE_KEY);
            }
        }
        return $rows;
    }

    /** @param int $limit @return string */
    public function buildTopCapturedForDigestQuery(int $limit): string {
        $limit = max(1, $limit);
        // Plain equality gives the optimizer an indexable requested_url probe;
        // the BINARY predicate keeps exact-match URL semantics.
        $logsHitsTable = $this->dbCore->doTableNameReplacements('{wp_abj404_logs_hits}');
        $canonicalRedirectUrl = "COALESCE(r.canonical_url, CONCAT('/', TRIM(BOTH '/' FROM r.url)))";
        $comparableRedirectUrl = $this->collationHelper->coerceExpressionToColumnCollation(
            $canonicalRedirectUrl,
            array('table' => $logsHitsTable, 'column' => 'requested_url')
        );
        // allow-unbounded-select: bounded by a runtime LIMIT (the query string is split across an ABJ404_STATUS_CAPTURED concatenation; the LIMIT $limit clause follows in the next literal)
        $query = "SELECT r.url, COALESCE(h.logshits, 0) AS logshits, r.timestamp AS created
            FROM {wp_abj404_redirects} r
            LEFT JOIN {wp_abj404_logs_hits} h
                ON h.requested_url = " . $comparableRedirectUrl . "
               AND BINARY h.requested_url = BINARY
                   COALESCE(r.canonical_url, CONCAT('/', TRIM(BOTH '/' FROM r.url)))
            WHERE r.status = " . ABJ404_STATUS_CAPTURED . " AND r.disabled = 0
            ORDER BY logshits DESC, r.url ASC, r.id ASC
            LIMIT " . $limit;
        return $this->dbCore->doTableNameReplacements($query);
    }

    /**
     * @param callable|null $countProvider Optional facade count method for subclass compatibility.
     * @return array{total_captured: int, total_manual: int, total_auto: int}
     */
    public function getDigestSummaryStats($countProvider = null): array {
        $zero = array(
            'total_captured' => 0,
            'total_manual' => 0,
            'total_auto' => 0,
        );

        $redirectsTable = $this->dbCore->doTableNameReplacements('{wp_abj404_redirects}');
        $count = is_callable($countProvider)
            ? $countProvider
            : array($this->statsReadRepository, 'getStatsCount');

        try {
            $total_captured = call_user_func(
                $count,
                "SELECT COUNT(id) FROM {$redirectsTable} WHERE status = %d AND disabled = 0",
                array(ABJ404_STATUS_CAPTURED)
            );
            $total_manual = call_user_func(
                $count,
                "SELECT COUNT(id) FROM {$redirectsTable} WHERE status = %d AND disabled = 0",
                array(ABJ404_STATUS_MANUAL)
            );
            $total_auto = call_user_func(
                $count,
                "SELECT COUNT(id) FROM {$redirectsTable} WHERE status = %d AND disabled = 0",
                array(ABJ404_STATUS_AUTO)
            );
        } catch (Throwable $e) {
            $this->logger->warn(
                'getRedirectsBreakdownStats failed; returning zero counts: '
                . $e->getMessage()
            );
            return $zero;
        }

        return array(
            'total_captured' => intval($total_captured),
            'total_manual' => intval($total_manual),
            'total_auto' => intval($total_auto),
        );
    }

    /** @return int */
    public function getCapturedCountForNotification(): int {
        $viewRead = ABJ404_Solution_ServiceLocator::get('view_read_service');
        return $viewRead->getRecordCount(array(ABJ404_STATUS_CAPTURED));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_StatsDigestDataProvider::class);
}
