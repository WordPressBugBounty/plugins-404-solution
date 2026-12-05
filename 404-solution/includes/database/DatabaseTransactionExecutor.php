<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/../core/DatabaseMetadataLockWaitGuard.php';
require_once __DIR__ . '/DatabaseMutationFailedException.php';
require_once __DIR__ . '/DatabaseStatementGroupTransaction.php';
require_once __DIR__ . '/DatabaseTransactionConnection.php';

/**
 * Owns transaction lifecycle while DatabaseTransactionConnection owns the
 * session: every statement goes through that connection, which runs it with
 * wpdb::query() and refuses to continue once wpdb has reconnected to another
 * session mid-transaction.
 *
 * Grouped write statements (executeAsTransaction) are delegated to
 * ABJ_404_Solution_DatabaseStatementGroupTransaction; this class keeps the
 * connection scope, the SERIALIZABLE callback lifecycle and the post-commit
 * completions.
 *
 * @phpstan-import-type NativeResult from ABJ_404_Solution_DatabaseTransactionConnection
 * @phpstan-type MutationRequest array{
 *     sql:string,
 *     params:array<int,mixed>,
 *     description:string
 * }
 */
class ABJ_404_Solution_DatabaseTransactionExecutor {

    /** @var ABJ_404_Solution_DatabaseCore */
    private $core;

    /** @var ABJ_404_Solution_Logging */
    private $logger;

    /** @var ABJ_404_Solution_DatabaseMetadataLockWaitGuard */
    private $metadataLockWaitGuard;

    /** @var ABJ_404_Solution_DatabaseStatementGroupTransaction */
    private $statementGroupTransaction;

    /** @var ABJ_404_Solution_DatabaseTransactionConnection|null */
    private $connection;

    /** @var wpdb|null The wpdb envelope the current connection runs on. */
    private $wpdbHandle;

    /** @var ABJ_404_Solution_DatabaseTransactionConnection|null */
    private $serializableConnection;

    /** @var array<int,callable():void> Completion callbacks waiting for commit. */
    private $postCommitOperations = array();

    private const SERIALIZABLE_STATE_IDLE = 'idle';
    private const SERIALIZABLE_STATE_SETUP = 'setup';
    private const SERIALIZABLE_STATE_ACTIVE = 'active';
    private const SERIALIZABLE_STATE_COMMITTING = 'committing';
    private const SERIALIZABLE_STATE_COMMITTED = 'committed';
    private const SERIALIZABLE_STATE_ROLLED_BACK_STATEMENT = 'rolled_back_statement_failure';
    private const SERIALIZABLE_STATE_ROLLED_BACK_COMMIT = 'rolled_back_commit_failure';
    private const SERIALIZABLE_STATE_CLEANUP_FAILED = 'cleanup_failed';
    private const SERIALIZABLE_STATE_SETUP_FAILED = 'setup_failed';
    private const SERIALIZABLE_STATE_AMBIENT_REFUSED = 'ambient_refused';

    /** @var string Discriminated lifecycle state for the current logical attempt. */
    private $serializableState = self::SERIALIZABLE_STATE_IDLE;

    /**
     * @param ABJ_404_Solution_Logging $logger
     */
    public function __construct(ABJ_404_Solution_DatabaseCore $core, $logger) {
        $this->core = $core;
        $this->logger = $logger;
        $this->metadataLockWaitGuard = new ABJ_404_Solution_DatabaseMetadataLockWaitGuard($logger);
        $this->statementGroupTransaction = new ABJ_404_Solution_DatabaseStatementGroupTransaction($core, $logger);
        $this->connection = null;
        $this->wpdbHandle = null;
        $this->serializableConnection = null;
        $this->postCommitOperations = array();
    }

    /** @param array<int,string> $statementArray */
    public function executeAsTransaction(array $statementArray): void {
        $this->withConnectionScope(function ($connection) use ($statementArray): void {
            $this->statementGroupTransaction->run($connection, $statementArray);
        });
    }

