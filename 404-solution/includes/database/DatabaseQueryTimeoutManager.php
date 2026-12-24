<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/StatementTimeout.php';
require_once __DIR__ . '/StatementTimeoutText.php';

/**
 * Engine-aware per-query timeout helpers.
 *
 * Centralizes the SQL-level timeout mechanism so every query routed through
 * queryAndGetResults() inherits a fail-fast deadline before the host's silent
 * connection-drop kicks in:
 *
 *   - MySQL 5.7.8+ top-level SELECT: MAX_EXECUTION_TIME(ms) optimizer hint.
 *   - MySQL everything else, INSERT ... SELECT included: no SQL-level mechanism
 *     (left unchanged). The server enforces the hint on a top-level SELECT only
 *     and ignores it inside any other statement (observed on MySQL 5.7.44, 8.0.46
 *     and 26.10.0), so a hint injected there would claim a deadline that does not
 *     exist. Work that must stay bounded on MySQL is bounded by its own size.
 *   - MariaDB 10.1.2+ any statement: SET STATEMENT max_statement_time=N FOR ...
 *
 * Also provides query-shape probes used by the routing layer in
 * queryAndGetResults() to decide between $wpdb->get_results() vs
 * $wpdb->query() based on whether a wrapped query produces rows.
 *
 */
class ABJ404_Solution_DatabaseQueryTimeoutManager {

    private const MYSQL_TIME_HINT = ABJ404_Solution_StatementTimeoutText::MYSQL_HINT;
    private const MARIADB_WRAPPER = '/^\s*SET\s+STATEMENT\s+max_statement_time\s*=\s*\d+(?:\.\d+)?\s+FOR\s+/i';

    /** @var ABJ404_Solution_DatabaseCore */
    private $core;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_DatabaseCore $core
     * @param ABJ404_Solution_Logging $logger
     */
    public function __construct(ABJ404_Solution_DatabaseCore $core, $logger) {
        $this->core = $core;
        $this->logger = $logger;
    }

    /**
     * Forward DatabaseCore infrastructure calls that remain owned by the core.
     *
     * @param string $name
     * @param array<int, mixed> $arguments
     * @return mixed
     */
    public function __call(string $name, array $arguments) {
        return $this->core->$name(...$arguments);
    }

    /**
     * @param string $query
     * @return bool
     */
    public function queryStartsWithSelect(string $query): bool {
        // SQL loaded from .sql files is wrapped in leading comments.
        // Treat "/* ... */ SELECT ..." as a SELECT query for timeout purposes.
        return preg_match('/^\s*(?:\/\*[\s\S]*?\*\/\s*)*SELECT\s/i', $query) === 1;
    }

    /**
     * Returns true if the query produces a result set (rows), so it should
     * be sent through $wpdb->get_results(). Returns false for INSERT, UPDATE,
     * DELETE, REPLACE, DDL, SET, etc. Those should go through $wpdb->query().
     *
     * Sees past leading SQL comments and any `SET STATEMENT max_statement_time=N FOR `
     * timeout wrapper. The wrapper is critical because applyQueryTimeout() prepends
     * it on MariaDB, which would otherwise mask the underlying statement type.
     *
     * Misclassification triggered the 4.1.7 spell-check "num_fields on a true result"
     * TypeError on PHP 8.1+ MariaDB sites. See DataAccessNonSelectRoutingTest.
     *
     * @param string $query
     * @return bool
     */
    public function queryProducesResultRows(string $query): bool {
        return in_array($this->queryStatementCommand($query), array(
            'SELECT', 'SHOW', 'EXPLAIN', 'DESCRIBE', 'DESC',
        ), true);
    }

    /**
     * Return the leading SQL command after the same conservative comment and
     * timeout-wrapper stripping used by queryProducesResultRows().
     *
     * @param string $query
     * @return string Uppercase command, or an empty string when it is not
     *   safely parseable.
     */
    public function queryStatementCommand(string $query): string {
        $stripped = (string)preg_replace('/^\s*(?:\/\*[\s\S]*?\*\/\s*)+/', '', $query);
        $stripped = (string)preg_replace(
            '/^\s*SET\s+STATEMENT\s+\w+\s*=\s*\d+\s+FOR\s+/i',
            '',
            $stripped,
            1
        );
        // Strip nested leading comments inside the SET STATEMENT wrapper too.
        $stripped = (string)preg_replace('/^\s*(?:\/\*[\s\S]*?\*\/\s*)+/', '', $stripped);
        if (preg_match('/^\s*([A-Za-z]+)\b/', $stripped, $matches) !== 1) {
            return '';
        }
        return strtoupper($matches[1]);
    }

