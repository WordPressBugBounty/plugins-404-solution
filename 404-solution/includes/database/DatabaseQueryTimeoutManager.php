<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/StatementTimeout.php';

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
 *   - MariaDB 10.1+ any statement: SET STATEMENT max_statement_time=N FOR ...
 *
 * Also provides query-shape probes used by the routing layer in
 * queryAndGetResults() to decide between $wpdb->get_results() vs
 * $wpdb->query() based on whether a wrapped query produces rows.
 *
 * Composed into ABJ_404_Solution_DataAccess. No state of its own; uses the
 * global $wpdb to detect engine version. Pure functions otherwise.
 */
class ABJ_404_Solution_DatabaseQueryTimeoutManager {

    private const MYSQL_TIME_HINT = 'MAX_EXECUTION_TIME';
    private const MARIADB_WRAPPER = '/^\s*SET\s+STATEMENT\s+max_statement_time\s*=\s*\d+(?:\.\d+)?\s+FOR\s+/i';

    /** @var ABJ_404_Solution_DatabaseCore */
    private $core;

    /** @var ABJ_404_Solution_Logging */
    private $logger;

    /** @var object|null The wpdb object serverIdentityText was read from (WordPress before 5.5). */
    private $identityConnection = null;

    /** @var string SELECT VERSION() of identityConnection. */
    private $serverIdentityText = '';

