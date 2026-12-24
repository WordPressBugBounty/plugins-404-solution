<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/DatabaseInfrastructureErrorTaxonomy.php';
require_once __DIR__ . '/../core/DatabaseDriverCall.php';
require_once __DIR__ . '/../core/DatabaseMetadataLockWaitGuard.php';

/**
 * Central query pipeline for the plugin's DAO layer.
 *
 * Extracted from DatabaseCore as part of the (5/6) DatabaseCore decomposition.
 * Owns the run-a-SQL-query path that every DAO module routes through:
 *
 *   - queryAndGetResults():    the main pipeline (option normalization, table-name
 *                              substitution, prepare(), timeout wrapping, latency
 *                              simulation, get_results/query call, error harvest,
 *                              recovery-policy dispatch, and final error reporter
 *                              dispatch).
 *   - queryScalarInt():        thin wrapper that runs a query and returns the
 *                              first scalar column of the first row as an int.
 *
 * The executor holds a DatabaseCore back-reference and calls back into core's
 * already-extracted helpers (connection manager, query-timeout manager, error
 * classifier, sql-error reporter, recovery policy, table-name resolver,
 * notice-state holder, collation helper, table repairer) by their public method
 * names. This mirrors
 * the back-reference pattern used by DatabaseConnectionManager,
 * DatabaseQueryTimeoutManager, DatabaseErrorClassifier, and
 * DatabaseSqlErrorReporter.
 *
 * The per-request $currentResultType state lives here (not on DatabaseCore) so
 * the executor fully owns its pipeline state. DatabaseCore::getCurrentResultType()
 * delegates here for back-compat with DatabaseErrorClassifier's missing-table
 * repair path, which needs to re-run the original query with the same wpdb
 * output type.
 * @phpstan-import-type QueryOptions from ABJ404_Solution_DatabaseQueryInterface
 */
class ABJ404_Solution_DatabaseQueryExecutor {

    /** @var ABJ404_Solution_DatabaseCore */
    private $core;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_DatabaseWpdbResultHarvester */
    private $resultHarvester;

    /** @var ABJ404_Solution_DatabaseQueryDiagnostics */
    private $queryDiagnostics;

    /** @var ABJ404_Solution_DatabaseQueryRecoveryPolicy */
    private $queryRecoveryPolicy;

    /** @var ABJ404_Solution_DatabaseMetadataLockWaitGuard */
    private $metadataLockWaitGuard;

    /** @var 'OBJECT'|'ARRAY_A' Current wpdb result type for queryAndGetResults (ARRAY_A or OBJECT). */
    private $currentResultType = ARRAY_A;

    /**
     * @param ABJ404_Solution_DatabaseCore $core
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_DatabaseWpdbResultHarvester $resultHarvester
     * @param ABJ404_Solution_DatabaseQueryDiagnostics $queryDiagnostics
     * @param ABJ404_Solution_DatabaseQueryRecoveryPolicy $queryRecoveryPolicy
     */
    public function __construct(
        ABJ404_Solution_DatabaseCore $core,
        $logger,
        ABJ404_Solution_DatabaseWpdbResultHarvester $resultHarvester,
        ABJ404_Solution_DatabaseQueryDiagnostics $queryDiagnostics,
        ABJ404_Solution_DatabaseQueryRecoveryPolicy $queryRecoveryPolicy
    ) {
        $this->core = $core;
        $this->logger = $logger;
        $this->resultHarvester = $resultHarvester;
        $this->queryDiagnostics = $queryDiagnostics;
        $this->queryRecoveryPolicy = $queryRecoveryPolicy;
        $this->metadataLockWaitGuard = new ABJ404_Solution_DatabaseMetadataLockWaitGuard($logger);
        $this->currentResultType = ARRAY_A;
    }

    /** @return 'OBJECT'|'ARRAY_A' */
    public function getCurrentResultType(): string {
        return $this->currentResultType;
    }

    /**
     * @param string $query
     * @param array<string, mixed> $options
     * @phpstan-param QueryOptions $options
     * @return int
     */
    public function queryScalarInt($query, $options = array()): int {
        $result = $this->queryAndGetResults($query, $options);
        $rows = isset($result['rows']) && is_array($result['rows']) ? $result['rows'] : array();
        if (empty($rows) || !is_array($rows[0])) {
            return 0;
        }
        $first = reset($rows[0]);
        return is_scalar($first) ? (int)$first : 0;
    }

