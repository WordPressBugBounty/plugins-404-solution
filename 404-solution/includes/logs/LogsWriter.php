<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../database/DatabaseCollationHelper.php';
require_once __DIR__ . '/LogsEntrySanitizer.php';
require_once __DIR__ . '/LogsRequestedUrlColumnMetadata.php';
require_once __DIR__ . '/LogsQueueFlusher.php';

/**
 * Log-write pipeline for the wp_abj404_logsv2 table.
 *
 * Responsibilities:
 *  - logRedirectHit: build a log entry from the live request context (IP hash,
 *    referrer, current user, charset-aware requested_url handling) and enqueue it.
 *
 * The queue is process-static so multiple LogsWriter instances within the
 * same request share one batch. Queue flushing, recovery, metadata lookup,
 * and sanitization are delegated to focused collaborators.
 *
 * Extracted from LogsRepository under M201. Consumed by the LogsRepository
 * facade.
 */
class ABJ404_Solution_LogsWriter {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_DatabaseErrorClassifier */
    private $errorClassifier;

    /** @var ABJ404_Solution_DatabaseCollationHelper */
    private $collationHelper;

    /** @var ABJ404_Solution_LogsLookupRepository */
    private $lookups;

    /** @var ABJ404_Solution_LogsEntrySanitizer */
    private $entrySanitizer;

    /** @var ABJ404_Solution_LogsRequestedUrlColumnMetadata */
    private $requestedUrlColumnMetadata;

    /** @var ABJ404_Solution_LogsWriteRecoveryPolicy */
    private $recoveryPolicy;

    /** @var ABJ404_Solution_LogsQueueFlusher */
    private $queueFlusher;

    /** @var array<int, array<string, mixed>> Queue of log entries to be flushed at shutdown */
    private static $logQueue = [];

    /** @var bool Whether shutdown hook has been registered */
    private static $shutdownHookRegistered = false;

    /** @var bool Prevent re-entrancy during flush */
    private static $isFlushingLogQueue = false;

    /** @var int|null Position in $logQueue of this visit's hit, or null before the visit has logged one */
    private static $visitHitIndex = null;

    /**
     * Test seam: clear all cached static state (the pending log queue, the
     * shutdown-hook-registered latch, and the flush re-entrancy guard) without
     * private-field reflection (M105 singleton-reset seam).
     *
     * @return void
     */
    public static function resetForTests() {
        self::$logQueue = [];
        self::$shutdownHookRegistered = false;
        self::$isFlushingLogQueue = false;
        self::$visitHitIndex = null;
    }

    public function __construct(
        ABJ404_Solution_DatabaseCore $dbCore,
        $logger,
        ABJ404_Solution_DatabaseErrorClassifier $errorClassifier,
        ABJ404_Solution_DatabaseCollationHelper $collationHelper,
        ABJ404_Solution_DatabaseNoticeStateHolder $noticeState,
        ABJ404_Solution_LogsLookupRepository $lookups
    ) {
        $this->dbCore = $dbCore;
        $this->logger = $logger;
        $this->errorClassifier = $errorClassifier;
        $this->collationHelper = $collationHelper;
        $this->lookups = $lookups;
        $this->entrySanitizer = new ABJ404_Solution_LogsEntrySanitizer();
        $this->requestedUrlColumnMetadata = new ABJ404_Solution_LogsRequestedUrlColumnMetadata($logger);
        $this->recoveryPolicy = new ABJ404_Solution_LogsWriteRecoveryPolicy(
            $logger,
            $noticeState
        );
        $this->queueFlusher = new ABJ404_Solution_LogsQueueFlusher($dbCore, $logger, $this->entrySanitizer, $this->recoveryPolicy);
    }