    /**
     * Apply a DB-level timeout to any query type.
     *
     * Dispatches to the appropriate engine-specific mechanism:
     * - Top-level SELECT: MySQL optimizer hint or MariaDB SET STATEMENT
     * - Every other statement (INSERT ... SELECT, CREATE TABLE ... SELECT, DML
     *   with a subselect, plain DML, DDL): MariaDB SET STATEMENT. MySQL has no
     *   mechanism for them and enforces its hint on a top-level SELECT only, so the
     *   statement is returned unchanged rather than carrying a hint the server
     *   ignores (or, worse, rewriting a string literal that contains "SELECT ").
     *
     * Skips queries that already carry a timeout hint to prevent double-wrapping
     * (e.g. callers that used to apply timeouts manually before this was centralized).
     *
     * @param string $query Any SQL query
     * @param ABJ404_Solution_StatementTimeout|null $timeout Explicit statement budget, when supplied.
     * @return string The query with timeout applied (or unchanged if no mechanism)
     */
    public function applyQueryTimeout(
        string $query,
        ?ABJ404_Solution_StatementTimeout $timeout,
        ?ABJ404_Solution_DatabaseQueryPreflightTracer $preflight = null
    ): string {
        // Skip if a timeout hint is already present (prevents double-wrapping).
        if (self::mentionsStatementLimit($query)) {
            return $query;
        }

        if ($this->queryStartsWithSelect($query)) {
            return $this->applySelectTimeout($query, $timeout, $preflight);
        }
        // INSERT...SELECT, CREATE TABLE...SELECT, plain INSERT, UPDATE, DELETE, DDL:
        // only MariaDB has a timeout mechanism for a statement that is not a SELECT.
        return $this->applyStatementTimeout($query, $timeout, $preflight);
    }

    /** Recognize timeout syntax or the corresponding engine error markers. */
    public static function mentionsStatementLimit(string $text): bool {
        return ABJ404_Solution_StatementTimeoutText::isNamedIn($text);
    }

    /** Identify the engine's deadline form for the diagnostic timeline. */
    public static function deadlineMode(string $query): string {
        if (self::queryHasSetStatementWrapper($query)) { return 'applied_wrapper'; }
        return stripos($query, self::MYSQL_TIME_HINT) !== false ? 'requested_hint' : 'unwrapped';
    }

    /**
     * Detect the DB engine. Returns true for MariaDB, false for MySQL/unknown.
     * @return bool
     */
    public function isMariaDB(?ABJ404_Solution_DatabaseQueryPreflightTracer $preflight = null): bool {
        return $this->engineProfile($preflight)->isMariaDb();
    }

    private function supportsSetStatement(?ABJ404_Solution_DatabaseQueryPreflightTracer $preflight): bool {
        return $this->engineProfile($preflight)->hasStatementDeadlineWrapper();
    }

    private function engineProfile(?ABJ404_Solution_DatabaseQueryPreflightTracer $preflight): ABJ404_Solution_DatabaseEngineProfile {
        global $wpdb;
        $trace = $preflight === null ? null : static function (
            string $source,
            callable $detect
        ) use ($preflight): ABJ404_Solution_DatabaseEngineProfile {
            return $preflight->trace(
                ABJ404_Solution_DatabaseQueryPreflightTracer::ENGINE_DETECTION,
                $detect,
                array(
                    'fields' => array('engine_source' => $source),
                    'result_fields' => static fn(ABJ404_Solution_DatabaseEngineProfile $profile): array => array(
                        'engine' => $profile->isMariaDb() ? 'mariadb' : 'mysql_or_unknown',
                    ),
                )
            );
        };
        return ABJ404_Solution_DatabaseEngineProfile::forConnection($wpdb ?? null, $trace, $this->logger);
    }

