<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/PhpErrorLogFallback.php';
require_once __DIR__ . '/DatabaseDriverCall.php';
require_once __DIR__ . '/../database/DatabaseEngineProfile.php';

/**
 * Bounds one metadata-lock-sensitive operation without changing the session's
 * lasting configuration or wpdb's mutable result envelope.
 *
 * MySQL's lock_wait_timeout defaults to 31,536,000 seconds. Unlike
 * innodb_lock_wait_timeout, it governs metadata locks, so even a normally fast
 * SHOW COLUMNS, ALTER TABLE, or INSERT into a table being altered can otherwise
 * hold a PHP request for effectively a year.
 *
 * The temporary session setting is written and restored through wpdb's public
 * query() method, on the one connection wpdb owns, so the guarded statement
 * and its bound always share a session. wpdb records every statement it runs
 * in last_error, last_query, last_result, rows_affected, insert_id and
 * num_rows, so the restore runs inside DatabaseDriverCall::preservingResult():
 * callers read the guarded operation's own outcome, never the bookkeeping
 * statement's.
 *
 * An engine without lock_wait_timeout (MySQL before 5.5.3, MariaDB before 5.5) has no metadata-lock wait to
 * bound, and on it the statement has always waited the way that engine waits. The guard then runs the
 * operation as it is: refusing to run it would refuse the user's work on every server WordPress 5.0 accepts.
 * The engine profile says so from the version banner; a server whose banner promised the variable and then
 * refused it as unknown is treated the same way, from its own answer.
 */
final class ABJ404_Solution_DatabaseMetadataLockWaitGuard {

    private const MAX_WAIT_SECONDS = 5;

    /** @var int Distinguishes nested guarded operations on one connection. */
    private static $nextSavedVariableId = 1;

    /** @var ABJ404_Solution_Logging|(callable(): (ABJ404_Solution_Logging|null))|null */
    private $logger;

    /**
     * @param ABJ404_Solution_Logging|(callable(): (ABJ404_Solution_Logging|null))|null $logger
     */
    public function __construct($logger = null) {
        $this->logger = $logger;
    }

    /**
     * @param object $wpdb Active WordPress database handle or compatible drop-in.
     * @param array{description: string, operation: callable(): mixed} $request
     * @return array{status: 'completed'|'setup_failed', value: mixed, error: string, cause:Throwable|null}
     */
    public function runWithBoundedWait($wpdb, array $request): array {
        $description = $request['description'];
        $operation = $request['operation'];

        // is_callable, not method_exists: a drop-in that wraps the connection
        // and forwards query() through __call can run queries too.
        if (!is_object($wpdb) || !is_callable(array($wpdb, 'query'))) {
            $error = 'No database handle that can run queries is available.';
            $this->warnSetupFailure($description, $error);
            return array('status' => 'setup_failed', 'value' => null, 'error' => $error, 'cause' => null);
        }

        if (!ABJ404_Solution_DatabaseEngineProfile::forConnection($wpdb)->hasMetadataLockTimeout()) {
            return $this->runUnbounded($wpdb, $operation);
        }

        $savedVariable = '@abj404_saved_lock_wait_timeout_' . self::$nextSavedVariableId++;
        // One round trip saves the session's own value and lowers it. LEAST keeps
        // an existing stricter host policy rather than widening it to the plugin
        // ceiling. Both assignments read the value from before the statement, so
        // the order the server applies them in does not matter, and the
        // @@SESSION. prefix scopes only the one system variable it names: a bare
        // SESSION keyword would carry rightward onto later items, which is not
        // meaningful for a user variable. Each guarded operation costs two round
        // trips instead of four, and on a loaded host a round trip is the
        // expensive part (a 9-test fixture file issued 3,460 guarded statements
        // and 13,840 of the 24,731 statements it ran were this bookkeeping).
        $setup = $this->runSessionStatement(
            $wpdb,
            'SET ' . $savedVariable . ' = @@SESSION.lock_wait_timeout, '
            . '@@SESSION.lock_wait_timeout = CAST(LEAST(@@SESSION.lock_wait_timeout, '
            . self::MAX_WAIT_SECONDS . ') AS UNSIGNED)'
        );
        if (!$setup['success'] && stripos($setup['error'], "unknown system variable 'lock_wait_timeout'") !== false) {
            // The banner promised lock_wait_timeout and the server says it has none: nothing was set, so there
            // is nothing to restore; run as the engine runs it.
            return $this->runUnbounded($wpdb, $operation);
        }
        if (!$setup['success']) {
            $this->clearSavedVariable($wpdb, $savedVariable, $description);
            $this->warnSetupFailure($description, $setup['error']);
            // The clear above is a statement of its own: leave wpdb reporting the
            // refused setup, which is what the caller is about to read.
            ABJ404_Solution_DatabaseDriverCall::setLastError($wpdb, $setup['error']);
            return array('status' => 'setup_failed', 'value' => null, 'error' => $setup['error'], 'cause' => $setup['cause'] ?? null);
        }
        // The handle the bound was applied to. A reconnect inside the operation
        // replaces it, and the new session never saw the bound.
        $boundHandle = $this->handleOf($wpdb);

        try {
            $value = $operation();
            $operationError = $this->lastError($wpdb);
        } catch (Throwable $exception) {
            $this->restoreSessionTimeout($wpdb, $savedVariable, $description, $boundHandle);
            throw $exception;
        }

        ABJ404_Solution_DatabaseDriverCall::preservingResult($wpdb,
            function () use ($wpdb, $savedVariable, $description, $boundHandle): void {
                $this->restoreSessionTimeout($wpdb, $savedVariable, $description, $boundHandle);
            });
        return array('status' => 'completed', 'value' => $value, 'error' => $operationError, 'cause' => null);
    }