    /**
     * Capture a redirect or 404 event and enqueue it for write at shutdown.
     *
     * One visit is one row: a request is answered once, so the Logs page shows one line for it and
     * the Hits count is the number of visits. The pipeline logs the outcome as each step decides it
     * (a rule, a match, "gave up"), and a later step can overrule an earlier one: a 404 sent on to
     * the admin's own 404 page, a redirect refused as a loop that leaves the visitor on the theme's
     * 404. The last hit logged in a request is the one that describes what the visitor got, so it
     * replaces the earlier one, and keeps the earlier one's pipeline trace when it has none of its
     * own (the steps the plugin tried are what the Logs page shows for the visit).
     */
    public function logRedirectHit(ABJ404_Solution_RedirectHitLogEntry $entry): void {
        $requested_url = $entry->requestedUrl;
        $action = $entry->action;
        $matchReason = $entry->matchReason;
        $requestedURLDetail = $entry->requestedUrlDetail;
        $pipelineTrace = $entry->pipelineTrace;
        global $wpdb;
        $abj404logic = ABJ404_Solution_ServiceLocator::get('plugin_logic');
        $logTableName = $this->dbCore->doTableNameReplacements("{wp_abj404_logsv2}");
        $now = ABJ404_Solution_ServiceLocator::clock()->now();
        $requested_url = preg_replace('/[\x00-\x1F\x7F]/u', '', $requested_url) ?? $requested_url;
        $requested_url = $abj404logic->urlNormalization()->normalizeToRelativePath($requested_url);

        $requestedUrlCharset = null;
        $requestedUrlCollation = null;
        try {
            $columnMeta = $this->requestedUrlColumnMetadata->resolveRequestedUrlColumnMeta($logTableName, $wpdb);
            $requestedUrlCharset = is_array($columnMeta) ? ($columnMeta['charset_name'] ?? null) : null;
            $requestedUrlCollation = is_array($columnMeta) ? ($columnMeta['collation_name'] ?? null) : null;
            if (!empty($requestedUrlCharset) && strpos(strtolower($requestedUrlCharset), 'utf8') === false) {
                $requested_url = ABJ404_Solution_ServiceLocator::get('url_encoder')->encodeUrlForLegacyMatch($requested_url);
                $this->requestedUrlColumnMetadata->warnLogsCharsetMismatchOnce($logTableName, $requestedUrlCharset);
            }
        } catch (Exception $e) {
            $this->logger->warnCaught(__FUNCTION__ . ' could not read the character set for table ' . $logTableName
                . ', column requested_url; logging the URL as-is.', $e);
        }

        $options = ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions(true);
        $referer = function_exists('wp_get_referer') ? wp_get_referer() : '';
        if ($referer !== null && $referer !== false) {
            $referer = function_exists('esc_url_raw') ? esc_url_raw($referer) : (string)$referer;
            $referer = substr($referer, 0, 512);
        } else {
            $referer = '';
        }
        $current_user = null;
        if (function_exists('wp_get_current_user')) {
            try {
                $current_user = ABJ404_Solution_UserRef::fromWpUser(wp_get_current_user());
            } catch (\Throwable $e) {
                // allow-silent-catch: optional WP user context for log enrichment; absence leaves user_login blank.
                $current_user = null;
            }
        }
        $current_user_name = $current_user !== null ? $current_user->getLogin() : '';
        $ipAddressToSave = RequestInput::server()->literal('REMOTE_ADDR') ?? '';
        $ipAddressToSave = filter_var($ipAddressToSave, FILTER_VALIDATE_IP)
            ? (function_exists('esc_sql') ? esc_sql($ipAddressToSave) : $ipAddressToSave)
            : '';
        if (!array_key_exists('log_raw_ips', $options) || $options['log_raw_ips'] != '1') {
            $ipAddressToSave = ABJ404_Solution_VisitorIpPseudonym::forAddress($ipAddressToSave);
        }
        if (!empty($ipAddressToSave)) {
            $ipAddressToSave = substr($ipAddressToSave, 0, 512);
        } else {
            $ipAddressToSave = '(Unknown)';
        }

        // Probe whether the requested_url is new to logsv2. The result becomes the
        // min_log_id flag on the row about to be enqueued. CAST + COLLATE
        // harmonizes the charset. The raw comparison handles other column
        // charsets and strict-mode CAST errors.
        $minLogID = false;
        $requestedUrlCharsetLower = isset($requestedUrlCharset) ? strtolower((string)$requestedUrlCharset) : '';
        $canUseUtf8Cast = ($requestedUrlCharsetLower === '' || strpos($requestedUrlCharsetLower, 'utf8') !== false);
        if ($canUseUtf8Cast) {
            $comparison = ABJ404_Solution_DatabaseComparisonCollation::comparisonPair($requestedUrlCollation);
            $comparisonCollation = $comparison['charset'] === 'utf8mb4'
                ? $this->resolveUtf8mb4ComparisonCollation($requestedUrlCollation, $comparison['collation'])
                : $comparison['collation'];
            // Index-assisted: the bare `requested_url = %s` predicate is sargable
            // on the requested_url(190) prefix index and narrows to the rows
            // sharing this URL; the CAST...COLLATE refinement then enforces the
            // comparison in the shared charset. Without the bare predicate the
            // CAST wraps the column and forces a full table scan of logsv2 on
            // EVERY 404 log write -- the hottest path under scanner-flood traffic
            // on a large log table. A bound %s is collation-coercible to the
            // column, so the prefilter neither throws an illegal-mix error nor
            // changes which row is found (min_log_id only drives the admin logs
            // unique-URL dropdown, so the comparison need not be byte-exact).
            $checkMinIDSql = "SELECT id FROM `" . $logTableName . "` \n WHERE requested_url = %s AND CAST(requested_url AS CHAR CHARACTER SET " . $comparison['charset'] . ") COLLATE " . $comparisonCollation . " = %s \n LIMIT 1";
            $checkMinIDParams = array($requested_url, $requested_url);
        } else {
            $checkMinIDSql = "SELECT id FROM `" . $logTableName . "` \n WHERE requested_url = %s \n LIMIT 1";
            $checkMinIDParams = array($requested_url);
        }
        $primaryResult = $this->dbCore->queryAndGetResults($checkMinIDSql, array('query_params' => $checkMinIDParams, 'log_errors' => false));
        $checkMinIDQueryResults = is_array($primaryResult['rows'] ?? null) ? $primaryResult['rows'] : array();
        $lastErrorRaw = $primaryResult['last_error'] ?? '';
        $lastError = is_string($lastErrorRaw) ? $lastErrorRaw : '';
        if ($lastError !== '' && $this->errorClassifier->taxonomy()->schema()->isInvalidDataError($lastError) && $canUseUtf8Cast) {
            $fallbackResult = $this->dbCore->queryAndGetResults("SELECT id FROM `" . $logTableName . "` \n WHERE requested_url = %s \n LIMIT 1", array('query_params' => array($requested_url), 'log_errors' => false));
            $checkMinIDQueryResults = is_array($fallbackResult['rows'] ?? null) ? $fallbackResult['rows'] : array();
        }
        if (empty($checkMinIDQueryResults)) { $minLogID = true; }

        if (trim($action) != "404") {
            $action = function_exists('esc_url_raw') ? esc_url_raw($action) : $action;
        }

        $helperFunctions = ABJ404_Solution_ServiceLocator::get('functions');
        $reasonMessage = trim(implode(", ", array_filter(array(ABJ404_Solution_ServiceLocator::get('request_context')->ignore_doprocess ?: '', ABJ404_Solution_ServiceLocator::get('request_context')->ignore_donotprocess ?: ''))));
        $permalinksKept = '(not set)';
        $ctx = ABJ404_Solution_ServiceLocator::get('request_context');
        if ($this->logger->isDebug() && !empty($ctx->permalinks_found)) {
            $permalinksKept = $ctx->permalinks_kept;
        }
        $requestUri = RequestInput::server()->literal('REQUEST_URI') ?? '';
        $escapeHtml = function($value) {
            return function_exists('esc_html') ? esc_html($value) : htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
        };
        $this->logger->debugMessage("Logging redirect. Referer: " . $escapeHtml($referer) . " | Current user: " . $current_user_name . " | From: " . ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($requestUri) . $escapeHtml(" to: ") . $escapeHtml($action) . ', Reason: ' . $matchReason . ", Ignore msg(s): " . $reasonMessage . ', Execution time: ' . round((float)$helperFunctions->getExecutionTime(), 2) . ' seconds, permalinks found: ' . $permalinksKept);

        $usernameLookupID = $this->lookups->insertLookupValueAndGetID($current_user_name);

        $reqUrlForLog = function_exists('esc_url_raw') ? esc_url_raw($requested_url) : $requested_url;
        $reqUrlForLogStr = is_string($reqUrlForLog) ? $reqUrlForLog : '';
        $this->queueVisitHit([
            'timestamp' => $now, 'user_ip' => $ipAddressToSave, 'referrer' => $referer,
            'dest_url' => $action, 'requested_url' => $reqUrlForLogStr,
            'requested_url_detail' => $requestedURLDetail, 'username' => $usernameLookupID,
            'min_log_id' => $minLogID, 'engine' => substr($matchReason, 0, 64),
            'pipeline_trace' => $this->entrySanitizer->serializePipelineTrace($pipelineTrace),
            'canonical_url' => '/' . trim($reqUrlForLogStr, '/'),
        ]);
    }