    /**
     * Apply timeout to a pure SELECT query.
     *
     * MySQL 5.7.8+: MAX_EXECUTION_TIME(ms) optimizer hint.
     * MariaDB 10.1.2+: SET STATEMENT max_statement_time=N FOR ...
     *
     * @param string $query A SELECT query
     * @param ABJ404_Solution_StatementTimeout|null $timeout Explicit statement budget, when supplied.
     * @return string The query with timeout hint applied
     */
    public function applySelectTimeout(
        string $query,
        ?ABJ404_Solution_StatementTimeout $timeout,
        ?ABJ404_Solution_DatabaseQueryPreflightTracer $preflight = null
    ): string {
        $timeoutSeconds = $timeout !== null ? $timeout->seconds() : ABJ404_Solution_StatementTimeout::DEFAULT_SECONDS;
        if ($this->supportsSetStatement($preflight)
                && !$this->isSetStatementWrapperUnsupported($preflight)) {
            return 'SET STATEMENT ' . ABJ404_Solution_StatementTimeout::MARIADB_VARIABLE . '=' . $timeoutSeconds . ' FOR ' . $query;
        }
        // The MySQL hint also works for MariaDB without the wrapper:
        // MariaDB silently ignores unrecognized optimizer hints (parses as a
        // comment), so the SELECT runs without a per-statement deadline.
        $timeoutMs = $timeoutSeconds * 1000;
        $timedQuery = preg_replace(
            '/^(\s*(?:\/\*[\s\S]*?\*\/\s*)*SELECT\s)/i',
            '$1/*+ ' . self::MYSQL_TIME_HINT . '(' . $timeoutMs . ') */ ',
            $query
        );
        return ($timedQuery !== null) ? $timedQuery : $query;
    }

    /**
     * Apply timeout to a statement that is not a top-level SELECT (INSERT, INSERT ... SELECT,
     * UPDATE, DELETE, DDL).
     *
     * MariaDB 10.1.2+: SET STATEMENT max_statement_time=N FOR ... works on all statements.
     * MySQL: has no SQL-level timeout mechanism for them; the optimizer hint is enforced
     * only on a top-level SELECT, so INSERT ... SELECT runs with no deadline.
     *
     * @param string $query Any non-SELECT query
     * @param ABJ404_Solution_StatementTimeout|null $timeout Explicit statement budget, when supplied.
     * @return string The query with timeout applied (unchanged on MySQL)
     */
    public function applyStatementTimeout(
        string $query,
        ?ABJ404_Solution_StatementTimeout $timeout,
        ?ABJ404_Solution_DatabaseQueryPreflightTracer $preflight = null
    ): string {
        if ($this->supportsSetStatement($preflight)
                && !$this->isSetStatementWrapperUnsupported($preflight)) {
            $timeoutSeconds = $timeout !== null ? $timeout->seconds() : ABJ404_Solution_StatementTimeout::DEFAULT_SECONDS;
            return 'SET STATEMENT ' . ABJ404_Solution_StatementTimeout::MARIADB_VARIABLE . '=' . $timeoutSeconds . ' FOR ' . $query;
        }
        // Without a statement timeout on this engine, the staged build relies
        // on the cron tick's own wall-clock deadline.
        return $query;
    }

    /**
     * Read the request-local/persisted wrapper capability under its own
     * preflight boundary. The result descriptor exposes only hit/miss state.
     */
    private function isSetStatementWrapperUnsupported(
        ?ABJ404_Solution_DatabaseQueryPreflightTracer $preflight
    ): bool {
        if ($preflight === null) {
            return ABJ404_Solution_DatabaseRuntimeState::isSetStatementWrapperUnsupported();
        }
        $source = ABJ404_Solution_DatabaseRuntimeState::setStatementWrapperCapabilitySource();
        return $preflight->trace(
            ABJ404_Solution_DatabaseQueryPreflightTracer::TIMEOUT_CAPABILITY_CACHE,
            static fn(): bool =>
                ABJ404_Solution_DatabaseRuntimeState::isSetStatementWrapperUnsupported(),
            array(
                'fields' => array('cache_source' => $source),
                'result_fields' => static function (bool $unsupported) use ($source): array {
                    if ($source === 'transient') {
                        return array(
                            'cache_outcome' => $unsupported
                                ? 'hit_unsupported'
                                : 'miss_supported',
                        );
                    }
                    return array(
                        'cache_outcome' => $unsupported
                            ? 'request_local_unsupported'
                            : 'request_local_supported',
                    );
                },
            )
        );
    }

    /**
     * True when $query begins with the timeout wrapper this trait emits:
     * `SET STATEMENT max_statement_time=N FOR ...`. Used by the wrapper
     * fallback path to confirm the failed query was wrapped before stripping.
     *
     * @param string $query
     * @return bool
     */
    public static function queryHasSetStatementWrapper(string $query): bool {
        return preg_match(self::MARIADB_WRAPPER, $query) === 1;
    }