    /** True only when the database session currently has a caller transaction. */
    public function hasActiveTransaction(): bool {
        return $this->withConnectionScope(function ($connection): bool {
            return $connection->hasActiveTransaction();
        });
    }

    /**
     * Run a completion callback only after the current owned SERIALIZABLE
     * transaction has committed. Outside that scope, preserve the ordinary
     * immediate-completion behavior.
     *
     * @param callable():void $operation
     * @return void
     */
    public function afterCommit(callable $operation): void {
        if ($this->serializableConnection !== null) {
            $this->postCommitOperations[] = $operation;
            return;
        }
        $operation();
    }

    /**
     * Run one callback in a new SERIALIZABLE transaction on the captured
     * database session. The callback is never retried: it may have completion
     * effects. Cleanup precedes propagation and logging/classification.
     *
     * @template T
     * @param callable(ABJ_404_Solution_DatabaseTransactionConnection):T $operation
     * @return T
     */
    public function runSerializableTransaction(callable $operation) {
        if ($this->serializableConnection !== null) {
            $nested = $this->typedFailure(
                ABJ_404_Solution_DatabaseMutationFailedException::AMBIENT_TRANSACTION,
                'A SERIALIZABLE transaction is already owned by this executor.',
                null
            );
            throw $nested;
        }

        // Reset before binding/probing the session or entering the metadata
        // guard. A prior rolled-back attempt must never authorize this one.
        $this->serializableState = self::SERIALIZABLE_STATE_SETUP;

        return $this->withConnectionScope(function ($connection) use ($operation) {
            if ($connection->hasActiveTransaction()) {
                $this->serializableState = self::SERIALIZABLE_STATE_AMBIENT_REFUSED;
                $ambient = $this->typedFailure(
                    ABJ_404_Solution_DatabaseMutationFailedException::AMBIENT_TRANSACTION,
                    'A caller-owned transaction is already active; SERIALIZABLE work was not attempted.',
                    null
                );
                throw $ambient;
            }
            $wpdb = $this->requireWpdbHandle();
            $guarded = $this->metadataLockWaitGuard->runWithBoundedWait($wpdb, array(
                'description' => 'SERIALIZABLE transaction',
                'operation' => function () use ($connection, $operation) {
                    return $this->runOwnedSerializableScope($connection, $operation);
                },
            ));
            if ($guarded['status'] !== 'completed') {
                $this->serializableState = self::SERIALIZABLE_STATE_SETUP_FAILED;
                $unguarded = $this->typedFailure(
                    ABJ_404_Solution_DatabaseMutationFailedException::SETUP_FAILED,
                    $guarded['error'] !== '' ? $guarded['error'] : 'Could not establish a bounded metadata-lock timeout.',
                    $guarded['cause'] instanceof Throwable ? $guarded['cause'] : null
                );
                throw $unguarded;
            }
            return $guarded['value'];
        });
    }

