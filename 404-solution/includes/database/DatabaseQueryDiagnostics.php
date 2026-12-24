<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once dirname(__DIR__) . '/diagnostics/QueryBudgetInstrumentation.php';

/**
 * Query diagnostics for safe source labels, latency simulation, and logging.
 *
 * This component owns diagnostic behavior around a query execution without
 * deciding whether the query should run or how errors recover. The executor
 * calls it for simulated latency, query-budget instrumentation, safe SQL
 * source labels, and malformed wpdb result visibility.
 */
class ABJ404_Solution_DatabaseQueryDiagnostics {

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @param ABJ404_Solution_Logging $logger */
    public function __construct($logger) {
        $this->logger = $logger;
    }

    /**
     * @param string $query
     * @param float $elapsedMs
     * @param int $timeoutSeconds
     * @return void
     */
    public function recordQueryBudgetIfEnabled(string $query, float $elapsedMs, int $timeoutSeconds): void {
        if (function_exists('abj404_benchmark_record_db_query')) {
            abj404_benchmark_record_db_query($elapsedMs);
        }
        if (function_exists('abj404_query_budget_record')
            && class_exists('ABJ404_Solution_QueryBudgetInstrumentation', false)
            && ABJ404_Solution_QueryBudgetInstrumentation::isEnabled()) {
            abj404_query_budget_record($this->extractSqlFilename($query), $elapsedMs, $timeoutSeconds);
        }
    }

    /**
     * Open the ledger-scoped boundary covering all work before query_probe.
     *
     * @param mixed $wpdb
     */
    public function beginQueryPreflight(
        string $query,
        $wpdb
    ): ABJ404_Solution_DatabaseQueryPreflightTracer {
        return ABJ404_Solution_DatabaseQueryPreflightTracer::begin(
            $this->extractSqlFilename($query),
            $wpdb
        );
    }

    /**
     * Announce a query to the per-request attribution timeline BEFORE it runs
     * (Bruno timeout cause matrix, cause class F).
     *
     * Emitted ahead of execution on purpose: a query that blocks and never
     * returns cannot be described by a record written on completion, and
     * naming the SQL shape that was in flight is what separates "the stage
     * hung in the database" from "the stage hung in PHP after the database
     * came back". See ABJ404_Solution_AjaxQueryTimeline.
     *
     * The call-site label is resolved only when the timeline is armed, since
     * extractSqlFilename() falls back to a debug_backtrace() walk.
     *
     * @param string $query The final SQL the server will receive.
     * @param int $timeoutSeconds
     * @return array{q:int,sql_id:string}|null
     */
    public function recordQueryTimelineStart(
        string $query,
        int $timeoutSeconds,
        string $preflightId = ''
    ): ?array {
        if (!class_exists('ABJ404_Solution_AjaxQueryTimeline')
                || !ABJ404_Solution_AjaxQueryTimeline::isArmed()) {
            return null;
        }
        return ABJ404_Solution_AjaxQueryTimeline::beginQuery(
            $query,
            $this->extractSqlFilename($query),
            $timeoutSeconds,
            $preflightId
        );
    }

    /**
     * Bounded original-request evidence also works when the full query trace is unarmed.
     *
     * @return array{sql_id: string, timeout_seconds: int|null, state: string, deadline_mode: string}|null
     */
    public function beginFailureQuery(string $query, int $timeoutSeconds): ?array {
        if (!class_exists('ABJ404_Solution_RequestFailureFrame', false)
                || !ABJ404_Solution_RequestFailureFrame::acceptsQuery()
                || $timeoutSeconds < 1 || ABJ404_Solution_SameSiteRequestCensus::isPersisting()) { return null; }
        $redactor = new ABJ404_Solution_AjaxFailureLogger();
        $identity = ABJ404_Solution_RequestFailureFrame::beginQuery(array(
            'sql_id' => $redactor->sqlIdForShape($redactor->redactSqlShape($query)),
            'timeout_seconds' => min(86400, $timeoutSeconds), 'state' => 'in_progress',
            'deadline_mode' => ABJ404_Solution_DatabaseQueryTimeoutManager::deadlineMode($query)));
        if ($identity !== null && ABJ404_Solution_RequestFailureFrame::shouldCheckpointQuery()) {
            ABJ404_Solution_SameSiteRequestCensus::checkpoint();
        }
        return $identity;
    }