    /**
     * @param string $query
     * @param array<string, mixed> $options
     * @phpstan-param QueryOptions $options
     * @return array<string, mixed>
     */
    public function queryAndGetResults($query, $options = array(), bool $skipMutationReplay = false): array {
        global $wpdb;

        $preflight = $this->queryDiagnostics->beginQueryPreflight(
            is_string($query) ? $query : '',
            $wpdb ?? null
        );
        try {
            $this->core->connectionManager()->ensureConnection($preflight);

            $options = $this->normalizeQueryOptions($options);
            $resultType = $this->normalizeResultType($options['result_type']);
            $this->currentResultType = $resultType;

            // wpdb unavailable: degrade to an empty result rather than crashing on
            // method_exists(null, ...) or null->method() downstream. Happens in
            // very early-life code paths (fresh-install background workers reaching
            // the DAO before WordPress has populated $wpdb, CLI bootstrap, unit
            // tests that exercise the suggestion pipeline without a real wpdb).
            //
            // "Unavailable" is not just null: an object that is not a real wpdb --
            // one missing prepare()/get_results()/query() -- is equally unusable and
            // must degrade the same way instead of fataling with
            // "Call to undefined method ...::prepare()" inside prepareQueryParameters()
            // / executeWpdbQuery(). This mirrors the method_exists() guard already
            // used for suppress_errors() below.
            //
            // The DAO result contract (last_error populated, rows as an empty array)
            // is preserved so queryAndGetResults remains the centralized
            // graceful-degradation seam (Defensive Coding #2/#11).
            if (!$this->wpdbCanRunQueries($wpdb)) {
                $preflight->complete();
                return array(
                    'rows' => array(),
                    'rows_affected' => 0,
                    'last_error' => 'wpdb unavailable',
                    'query_succeeded' => false,
                    'query_rows_affected' => null,
                    'elapsed_time' => 0.0,
                );
            }

            $ignoreErrorStrings = $this->normalizeIgnoreErrorStrings($options['ignore_errors']);
            $queryParameters = is_array($options['query_params']) ? $options['query_params'] : array();

            $query = $preflight->trace(
                ABJ404_Solution_DatabaseQueryPreflightTracer::PARAMETER_PREPARATION,
                function () use ($query, $queryParameters): string {
                    $replacedQuery = $this->core->doTableNameReplacements($query);
                    return $this->prepareQueryParameters($replacedQuery, $queryParameters);
                },
                array('fields' => array('parameter_count' => count($queryParameters)))
            );

            $timeout = $options['timeout'] ?? null;
            if ($timeout !== null && !$timeout instanceof ABJ404_Solution_StatementTimeout) {
                throw new InvalidArgumentException('The SQL timeout option requires a StatementTimeout.');
            }
            $timeoutSeconds = $timeout !== null ? $timeout->seconds() : ABJ404_Solution_StatementTimeout::DEFAULT_SECONDS;
            $query = $preflight->trace(
                ABJ404_Solution_DatabaseQueryPreflightTracer::TIMEOUT_POLICY,
                function () use ($query, $timeout, $preflight): string {
                    $timedQuery = $this->core->queryTimeoutManager()->applyQueryTimeout(
                        $query,
                        $timeout,
                        $preflight
                    );
                    $this->queryDiagnostics->recordAjaxTimeoutMode($timedQuery);
                    return $timedQuery;
                },
                array(
                    'fields' => array('timeout_s' => $timeoutSeconds),
                    'result_fields' => static fn(string $timedQuery): array => array(
                        'timeout_mode' => ABJ404_Solution_DatabaseQueryTimeoutManager::mentionsStatementLimit($timedQuery)
                            ? 'wrapped' : 'unwrapped',
                    ),
                )
            );

            $preflight->trace(
                ABJ404_Solution_DatabaseQueryPreflightTracer::DIAGNOSTIC_LATENCY,
                function (): void {
                    $this->queryDiagnostics->applyDiagnosticLatencyIfConfigured();
                }
            );
            $producesRows = $preflight->trace(
                ABJ404_Solution_DatabaseQueryPreflightTracer::RESULT_SHAPE_DETECTION,
                fn(): bool => $this->core->queryTimeoutManager()->queryProducesResultRows($query),
                array(
                    'result_fields' => static fn(bool $rows): array => array(
                        'result_shape' => $rows ? 'rows' : 'mutation',
                    ),
                )
            );
            $preflight->complete();
        } catch (Throwable $e) {
            $preflight->complete('failed', $e);
            throw $e;
        }

        // Announced before the timer starts, and therefore before the query
        // can block: a stalled statement leaves this record as the last thing
        // on disk, which is what names the SQL shape that hung.
        $failureIdentity = $this->queryDiagnostics->beginFailureQuery($query, $timeoutSeconds);
        $queryIdentity = $this->queryDiagnostics->recordQueryTimelineStart(
            $query,
            $timeoutSeconds,
            $preflight->preflightId()
        );
        $recoveryTracer = ABJ404_Solution_DatabaseQueryRecoveryTracer::begin(
            $queryIdentity
        );

        $timer = new ABJ404_Solution_Timer();

        // wpdb::print_error() calls error_log() after recording the driver's
        // last_error. The scope keeps the core printer quiet for this whole
        // attempt, retries and repairs included, where that function is
        // unavailable or the caller asked for no error logging, so the plugin
        // harvests and reports the SQL error itself. The finally block hands the
        // connection back with the flag it had even when recovery throws.
        $printerScope = ABJ404_Solution_DatabaseDriverCall::suppressPrinter($wpdb, !$options['log_errors']);
        $result = array();
        try {
            try {
                if ($queryIdentity === null) {
                    $result = $this->executeWpdbQuery($query, $resultType, $producesRows, $skipMutationReplay);
                } else {
                    $result = ABJ404_Solution_DatabaseQueryFilterTracer::trace(
                        $queryIdentity,
                        fn(): array => $this->executeWpdbQuery($query, $resultType, $producesRows, $skipMutationReplay)
                    );
                }
            } catch (Throwable $e) {
                $this->queryDiagnostics->finishFailureQuery($failureIdentity, array(), true);
                $recoveryTracer->recordFirstDriverReturn('failed', $e);
                $recoveryTracer->startRecovery();
                $recoveryTracer->completeRecovery('failed', $e);
                $result['elapsed_time'] = $timer->stop();
                $this->queryDiagnostics->recordQueryTimelineEnd(((float)$result['elapsed_time']) * 1000.0);
                $this->core->sqlErrorReporter()->logSqlThrowable($query, $e, $options, $producesRows);
                throw $e;
            }
            // Preserve the first-attempt duration for the observed-error log while
            // keeping the timer running through every retry/recovery branch below.
            $result['elapsed_time'] = $timer->getElapsedTime();
            $this->queryDiagnostics->finishFailureQuery($failureIdentity, $result);
            $recoveryTracer->recordFirstDriverReturn();
            $recoveryTracer->startRecovery();
            $lastErrorForObservedLog = is_string($result['last_error'] ?? null) ? $result['last_error'] : '';
            $retryDecision = $this->queryRecoveryPolicy->classifyRetry($lastErrorForObservedLog);
            if ($lastErrorForObservedLog === ''
                || $retryDecision['strategy'] === ABJ404_Solution_DatabaseInfrastructureErrorTaxonomy::QUERY_RETRY_NONE) {
                $this->core->sqlErrorReporter()->logObservedSqlError($query, $result, $options, $producesRows);
            }

            if ($producesRows && !is_array($result['rows'])) {
                $this->queryDiagnostics->logMalformedRowsIfNeeded($query, $result['rows']);
            }

            $queryForBudget = $query;
            if (!$skipMutationReplay) {
                $producesRows = $this->queryRecoveryPolicy->recoverQueryResult(
                    $query, $result, $options, $resultType, $producesRows, $timeoutSeconds, $recoveryTracer
                );
            }

            $result['elapsed_time'] = $timer->stop();
            $this->queryDiagnostics->finishFailureQuery($failureIdentity, $result);
            $elapsedMs = ((float)$result['elapsed_time']) * 1000.0;
            $this->queryDiagnostics->recordQueryTimelineEnd($elapsedMs);
            $this->queryDiagnostics->recordQueryBudgetIfEnabled($queryForBudget, $elapsedMs, $timeoutSeconds);
        } finally {
            ABJ404_Solution_DatabaseDriverCall::restorePrinter($wpdb, $printerScope);
        }

        $this->core->sqlErrorReporter()->handleFinalSqlErrorReporting(
            $query,
            $result,
            $options,
            $ignoreErrorStrings,
            $timer,
            $recoveryTracer
        );
        $recoveryTracer->completeRecovery();

        return $result;
    }