    /**
     * @template T
     * @param ABJ_404_Solution_DatabaseTransactionConnection $connection
     * @param callable(ABJ_404_Solution_DatabaseTransactionConnection):T $operation
     * @return T
     */
    private function runOwnedSerializableScope(ABJ_404_Solution_DatabaseTransactionConnection $connection, callable $operation) {
        $postCommitOperations = array();
        $this->postCommitOperations = array();
        try {
            // SET TRANSACTION changes only the next transaction on this
            // session; the connection refuses every statement once wpdb has
            // moved to another session, so the work cannot be replayed there.
            $connection->runSetupStatement('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
            $connection->runSetupStatement('START TRANSACTION');
            $this->serializableState = self::SERIALIZABLE_STATE_ACTIVE;
            $this->serializableConnection = $connection;
            $value = call_user_func($operation, $connection);
            $this->serializableState = self::SERIALIZABLE_STATE_COMMITTING;
            $commit = $connection->execute('COMMIT');
            if (!$commit['query_succeeded'] || $commit['last_error'] !== '') {
                $commitRefused = $this->typedFailure(
                    ABJ_404_Solution_DatabaseMutationFailedException::STATEMENT_REFUSED,
                    $commit['last_error'] !== '' ? $commit['last_error'] : 'Database refused COMMIT.',
                    $commit['cause'] instanceof Throwable ? $commit['cause'] : null
                );
                throw $commitRefused;
            }
            $this->serializableState = self::SERIALIZABLE_STATE_COMMITTED;
            $this->serializableConnection = null;
            $postCommitOperations = $this->postCommitOperations;
            $this->postCommitOperations = array();
        } catch (Throwable $failure) {
            $this->postCommitOperations = array();
            $stateBeforeCleanup = $this->serializableState;
            $ownsActiveTransaction = $stateBeforeCleanup === self::SERIALIZABLE_STATE_ACTIVE
                || $stateBeforeCleanup === self::SERIALIZABLE_STATE_COMMITTING;
            $cleanupFailure = $ownsActiveTransaction ? $connection->rollbackOwned() : null;
            if ($ownsActiveTransaction) {
                if ($cleanupFailure !== null) {
                    $this->serializableState = self::SERIALIZABLE_STATE_CLEANUP_FAILED;
                } elseif ($stateBeforeCleanup === self::SERIALIZABLE_STATE_ACTIVE) {
                    $this->serializableState = self::SERIALIZABLE_STATE_ROLLED_BACK_STATEMENT;
                } else {
                    $this->serializableState = self::SERIALIZABLE_STATE_ROLLED_BACK_COMMIT;
                }
            } else {
                $this->serializableState = self::SERIALIZABLE_STATE_SETUP_FAILED;
            }
            $this->serializableConnection = null;
            $message = $this->databaseError($failure);
            if ($cleanupFailure !== null) {
                $message .= '; transaction cleanup failed: ' . $this->databaseError($cleanupFailure);
            }
            try {
                $connection->restoreLastError($message);
            } catch (Throwable $restoreFailure) {
                $this->serializableState = self::SERIALIZABLE_STATE_CLEANUP_FAILED;
                $unrestored = $this->typedFailure(
                    ABJ_404_Solution_DatabaseMutationFailedException::SETUP_FAILED,
                    $message . '; last_error restoration failed: ' . $this->databaseError($restoreFailure),
                    $failure
                );
                throw $unrestored;
            }
            if ($cleanupFailure !== null) {
                $uncleaned = $this->typedFailure(
                    ABJ_404_Solution_DatabaseMutationFailedException::STATEMENT_REFUSED,
                    $message,
                    $failure
                );
                throw $uncleaned;
            }
            throw $failure;
        }
        $this->runPostCommitOperations($postCommitOperations);
        return $value;
    }

    /**
     * Execute every committed-scope completion and preserve every failure.
     * A callback failure cannot roll back or authorize a database retry.
     *
     * @param array<int,callable():void> $operations
     * @return void
     * @throws ABJ_404_Solution_DatabaseMutationFailedException
     */
    private function runPostCommitOperations(array $operations): void {
        $failures = array();
        $firstFailure = null;
        foreach ($operations as $index => $operation) {
            try {
                $operation();
            } catch (Throwable $failure) {
                if ($firstFailure === null) {
                    $firstFailure = $failure;
                }
                $failures[] = array(
                    'index' => $index,
                    'class' => get_class($failure),
                    'code' => $failure->getCode(),
                    'message' => $failure->getMessage(),
                    'cause' => $failure,
                );
            }
        }
        if ($failures === array()) {
            return;
        }
        $summary = 'Transaction COMMITTED; post-commit completion failed: ' . implode('; ', array_map(static function (array $failure): string {
            return '#' . $failure['index'] . ' ' . $failure['class'] . ' (code '
                . $failure['code'] . '): ' . $failure['message'];
        }, $failures));
        $completionFailed = new ABJ_404_Solution_DatabaseMutationFailedException(
            ABJ_404_Solution_DatabaseMutationFailedException::POST_COMMIT_FAILED,
            \esc_html($summary),
            $firstFailure,
            array(
                'transaction_state' => self::SERIALIZABLE_STATE_COMMITTED,
                'completion_failures' => $failures,
            )
        );
        throw $completionFailed;
    }

    /**
     * @param MutationRequest $request
     * @return array{rows:array<int,mixed>,last_error:string,last_result:array<int,mixed>,rows_affected:int,insert_id:int}
     */
    public function executeSerializableMutation(array $request): array {
        return $this->withConnectionScope(function () use ($request): array {
            return $this->executeSerializableMutationScoped($request);
        });
    }

    /**
     * @param MutationRequest $request
     * @return array{rows:array<int,mixed>,last_error:string,last_result:array<int,mixed>,rows_affected:int,insert_id:int}
     */
    private function executeSerializableMutationScoped(array $request): array {
        // The DAO prepares against the wpdb envelope this connection runs on;
        // wpdb::query() then removes core's placeholder escapes as usual.
        $wpdb = $this->requireWpdbHandle();
        $prepared = $this->prepareMutation($wpdb, $request['sql'], $request['params']);
        if ($this->serializableConnection !== null) {
            $value = $this->executeMutationOnConnection($this->serializableConnection, $prepared);
            return array(
                'rows' => array_values($value['rows']),
                'last_error' => $value['last_error'],
                'last_result' => array_values($value['last_result']),
                'rows_affected' => (int)$value['rows_affected'],
                'insert_id' => (int)$value['insert_id'],
            );
        }
        // Only a standalone mutation keeps the original three-attempt policy;
        // a nested callback is one atomic operation and is never retried.
        $attempts = 3;
        $attempt = 1;
        while (true) {
            try {
                $value = $this->runSerializableTransaction(function ($connection) use ($prepared) {
                    return $this->executeMutationOnConnection($connection, $prepared);
                });
                if (!is_array($value)) {
                    $invalid = $this->typedFailure(ABJ_404_Solution_DatabaseMutationFailedException::SETUP_FAILED, 'Serializable mutation returned an invalid result.', null);
                    throw $invalid;
                }
                return array(
                    'rows' => array_values($value['rows']),
                    'last_error' => $value['last_error'],
                    'last_result' => array_values($value['last_result']),
                    'rows_affected' => (int)$value['rows_affected'],
                    'insert_id' => (int)$value['insert_id'],
                );
            } catch (Throwable $failure) {
                $retryable = $this->serializableConnection === null
                    && $this->serializableState === self::SERIALIZABLE_STATE_ROLLED_BACK_STATEMENT
                    && $this->isRetryableSerializableFailure($failure);
                if (!$retryable || $attempt >= $attempts) {
                    $refused = $failure instanceof ABJ_404_Solution_DatabaseMutationFailedException
                        ? $failure
                        : $this->typedFailure(ABJ_404_Solution_DatabaseMutationFailedException::STATEMENT_REFUSED, $this->databaseError($failure), $failure);
                    if ($this->serializableConnection === null) {
                        $this->reportRefusedMutation($refused, $request['description']);
                    }
                    throw $refused;
                }
                $attempt++;
                usleep(100000 + random_int(0, 200000));
            }
        }
    }

    /**
     * wpdb reports a failed statement by its text only (last_error), so a
     * deadlock (1213) or lock wait timeout (1205) is recognized by the
     * server's wording, read raw, never from an escaped message.
     */
    private function isRetryableSerializableFailure(Throwable $failure): bool {
        return $this->core->errorClassifier()->isDeadlockOrLockTimeoutError($this->databaseError($failure));
    }

    /**
     * The database's own text for a failure: the raw database_error a
     * mutation failure carries beside its escaped message, or the message of
     * any other Throwable.
     */
    private function databaseError(Throwable $failure): string {
        if ($failure instanceof ABJ_404_Solution_DatabaseMutationFailedException) {
            $context = $failure->getContext();
            if (isset($context['database_error']) && is_string($context['database_error'])) {
                return $context['database_error'];
            }
        }
        return $failure->getMessage();
    }

    /**
     * @param ABJ_404_Solution_DatabaseTransactionConnection $connection
     * @return NativeResult
     */
    private function executeMutationOnConnection(ABJ_404_Solution_DatabaseTransactionConnection $connection, string $statement): array {
        $result = $connection->execute($statement);
        if (!$result['query_succeeded'] || $result['last_error'] !== '') {
            $refused = $this->typedFailure(
                ABJ_404_Solution_DatabaseMutationFailedException::STATEMENT_REFUSED,
                $result['last_error'] !== '' ? $result['last_error'] : 'Database mutation failed.',
                $result['cause'] instanceof Throwable ? $result['cause'] : null
            );
            throw $refused;
        }
        return $result;
    }

    /**
     * @param wpdb $wpdb
     * @param array<int,mixed> $params
     */
    private function prepareMutation(object $wpdb, string $sql, array $params): string {
        if (empty($params)) {
            return $sql;
        }
        $prepared = call_user_func_array(array($wpdb, 'prepare'), array_merge(array($sql), array_values($params)));
        if (!is_string($prepared) || $prepared === '') {
            throw new ABJ_404_Solution_StatementPreparationException('the serializable mutation');
        }
        return $prepared;
    }

    /**
     * The connection validates a WordPress-compatible envelope by capability;
     * compatible drop-ins and adapters need not inherit the nominal wpdb class.
     *
     * @return wpdb WordPress-compatible envelope for the shared metadata guard.
     * @throws ABJ_404_Solution_DatabaseMutationFailedException
     */
    private function requireWpdbHandle(): object {
        if ($this->wpdbHandle === null || !is_object($this->wpdbHandle)) {
            $unavailable = $this->typedFailure(
                ABJ_404_Solution_DatabaseMutationFailedException::SETUP_FAILED,
                'The pinned WordPress database envelope is unavailable.',
                null
            );
            throw $unavailable;
        }
        return $this->wpdbHandle;
    }

    private function reportRefusedMutation(ABJ_404_Solution_DatabaseMutationFailedException $refused, string $description): void {
        if ($refused->getFailureCode() === ABJ_404_Solution_DatabaseMutationFailedException::AMBIENT_TRANSACTION) {
            return;
        }
        // Setup/probe and cleanup failures do not prove ownership. Never run
        // an infrastructure repair that could implicitly commit a caller's
        // transaction while the session's transaction scope is unknown.
        if ($refused->getFailureCode() !== ABJ_404_Solution_DatabaseMutationFailedException::STATEMENT_REFUSED
            || $this->serializableState !== self::SERIALIZABLE_STATE_ROLLED_BACK_STATEMENT) {
            $this->logger->warn('Database setup or cleanup refusal for ' . $description . ': ' . $this->databaseError($refused));
            return;
        }
        $databaseError = $this->databaseError($refused);
        if (!$this->core->errorClassifier()->classifyAndHandleInfrastructureError($databaseError)) {
            $this->logger->errorMessage('Error ' . $description . ': ' . $databaseError);
        }
    }

    /**
     * @template T
     * @param callable(ABJ_404_Solution_DatabaseTransactionConnection):T $operation
     * @return T
     */
    private function withConnectionScope(callable $operation) {
        if ($this->connection !== null) {
            return call_user_func($operation, $this->connection);
        }
        global $wpdb;
        $this->wpdbHandle = $wpdb;
        $this->connection = new ABJ_404_Solution_DatabaseTransactionConnection($wpdb);
        try {
            return call_user_func($operation, $this->connection);
        } finally {
            if ($this->serializableConnection === null) {
                $this->connection = null;
                $this->wpdbHandle = null;
            }
        }
    }

    /**
     * The message is escaped for output; the database's own text stays
     * readable for classification and logs in the context's database_error.
     */
    private function typedFailure(string $code, string $databaseError, ?Throwable $cause): ABJ_404_Solution_DatabaseMutationFailedException {
        return new ABJ_404_Solution_DatabaseMutationFailedException(
            $code,
            \esc_html($databaseError),
            $cause,
            array('database_error' => $databaseError)
        );
    }
}