    /**
     * @param array{sql_id: string, timeout_seconds: int|null, state: string, deadline_mode: string}|null $identity
     * @param array<string, mixed> $result
     */
    public function finishFailureQuery(?array $identity, array $result, bool $threw = false): void {
        if ($identity === null || ABJ404_Solution_SameSiteRequestCensus::isPersisting()) { return; }
        // Classify the driver return before recovery can replace its error.
        // Later retries may have a different cause; the frame keeps the first.
        $error = is_string($result['last_error'] ?? null) ? $result['last_error'] : '';
        if ($error !== '') {
            $taxonomy = new ABJ404_Solution_DatabaseInfrastructureErrorTaxonomy(ABJ404_Solution_ServiceLocator::get('functions'));
            $rejectedStatement = $taxonomy->schema()->isMalformedStatementError($error)
                || $taxonomy->hostState()->classifySetStatementFailure($error);
            $result['timed_out'] = !$rejectedStatement && $taxonomy->connectivity()->isQueryTimeoutError($error);
        }
        if (class_exists('ABJ404_Solution_RequestFailureFrame', false)
                && ABJ404_Solution_RequestFailureFrame::endQuery($identity, $result, $threw)) {
            ABJ404_Solution_SameSiteRequestCensus::checkpoint();
        }
    }

    /**
     * Close the in-flight timeline entry with the duration the executor
     * measured. In-memory only; the value is carried out by the next probe and
     * by the request's closing summary.
     *
     * Deliberately called from BOTH the normal and the throwing path of
     * queryAndGetResults: a query that raised is still a query that ended, and
     * an unclosed entry would make every duration after it unreadable.
     *
     * @param float $elapsedMs
     * @return void
     */
    public function recordQueryTimelineEnd(float $elapsedMs): void {
        if (class_exists('ABJ404_Solution_AjaxQueryTimeline', false)) {
            ABJ404_Solution_AjaxQueryTimeline::endQuery($elapsedMs);
        }
        // The count on the always-on timeline, armed or not. Guarded without
        // autoload: this runs for every query on every request, so a missing
        // timeline on a partially-updated install must degrade to no count,
        // never to a fatal on the query path.
        if (class_exists('ABJ404_Solution_RequestPhaseTimeline', false)) {
            ABJ404_Solution_RequestPhaseTimeline::noteQuery($elapsedMs);
        }
    }

    /**
     * Attach the strongest DB-level timeout mode observed during the active
     * AJAX stage. MariaDB's persisted wrapper-rejection state is explicitly
     * recorded as unwrapped because it ignores the MySQL timeout hint.
     */
    public function recordAjaxTimeoutMode(string $query): void {
        $mode = 'none';
        if (class_exists('ABJ404_Solution_DatabaseRuntimeState')
                && ABJ404_Solution_DatabaseRuntimeState::isSetStatementWrapperUnsupported()) {
            $mode = 'unwrapped';
        } else if (ABJ404_Solution_DatabaseQueryTimeoutManager::mentionsStatementLimit($query)) {
            $mode = 'wrapped';
        }
        if (class_exists('ABJ404_Solution_AjaxStageDiagnostics')) {
            ABJ404_Solution_AjaxStageDiagnostics::addStageMetadata(array('db_timeout_mode' => $mode));
        }
    }