    /**
     * Run the operation with no bound, on an engine that has no metadata-lock timeout to set.
     *
     * @param object $wpdb
     * @param callable(): mixed $operation
     * @return array{status: 'completed', value: mixed, error: string, cause: null}
     */
    private function runUnbounded($wpdb, callable $operation): array {
        $value = $operation();
        return array('status' => 'completed', 'value' => $value, 'error' => $this->lastError($wpdb), 'cause' => null);
    }

    /**
     * Run one bookkeeping statement through wpdb and report its outcome.
     *
     * The guard reports its own failures through the logger, so core's error
     * printer is silenced for these statements and one failure is one line.
     *
     * @param object $wpdb
     * @return array{success: bool, error: string, cause?:Throwable|null}
     */
    private function runSessionStatement($wpdb, string $sql): array {
        $printerScope = ABJ404_Solution_DatabaseDriverCall::suppressPrinter($wpdb, true);
        try {
            // DAO-bypass-approved: session-variable bookkeeping that must run on the wrapped statement's own connection; queryAndGetResults() runs inside this guard and its reconnect retry would bound a different session.
            $response = ABJ404_Solution_DatabaseDriverCall::query($wpdb, $sql);
        } catch (Throwable $t) {
            return array('success' => false, 'error' => $t->getMessage(), 'cause' => $t);
        } finally {
            ABJ404_Solution_DatabaseDriverCall::restorePrinter($wpdb, $printerScope);
        }
        $error = $this->lastError($wpdb);
        // wpdb::query() returns false for a refused statement and records why in last_error.
        $success = $response !== false && $error === '';
        if (!$success && $error === '') {
            $error = 'The database refused the session statement.';
        }
        return array('success' => $success, 'error' => $error);
    }

    /**
     * Restore the session's own timeout and release the saved value, unless the
     * connection the bound was applied to has been replaced.
     *
     * @param object $wpdb
     * @param mixed $boundHandle
     */
    private function restoreSessionTimeout($wpdb, string $savedVariable, string $description, $boundHandle): void {
        if ($this->handleOf($wpdb) !== $boundHandle) {
            // A reconnect discarded the bounded session together with its saved
            // value; the replacement session runs on the host's own setting.
            return;
        }
        // Restore and release the saved value in one round trip. The server reads
        // every right-hand side before it applies any assignment, so clearing the
        // user variable in the same statement cannot clear it before the restore
        // has read it (verified on MariaDB 11.8.9 and MySQL 26.10.0).
        $restore = $this->runSessionStatement(
            $wpdb,
            'SET @@SESSION.lock_wait_timeout = ' . $savedVariable . ', ' . $savedVariable . ' = NULL'
        );
        if (!$restore['success']) {
            $this->warn(
                'Could not restore the database metadata-lock timeout after ' . $description . '. '
                . 'The connection retains the shorter safety timeout. Database error: '
                . ($restore['error'] !== '' ? $restore['error'] : '(none reported)')
            );
            // The combined statement failed as a whole, so the saved value may
            // still be held; release it separately, best effort.
            $this->clearSavedVariable($wpdb, $savedVariable, $description);
        }
    }

    /** @param object $wpdb */
    private function clearSavedVariable($wpdb, string $savedVariable, string $description): void {
        $clear = $this->runSessionStatement($wpdb, 'SET ' . $savedVariable . ' = NULL');
        if (!$clear['success']) {
            $this->warn(
                'Could not clear the saved metadata-lock timeout variable after ' . $description . '. '
                . 'Database error: ' . ($clear['error'] !== '' ? $clear['error'] : '(none reported)')
            );
        }
    }

    /**
     * The opaque connection object wpdb currently holds. It is compared by
     * identity only: wpdb opens a new object when it reconnects.
     *
     * @param object $wpdb
     * @return mixed
     */
    private function handleOf($wpdb) {
        return $wpdb->dbh ?? null;
    }

    /** @param object $wpdb */
    private function lastError($wpdb): string {
        $error = $wpdb->last_error ?? '';
        return is_scalar($error) ? trim((string)$error) : '';
    }

    private function warnSetupFailure(string $description, string $error): void {
        $this->warn(
            'Could not establish a bounded database metadata-lock timeout before '
            . $description . '; the potentially unbounded operation was not attempted. '
            . 'Database error: ' . ($error !== '' ? $error : '(none reported)')
        );
    }

    private function warn(string $message): void {
        $logger = $this->logger;
        if (is_callable($logger) && (!is_object($logger) || !method_exists($logger, 'warn'))) {
            try {
                $logger = $logger();
            } catch (Throwable $exception) {
                abj404_logPhpFallback(
                    'service-resolution-fallback',
                    $message . ' Logger resolution also failed: ' . $exception->getMessage()
                );
                return;
            }
        }
        if (is_object($logger) && method_exists($logger, 'warn')) {
            $logger->warn($message);
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseMetadataLockWaitGuard::class);
}