    /**
     * Strip the leading `SET STATEMENT max_statement_time=N FOR ` wrapper.
     * Returns the unwrapped statement, or the input unchanged if no wrapper
     * is present.
     *
     * @param string $query
     * @return string
     */
    public static function stripSetStatementWrapper(string $query): string {
        $stripped = preg_replace(self::MARIADB_WRAPPER, '', $query, 1);
        return is_string($stripped) ? $stripped : $query;
    }

    /**
     * Re-execute a query without the `SET STATEMENT max_statement_time=N FOR `
     * wrapper after the server rejected the wrapper itself (privilege denied
     * or syntax not understood). Caches the result in request-local state and
     * a short-lived WordPress transient so subsequent queries and fresh PHP
     * requests skip the known-unsupported wrapper until the capability is
     * probed again.
     *
     * Result harvest mirrors retrying recovery paths such as
     * attemptMissingTableRepairAndRetry():
     * write into $result by reference so the caller's downstream branches see
     * the retry's outcome instead of the original error.
     *
     * $query is also passed by reference and mutated to the unwrapped form
     * on success. Downstream retry paths in queryAndGetResults() (transient
     * reconnect, deadlock retry, etc.) re-execute $query, so leaving the
     * wrapper in place would re-trigger the same rejection on every retry.
     *
     * @param string $query        Passed by reference. Mutated to the unwrapped form.
     * @param array<string, mixed> $result Passed by reference; updated with retry rows / error.
     * @param 'OBJECT'|'OBJECT_K'|'ARRAY_A'|'ARRAY_N' $resultType wpdb output type for get_results().
     * @param ABJ404_Solution_DatabaseQueryRecoveryTracer|null $tracer
     * @return void
     */
    public function retryWithoutSetStatementWrapper(
        string &$query,
        array &$result,
        string $resultType,
        ?ABJ404_Solution_DatabaseQueryRecoveryTracer $tracer = null
    ): void {
        if (!$this->queryHasSetStatementWrapper($query)) {
            // Defensive: nothing to strip. Caller misclassified the error.
            return;
        }
        $unwrapped = $this->stripSetStatementWrapper($query);
        // Cache the negative result locally and across requests so the host
        // does not repeatedly pay for the same known-failing capability probe.
        ABJ404_Solution_DatabaseRuntimeState::setSetStatementWrapperUnsupported(true);
        if (class_exists('ABJ404_Solution_AjaxStageDiagnostics')) {
            ABJ404_Solution_AjaxStageDiagnostics::addStageMetadata(array(
                'db_timeout_mode' => 'unwrapped',
            ));
        }
        $this->logger->warn(
            'SET STATEMENT timeout wrapper rejected by server; '
            . 'retrying query without a DB-level timeout and caching the '
            . 'unsupported capability for one hour.'
        );

        $retryError = isset($result['last_error']) && is_scalar($result['last_error'])
            ? (string)$result['last_error']
            : '';
        if ($tracer === null) {
            if (!$this->core->connectionManager()->resetForRetry($retryError)) {
                return;
            }
        } else {
            $reset = $tracer->traceOperation(
                'timeout_wrapper',
                'connection_retry_reset',
                fn(): bool => $this->core->connectionManager()->resetForRetry($retryError)
            );
            if (!$reset) {
                return;
            }
        }
        // Mutate $query so downstream retry paths execute the unwrapped form.
        $query = $unwrapped;
        // Re-route classification past any leading comments and the (now-absent)
        // wrapper. Using queryProducesResultRows on the unwrapped query keeps
        // the routing correct for INSERT/UPDATE/DELETE/DDL.
        // Run one native attempt through the executor, retaining its metadata-lock
        // guard without re-entering queryAndGetResults() or recovery decisions.
        $unwrappedProducesRows = $this->queryProducesResultRows($unwrapped);
        $retry = fn(): array => $this->core->queryExecutor()->executeWpdbQuery($unwrapped, $resultType, $unwrappedProducesRows);
        $retried = $tracer === null
            ? $retry()
            : $tracer->traceAttempt(
                'timeout_wrapper',
                'timeout_wrapper_rejected',
                $retry
            );
        $result = array_merge($result, $retried);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseQueryTimeoutManager::class);
}