    /**
     * @param string $query
     * @param mixed $rows
     * @return void
     */
    public function logMalformedRowsIfNeeded(string $query, $rows): void {
        if (is_array($rows)) {
            return;
        }
        $sqlInfo = $this->sqlForErrorLog($query);
        $this->logger->errorMessage(
            "Query result is not an array. Query: " . $sqlInfo,
            new Exception("Query result is not an array.") // allow-raw-error: behavior preserved from pre-extraction DatabaseCore; passed to logger as diagnostic context, not thrown
        );
    }

    /**
     * The SQL field of an error log line.
     *
     * WP_DEBUG on: the statement itself. WP_DEBUG off (the default): the source
     * label, then a statement identity, never the text. The filename alone could
     * not say WHICH statement failed when a .sql file holds several, and the
     * text can carry user-supplied values. The identity is the one
     * AjaxQueryTimeline records (`sql_id`: a hash of the literal-stripped
     * shape, so the same statement groups across differing values), plus the
     * shape's length and the leading verb. It adds no literal, table or column
     * name, so the filename-only contract for production logs still holds.
     *
     * @param string $query
     * @return string
     */
    public function sqlForErrorLog(string $query): string {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            return $query;
        }
        $source = $this->extractSqlFilename($query);
        if (!class_exists('ABJ404_Solution_AjaxFailureLogger')) {
            return $source;
        }
        $redactor = new ABJ404_Solution_AjaxFailureLogger();
        $shape = $redactor->redactSqlShape($query);
        if ($shape === '') {
            return $source;
        }
        $verb = 'UNKNOWN';
        if (preg_match('/^\s*(?:\/\*.*?\*\/\s*)*([A-Za-z]+)/s', $query, $verbMatch) === 1) {
            $verb = strtoupper($verbMatch[1]);
        }
        return $source . ' [sql_id=' . $redactor->sqlIdForShape($shape)
            . ' len=' . strlen($shape) . ' verb=' . $verb . ']';
    }

    /**
     * The identity a statement declares for itself with a `/* abj404:src=ID *\/` comment.
     *
     * Pure: no backtrace fallback, so callers that need "is this statement tagged?"
     * (the notice recovery policy compares operations by it) can ask without side effects.
     *
     * @param string $query
     * @return string|null The tag's ID, or null when the statement carries none.
     */
    public static function sourceTag(string $query): ?string {
        if (preg_match('/\/\*\s*abj404:src=([A-Za-z0-9_:#.\\\\\-]+)\s*\*\//i', $query, $m) === 1) {
            return $m[1];
        }
        return null;
    }

    /**
     * Resolve a stable source identifier for safe logging.
     *
     * @param string $query
     * @return string
     */
    public function extractSqlFilename($query) {
        if (is_string($query) && $query !== '') {
            $tag = self::sourceTag($query);
            if ($tag !== null) {
                return $tag;
            }
            if (preg_match('/\/\*\s*-+\s*(.+?\.sql)\s+BEGIN\s*-+\s*\*\//i', $query, $m)) {
                return basename($m[1]);
            }
        }
        return $this->resolveCallerFromBacktrace();
    }

    /** @return string */
    public function resolveCallerFromBacktrace() {
        static $internalMethods = array(
            'extractSqlFilename' => true,
            'resolveCallerFromBacktrace' => true,
            'beginQueryPreflight' => true,
            'queryAndGetResults' => true,
            'attemptInvalidDataRetry' => true,
            'attemptMissingTableRepairAndRetry' => true,
            'repairCorruptedTableAndRetry' => true,
            'scheduleCollationRecovery' => true,
            'call_user_func_array' => true,
            'call_user_func' => true,
            '__call' => true,
        );
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40);
        foreach ($frames as $frame) {
            if ($this->shouldSkipBacktraceFrame($frame, $internalMethods)) {
                continue;
            }
            return $this->formatBacktraceSource($frame);
        }
        return 'unknown-source';
    }

    /**
     * @param array<string, mixed> $frame
     * @param array<string, bool> $internalMethods
     * @return bool
     */
    private function shouldSkipBacktraceFrame(array $frame, array $internalMethods): bool {
        $fn = isset($frame['function']) && is_string($frame['function']) ? $frame['function'] : '';
        if ($fn === '' || isset($internalMethods[$fn]) || strpos($fn, '{closure') !== false) {
            return true;
        }

        $cls = isset($frame['class']) && is_string($frame['class']) ? $frame['class'] : '';
        if ($cls === __CLASS__) {
            return true;
        }
        if ($cls !== '' && (strpos($cls, 'Patchwork') !== false || strpos($cls, 'PHPUnit\\') === 0)) {
            return true;
        }
        if (strpos($fn, 'Patchwork\\') !== false) {
            return true;
        }

        $fullFile = isset($frame['file']) && is_string($frame['file']) ? $frame['file'] : '';
        return $fullFile !== '' && (strpos($fullFile, '/patchwork/') !== false || strpos($fullFile, '\\patchwork\\') !== false);
    }

    /**
     * @param array<string, mixed> $frame
     * @return string
     */
    private function formatBacktraceSource(array $frame): string {
        $fn = isset($frame['function']) && is_string($frame['function']) ? $frame['function'] : 'unknown-source';
        $cls = isset($frame['class']) && is_string($frame['class']) ? $frame['class'] : '';
        $fileLabel = $this->fileLabelFromBacktraceFrame($frame);

        if ($this->isInternalDatabaseClass($cls) && $fileLabel !== '' && !$this->isInternalDatabaseFileLabel($fileLabel)) {
            return $fileLabel . '::' . $fn;
        }
        if ($cls !== '') {
            return $this->shortClassLabel($cls) . '::' . $fn;
        }
        if ($fileLabel !== '') {
            return $fileLabel . '::' . $fn;
        }
        return $fn;
    }

    /**
     * @param array<string, mixed> $frame
     * @return string
     */
    private function fileLabelFromBacktraceFrame(array $frame): string {
        $fullFile = isset($frame['file']) && is_string($frame['file']) ? $frame['file'] : '';
        $file = $fullFile !== '' ? basename($fullFile) : '';
        $fileLabel = preg_replace('/\.php$/i', '', $file);
        return is_string($fileLabel) ? $fileLabel : $file;
    }

    /** @param string $className @return bool */
    private function isInternalDatabaseClass(string $className): bool {
        return $className === 'ABJ404_Solution_DatabaseCore'
            || $className === 'ABJ404_Solution_DatabaseQueryExecutor'
            || $className === 'ABJ404_Solution_DatabaseQueryDiagnostics'
            || $className === 'ABJ404_Solution_DataAccess';
    }

    /** @param string $fileLabel @return bool */
    private function isInternalDatabaseFileLabel(string $fileLabel): bool {
        return $fileLabel === 'DatabaseCore'
            || $fileLabel === 'DatabaseQueryExecutor'
            || $fileLabel === 'DatabaseQueryDiagnostics'
            || $fileLabel === 'DataAccess';
    }

    /** @param string $className @return string */
    private function shortClassLabel(string $className): string {
        $shortClass = $className;
        $nsPos = strrpos($shortClass, '\\');
        if ($nsPos !== false) {
            $shortClass = substr($shortClass, $nsPos + 1);
        }
        if (strpos($shortClass, 'ABJ_404_Solution_') === 0) {
            return substr($shortClass, strlen('ABJ_404_Solution_'));
        }
        if (strpos($shortClass, 'ABJ404_Solution_') === 0) {
            return substr($shortClass, strlen('ABJ404_Solution_'));
        }
        return $shortClass;
    }

    /** @return void */
    public function applyDiagnosticLatencyIfConfigured(): void {
        if (!function_exists('abj404_get_simulated_db_latency_ms')) {
            return;
        }
        $delayMs = absint(abj404_get_simulated_db_latency_ms());
        if ($delayMs <= 0) {
            return;
        }
        $delayMs = min(5000, $delayMs);
        usleep($delayMs * 1000);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseQueryDiagnostics::class);
}