    /** Prefer the column's normalized utf8mb4 collation, then the site's choice. */
    private function resolveUtf8mb4ComparisonCollation(?string $columnCollation, string $normalizedCollation): string {
        return ABJ404_Solution_DatabaseCollationHelper::isUtf8mb4Collation($columnCollation)
            ? $normalizedCollation : $this->collationHelper->getPreferredUtf8mb4Collation();
    }

    /**
     * Enqueue this visit's hit, or replace the one this visit already queued (see logRedirectHit()).
     *
     * @param array<string, mixed> $entry
     */
    private function queueVisitHit(array $entry): void {
        $index = self::$visitHitIndex;
        if ($index !== null && isset(self::$logQueue[$index])) {
            $earlierTrace = self::$logQueue[$index]['pipeline_trace'] ?? null;
            if (empty($entry['pipeline_trace']) && !empty($earlierTrace)) {
                $entry['pipeline_trace'] = $earlierTrace;
            }
            self::$logQueue[$index] = $entry;
            return;
        }
        $this->queueLogEntry($entry);
        self::$visitHitIndex = count(self::$logQueue) - 1;
    }

    /**
     * Enqueue a sanitized entry to be flushed at shutdown.
     *
     * @param array<string, mixed> $entry
     */
    public function queueLogEntry(array $entry): void {
        $this->queueFlusher->queueLogEntry(self::$logQueue, self::$shutdownHookRegistered, [$this, 'flushLogQueue'], $entry);
    }