    /**
     * @param ABJ_404_Solution_DatabaseCore $core
     * @param ABJ_404_Solution_Logging $logger
     */
    public function __construct(ABJ_404_Solution_DatabaseCore $core, $logger) {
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
     * @param ABJ_404_Solution_StatementTimeout|null $timeout Explicit statement budget, when supplied.
     * @return string The query with timeout applied (or unchanged if no mechanism)
     */
    public function applyQueryTimeout(
        string $query,
        ?ABJ_404_Solution_StatementTimeout $timeout,
        ?ABJ_404_Solution_DatabaseQueryPreflightTracer $preflight = null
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
        return stripos($text, self::MYSQL_TIME_HINT) !== false
            || stripos($text, ABJ_404_Solution_StatementTimeout::MARIADB_VARIABLE) !== false;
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
    public function isMariaDB(
        ?ABJ_404_Solution_DatabaseQueryPreflightTracer $preflight = null
    ): bool {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) {
            return false;
        }
        $source = method_exists($wpdb, 'db_server_info') ? 'wpdb_server_info' : 'select_version';
        $detect = function () use ($wpdb): bool {
            return stripos($this->serverIdentity($wpdb), 'mariadb') !== false;
        };
        try {
            if ($preflight === null) {
                return $detect();
            }
            return $preflight->trace(
                ABJ_404_Solution_DatabaseQueryPreflightTracer::ENGINE_DETECTION,
                $detect,
                array(
                    'fields' => array('engine_source' => $source),
                    'result_fields' => static fn(bool $isMariaDb): array => array(
                        'engine' => $isMariaDb ? 'mariadb' : 'mysql_or_unknown',
                    ),
                )
            );
        } catch (\Throwable $e) {
            // Falling back to "not MariaDB" is safe (it only forgoes MariaDB's
            // timeout syntax), and on a test double or an early-boot wpdb
            // without db_version() it is also expected. But safe is not the
            // same as uninteresting: if this starts throwing at runtime, the
            // statement-timeout path quietly turns itself off on every query
            // for the rest of the request, and a silent catch here is the
            // reason nobody would ever find out. Record it and degrade.
            $this->logger->warnCaught(
                'DB engine detection failed; assuming not-MariaDB and skipping the MariaDB '
                . 'statement-timeout syntax. Source: ' . $source . '.',
                $e
            );
            return false;
        }
    }

    /**
     * The server's own identity string, the one that names MariaDB.
     *
     * wpdb::db_version() cannot answer: it keeps only the leading number, and
     * MariaDB's handshake banner starts "5.5.5-". WordPress 5.5 added
     * db_server_info(), which reads the banner from the connection without a
     * query; routing drop-ins extend wpdb and inherit it. WordPress 5.0 to 5.4
     * have no such method, so the server is asked with SELECT VERSION(), once
     * per wpdb object: this runs before every timed statement, and the engine
     * behind a connection does not change. A failed read is recorded once and
     * the connection is treated as not MariaDB, which only forgoes the
     * MariaDB deadline syntax.
     *
     * @param object $wpdb
     * @return string Empty when the identity could not be read.
     */
    private function serverIdentity($wpdb): string {
        if (method_exists($wpdb, 'db_server_info')) {
            return (string)($wpdb->db_server_info() ?? '');
        }
        if ($this->identityConnection !== $wpdb) {
            // Remembered before asking, so a read that fails or throws costs one
            // statement and one warning per connection, not one per statement.
            $this->identityConnection = $wpdb;
            $this->serverIdentityText = '';
            // The executor is this class's one route to wpdb (it runs on the
            // global wpdb, the object passed here). A plain read never waits
            // for a metadata lock and does not come back through this class.
            $read = $this->core->queryExecutor()->executeWpdbQuery('SELECT VERSION()', 'ARRAY_N', true);
            $rows = isset($read['rows']) && is_array($read['rows']) ? $read['rows'] : array();
            $first = isset($rows[0]) && is_array($rows[0]) ? $rows[0] : array();
            $version = !empty($read['query_succeeded']) && isset($first[0]) && is_string($first[0]) ? $first[0] : null;
            if ($version === null) {
                $error = isset($read['last_error']) && is_string($read['last_error']) ? $read['last_error'] : '';
                $this->logger->warn('DB engine detection failed; assuming not-MariaDB and skipping the MariaDB '
                    . 'statement-timeout syntax. Source: select_version. Error: '
                    . ($error !== '' ? $error : 'no value returned') . '.');
                return '';
            }
            $this->serverIdentityText = $version;
        }
        return $this->serverIdentityText;
    }

    /**
     * Apply timeout to a pure SELECT query.
     *
     * MySQL 5.7.8+: MAX_EXECUTION_TIME(ms) optimizer hint.
     * MariaDB 10.1+: SET STATEMENT max_statement_time=N FOR ...
     *
     * @param string $query A SELECT query
     * @param ABJ_404_Solution_StatementTimeout|null $timeout Explicit statement budget, when supplied.
     * @return string The query with timeout hint applied
     */
    public function applySelectTimeout(
        string $query,
        ?ABJ_404_Solution_StatementTimeout $timeout,
        ?ABJ_404_Solution_DatabaseQueryPreflightTracer $preflight = null
    ): string {
        $timeoutSeconds = $timeout !== null ? $timeout->seconds() : ABJ_404_Solution_StatementTimeout::DEFAULT_SECONDS;
        if ($this->isMariaDB($preflight)
                && !$this->isSetStatementWrapperUnsupported($preflight)) {
            return 'SET STATEMENT ' . ABJ_404_Solution_StatementTimeout::MARIADB_VARIABLE . '=' . $timeoutSeconds . ' FOR ' . $query;
        }
        // MySQL hint also works for the MariaDB-with-disabled-wrapper case:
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
     * MariaDB 10.1+: SET STATEMENT max_statement_time=N FOR ... works on all statements.
     * MySQL: has no SQL-level timeout mechanism for them; the optimizer hint is enforced
     * only on a top-level SELECT, so INSERT ... SELECT runs with no deadline.
     *
     * @param string $query Any non-SELECT query
     * @param ABJ_404_Solution_StatementTimeout|null $timeout Explicit statement budget, when supplied.
     * @return string The query with timeout applied (unchanged on MySQL)
     */
    public function applyStatementTimeout(
        string $query,
        ?ABJ_404_Solution_StatementTimeout $timeout,
        ?ABJ_404_Solution_DatabaseQueryPreflightTracer $preflight = null
    ): string {
        if ($this->isMariaDB($preflight)
                && !$this->isSetStatementWrapperUnsupported($preflight)) {
            $timeoutSeconds = $timeout !== null ? $timeout->seconds() : ABJ_404_Solution_StatementTimeout::DEFAULT_SECONDS;
            return 'SET STATEMENT ' . ABJ_404_Solution_StatementTimeout::MARIADB_VARIABLE . '=' . $timeoutSeconds . ' FOR ' . $query;
        }
        // MySQL has no timeout mechanism for non-SELECT queries. MariaDB hosts
        // that have rejected SET STATEMENT (privilege denied or syntax not
        // understood) earlier in this request fall through here too: the
        // staged build's per-tick budget enforcement degrades to the cron
        // tick's own wall-clock deadline rather than per-statement.
        return $query;
    }

    /**
     * Read the request-local/persisted wrapper capability under its own
     * preflight boundary. The result descriptor exposes only hit/miss state.
     */
    private function isSetStatementWrapperUnsupported(
        ?ABJ_404_Solution_DatabaseQueryPreflightTracer $preflight
    ): bool {
        if ($preflight === null) {
            return ABJ_404_Solution_DatabaseRuntimeState::isSetStatementWrapperUnsupported();
        }
        $source = ABJ_404_Solution_DatabaseRuntimeState::setStatementWrapperCapabilitySource();
        return $preflight->trace(
            ABJ_404_Solution_DatabaseQueryPreflightTracer::TIMEOUT_CAPABILITY_CACHE,
            static fn(): bool =>
                ABJ_404_Solution_DatabaseRuntimeState::isSetStatementWrapperUnsupported(),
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
     * @param ABJ_404_Solution_DatabaseQueryRecoveryTracer|null $tracer
     * @return void
     */
    public function retryWithoutSetStatementWrapper(
        string &$query,
        array &$result,
        string $resultType,
        ?ABJ_404_Solution_DatabaseQueryRecoveryTracer $tracer = null
    ): void {
        if (!$this->queryHasSetStatementWrapper($query)) {
            // Defensive: nothing to strip. Caller misclassified the error.
            return;
        }
        $unwrapped = $this->stripSetStatementWrapper($query);
        // Cache the negative result locally and across requests so the host
        // does not repeatedly pay for the same known-failing capability probe.
        ABJ_404_Solution_DatabaseRuntimeState::setSetStatementWrapperUnsupported(true);
        if (class_exists('ABJ_404_Solution_AjaxStageDiagnostics')) {
            ABJ_404_Solution_AjaxStageDiagnostics::addStageMetadata(array(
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