    /** Preserve the first mutation receipt, including an uncertain outcome.
     * @param array<int, mixed> $params
     * @return array<string, mixed>
     */
    public function queryMutationOnce(string $query, array $params): array {
        return $this->queryAndGetResults($query, array('query_params' => $params), true);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function normalizeQueryOptions(array $options): array {
        return array_merge(array(
            'log_errors' => true,
            'log_too_slow' => true,
            'ignore_errors' => array(),
            'query_params' => array(),
            'skip_repair' => false,
            'result_type' => ARRAY_A,
        ), $options);
    }

    /**
     * @param mixed $resultType
     * @return 'OBJECT'|'ARRAY_A'
     */
    private function normalizeResultType($resultType): string {
        return $resultType === OBJECT ? OBJECT : ARRAY_A;
    }

    /**
     * @param mixed $ignoreErrors
     * @return array<int|string, string>
     */
    private function normalizeIgnoreErrorStrings($ignoreErrors): array {
        return is_array($ignoreErrors) ? array_filter($ignoreErrors, 'is_string') : array();
    }

    /**
     * Whether $wpdb is a usable query object for this executor's needs.
     *
     * A usable wpdb must be able to bind parameters (prepare()) and run at
     * least one kind of statement (get_results() for SELECTs, query() for
     * everything else). A non-object (null during early boot / CLI) -- or an
     * object that is not a real wpdb and cannot answer those calls -- must
     * degrade to the empty-result contract rather than fatal with
     * "Call to undefined method ...". A real wpdb (and every db drop-in:
     * HyperDB, LudicrousDB, ...) implements all of these, so this is a no-op on
     * a live site and only changes behavior for a malformed $wpdb.
     *
     * We require prepare() plus *either* read method rather than all three so a
     * legitimate read-only double (a wpdb that only ever runs SELECTs through
     * this executor) is not rejected, while a bare foreign object with none of
     * them still is.
     *
     * Uses is_callable() rather than method_exists() so it also accepts test
     * doubles that route methods through __call() (e.g. Mockery wpdb mocks),
     * while still rejecting a bare object that has neither the methods nor a
     * __call() handler.
     *
     * @param mixed $wpdb
     * @return bool
     */
    private function wpdbCanRunQueries($wpdb): bool {
        return is_object($wpdb)
            && is_callable(array($wpdb, 'prepare'))
            && (is_callable(array($wpdb, 'get_results')) || is_callable(array($wpdb, 'query')));
    }

    /**
     * @param string $query
     * @param array<int|string, mixed> $queryParameters
     * @return string
     */
    private function prepareQueryParameters(string $query, array $queryParameters): string {
        if (empty($queryParameters)) {
            return $query;
        }

        global $wpdb;
        // The statement is a template loaded from includes/sql or written as a literal with placeholders
        // by the caller; this executor is the one place such a template meets its values. The connection
        // is held under its own name, as the shared package does for the same job (OptionRow).
        /** @var wpdb $connection */
        $connection = $wpdb;
        /** @var literal-string $queryLiteral */
        $queryLiteral = $query;
        $orderedParameters = array_values($queryParameters);
        try {
            $preparedResult = call_user_func_array(array($connection, 'prepare'), array_merge(array($queryLiteral), $orderedParameters));
            return is_string($preparedResult) ? $preparedResult : $queryLiteral;
        } catch (Throwable $t) {
            $this->logger->warnCaught('wpdb prepare variadic call failed; retrying with array parameters.', $t);
            $preparedFallback = $connection->prepare($queryLiteral, $orderedParameters);
            return $preparedFallback !== null ? $preparedFallback : $queryLiteral;
        }
    }

    /**
     * Execute and harvest one prepared query attempt, including recovery retries.
     * Does not re-enter preparation, diagnostics, or the recovery policy.
     *
     * This is the one place a pipeline statement reaches wpdb: the first attempt
     * and every recovery retry (DatabaseQueryRecoveryPolicy, the SET STATEMENT
     * fallback in DatabaseQueryTimeoutManager) run here, so a statement that can
     * wait for a metadata lock is bounded on every attempt, not only the first.
     *
     * @internal Shared by retry paths so their metadata-lock policy cannot drift.
     * @param string $query
     * @param 'OBJECT'|'OBJECT_K'|'ARRAY_A'|'ARRAY_N' $resultType
     * @param bool $producesRows
     * @return array<string, mixed>
     */
    public function executeWpdbQuery(string $query, string $resultType, bool $producesRows, bool $captureConnection = false): array {
        global $wpdb;
        if ($this->queryCanWaitForMetadataLock($query)) {
            $operationResult = array();
            $guarded = $this->metadataLockWaitGuard->runWithBoundedWait($wpdb, array(
                'description' => 'executing a schema or metadata statement through the database query pipeline',
                'operation' => function () use ($wpdb, $query, $resultType, $producesRows, &$operationResult) {
                    if ($producesRows) {
                        $driverResult = ABJ404_Solution_DatabaseDriverCall::getResults($wpdb, $query, $resultType);
                    } else {
                        $driverResult = ABJ404_Solution_DatabaseDriverCall::query($wpdb, $query);
                    }
                    $operationResult = array(
                        'rows' => $producesRows ? $driverResult : array(),
                    );
                    // Snapshot the mutable wpdb envelope while the guarded
                    // operation is still current; restoration may issue
                    // session SQL on a drop-in connection.
                    $this->resultHarvester->harvestWpdbResult($operationResult, $driverResult, $producesRows);
                    return $operationResult;
                },
            ));
            if ($guarded['status'] === 'completed') {
                return $operationResult;
            }
            $guardedRows = isset($guarded['value']) && is_array($guarded['value'])
                ? $guarded['value'] : array();
            return array(
                'rows' => $producesRows ? $guardedRows : array(),
                'last_error' => isset($guarded['error']) && is_string($guarded['error'])
                    ? $guarded['error'] : '',
                'last_result' => array(),
                'rows_affected' => 0,
                'insert_id' => 0,
                'query_succeeded' => false,
                'query_rows_affected' => null,
            );
        } else if ($producesRows) {
            $driverResult = ABJ404_Solution_DatabaseDriverCall::getResults($wpdb, $query, $resultType);
            $result = array('rows' => $driverResult);
        } else {
            $driverResult = ABJ404_Solution_DatabaseDriverCall::query($wpdb, $query);
            $result = array('rows' => array());
        }
        if ($captureConnection) {
            $result['query_connection'] = $wpdb->dbh ?? $wpdb->pdo ?? null;
        }
        // Snapshot wpdb synchronously before any diagnostic write, hook
        // restoration, or logger can issue a nested query and overwrite its
        // mutable result properties.
        $this->resultHarvester->harvestWpdbResult($result, $driverResult, $producesRows);
        return $result;
    }

    /**
     * DDL, table maintenance, and metadata inspection take metadata locks.
     * Bound these uncommon statements without adding two session SETs to
     * every ordinary frontend SELECT/INSERT/UPDATE.
     *
     * Table maintenance (ANALYZE, OPTIMIZE, REPAIR, CHECK, CHECKSUM, FLUSH) is
     * listed because MySQL has no per-statement timeout for it
     * (DatabaseQueryTimeoutManager::applyStatementTimeout returns the query
     * unchanged there) and its default lock_wait_timeout is one year, so this
     * guard is the only thing that keeps a contended maintenance statement
     * from holding the worker.
     */
    private function queryCanWaitForMetadataLock(string $query): bool {
        return in_array($this->core->queryTimeoutManager()->queryStatementCommand($query), array(
            'ALTER', 'CREATE', 'DROP', 'RENAME', 'TRUNCATE', 'SHOW', 'DESCRIBE', 'DESC', 'LOCK',
            'ANALYZE', 'OPTIMIZE', 'REPAIR', 'CHECK', 'CHECKSUM', 'FLUSH', 'EXPLAIN',
        ), true);
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseQueryExecutor::class);
}