    /**
     * Flush the pending log queue to logsv2 as one INSERT IGNORE batch, with
     * per-failure recovery (table-full auto-trim, shared-connection reset,
     * and per-row fallback).
     */
    public function flushLogQueue(): void {
        $this->queueFlusher->flushLogQueue(self::$logQueue, self::$shutdownHookRegistered, self::$isFlushingLogQueue);
        // A finished flush leaves the queue empty, so the visit's hit is no longer in it: the next hit
        // logged (a later request in a long-lived process) is a new visit. A flush refused as re-entrant
        // leaves the queue as it was, and the index with it.
        if (empty(self::$logQueue)) {
            self::$visitHitIndex = null;
        }
    }

    public function isTableFullError(string $error): bool {
        return $this->recoveryPolicy->isTableFullError($error);
    }

    /**
     * Free space in logsv2 by deleting the oldest 1000 entries. Rate-limited
     * to once per hour via a transient cooldown so a repeated table-full
     * error doesn't drain the table.
     */
    public function autoTrimLogsv2IfNeeded(string $tableName, string $errorMessage): bool {
        return $this->recoveryPolicy->autoTrimLogsv2IfNeeded($tableName, $errorMessage);
    }

    /**
     * Normalize a log entry into the strict shape expected by INSERT IGNORE.
     * Returns null when a required column is missing or sanitization rejects
     * the entry (empty requested_url, empty dest_url, or non-scalar payload).
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>|null
     */
    public function sanitizeLogEntry(array $entry): ?array {
        return $this->entrySanitizer->sanitizeLogEntry($entry);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsWriter::class);
}
