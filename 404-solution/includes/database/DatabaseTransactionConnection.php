<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/DatabaseMutationFailedException.php';
require_once __DIR__ . '/../core/DatabaseDriverCall.php';
require_once __DIR__ . '/../core/ProcessIdentity.php';
require_once __DIR__ . '/../core/ExactInteger.php';
require_once __DIR__ . '/StatementTextCharsetCheck.php';

/**
 * One transaction's database session, reached only through wpdb's public API.
 *
 * wpdb::query() reconnects after "MySQL server has gone away" (2006) and sends
 * the statement again, through _do_query(), on the new session (WordPress 5.0
 * and current core alike). The new session is in autocommit and the server has
 * already rolled back the transaction the old session held, so a statement
 * meant to run inside that transaction would commit alone. No check made
 * before the send can prevent that: the session can die after the check and
 * before the send. So a statement that can change data is sent in a form that
 * can only run on the session that holds the transaction:
 *
 * - It is prepared on the session as a named SQL prepared statement (its text
 *   set into a session variable as a binary string so no character set
 *   conversion touches it, PREPARE ... FROM that variable) and then run
 *   with EXECUTE. A prepared statement belongs to the session that prepared
 *   it. When wpdb sends the EXECUTE again on a new session, the server refuses
 *   it as an unknown prepared statement (1243), so the replay changes nothing;
 *   a replayed SET or PREPARE changes no data either.
 * - The session is identified by the wpdb connection object captured at
 *   construction. wpdb replaces that object when it reconnects (db_connect()
 *   allocates a new one), and mysqlnd, the driver every supported PHP build
 *   uses, has no in-place reconnect (mysqli.reconnect was ignored by mysqlnd
 *   and removed in PHP 8.2), so a different object means a different session.
 *   It is compared after every send. A replaced session abandons this
 *   connection before anything else is sent, so a PREPARE that wpdb sent again
 *   on the new session is never followed by its EXECUTE there: ROLLBACK
 *   closes anything a replayed statement opened on the new session, the
 *   statement is reported failed, and every later statement, ROLLBACK
 *   included, is refused without being sent.
 * - wpdb records affected rows and the insert id only for SQL that starts with
 *   INSERT, UPDATE, DELETE or REPLACE, so after an EXECUTE of one of those the
 *   statement's receipt, ROW_COUNT() and LAST_INSERT_ID(), is read on the same
 *   session.
 *
 * Read and transaction-control statements are sent as they are: a replay of
 * one of them changes no data, and the identity check after it still reports
 * the transaction failed.
 *
 * Simpler designs that do not hold: setting reconnect_retries to 0 skips the
 * reconnect loop but still lets check_connection() call bail() and dead_db(),
 * ending the request, before template_redirect; detecting the replacement
 * after the statement (the previous design) is too late, the replay has
 * already committed; turning autocommit off on the new session from the
 * incompatible_sql_modes filter, the only hook inside db_connect(), misses
 * servers whose sql_mode is empty, where set_sql_mode() returns before the
 * filter runs.
 *
 * @phpstan-type NativeResult array{
 *     rows:array<int,array<string,mixed>>,
 *     last_error:string,
 *     last_result:array<int,array<string,mixed>>,
 *     rows_affected:int,
 *     insert_id:int,
 *     num_rows:int,
 *     query_succeeded:bool,
 *     cause:Throwable|null
 * }
 */
final class ABJ404_Solution_DatabaseTransactionConnection {

    private const SOURCE_LABEL = 'DatabaseTransactionConnection::execute';

    /**
     * Statements whose replay on a fresh autocommit session changes no data.
     * Anything not matched (including a CTE that writes) runs as a prepared
     * statement.
     */
    private const REPLAY_SAFE_STATEMENT = '/^\s*(?:SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|DO|START\s+TRANSACTION|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE\s+SAVEPOINT|SET\s+(?:SESSION\s+)?TRANSACTION)\b/i';

    /** @var wpdb WordPress-compatible database envelope. */
    private $wpdb;

    /** @var object The wpdb connection object this transaction's session lives on. */
    private $session;

    /** @var string|null Why this connection was abandoned, once its session was replaced. */
    private $abandonedBecause = null;

    /** @var int */
    private static $nextSavepointId = 1;

    /**
     * @param object $wpdb WordPress-compatible envelope (core wpdb, a drop-in subclass or a compatible double).
     * @throws ABJ404_Solution_DatabaseMutationFailedException SETUP_FAILED when it is not one or has no connection.
     */
    public function __construct($wpdb) {
        if (!is_object($wpdb) || !$this->isWordPressEnvelope($wpdb)) {
            $failure = ABJ404_Solution_MutationFailure::escaped(ABJ404_Solution_DatabaseMutationFailedException::SETUP_FAILED,
                'The active wpdb handle is not a WordPress database object.');
            throw $failure;
        }
        $session = self::sessionOf($wpdb);
        if ($session === null) {
            $failure = ABJ404_Solution_MutationFailure::escaped(ABJ404_Solution_DatabaseMutationFailedException::SETUP_FAILED,
                'The active wpdb handle has no open database connection.');
            throw $failure;
        }
        $this->wpdb = $wpdb;
        $this->session = $session;
    }

    /**
     * The connection object wpdb currently sends statements on, read only for
     * identity. Core declares dbh protected and serves it through
     * wpdb::__get(); drop-ins and compatible envelopes may declare it public.
     * Null when wpdb has no open connection (a failed reconnect leaves none).
     */
    private static function sessionOf(object $wpdb): ?object {
        $session = $wpdb->dbh ?? null;
        return is_object($session) ? $session : null;
    }

    /**
     * Whether this session is inside a transaction someone already opened.
     * SAVEPOINT outside a transaction is a no-op, so RELEASE of the same
     * savepoint then fails with "SAVEPOINT <name> does not exist". The server
     * names the savepoint in that message in every language, so the probe keys
     * on the unique name rather than on English wording. Any other refusal
     * proves nothing about ownership and is a setup failure.
     *
     * The refusal is the answer, not a failure, so an answer leaves no trace:
     * wpdb's last_error, last_query and $EZSQL_ERROR are put back as they were
     * (a failed statement on every ordinary request is what debug panels
     * would otherwise list). A refusal that is not the answer keeps its trace.
     *
     * @throws ABJ404_Solution_DatabaseMutationFailedException SETUP_FAILED when the probe cannot decide.
     */
    public function hasActiveTransaction(): bool {
        $savepoint = $this->newSavepointName();
        // beginProbe() and discardProbeTrace() are newer than 4.4.2's DatabaseDriverCall, which has neither, and this
        // file never runs over that class. 4.4.2's includes/Loader.php line 86 (SlugChangeHandler::init()) requires
        // its DatabaseTransactionConnection (include index 70) before DatabaseDriverCall (index 101) in one
        // statement, so a request that holds 4.4.2's DatabaseDriverCall already holds 4.4.2's connection, and this
        // file is only loaded by a request that loads DatabaseDriverCall from the current files too. Verdict:
        // deliverables/t_261014_162202_670/kd565-old-caller-reachability-verdict.md; order reproduced from the 4.4.2
        // tree by deliverables/kd569-bundle-window/work/bootorder442.php.
        $trace = ABJ404_Solution_DatabaseDriverCall::beginProbe($this->wpdb);
        $opened = $this->execute('SAVEPOINT ' . $savepoint);
        if (!$opened['query_succeeded']) {
            $failure = ABJ404_Solution_MutationFailure::escaped(ABJ404_Solution_DatabaseMutationFailedException::SETUP_FAILED,
                'The transaction ownership probe failed: ' . $opened['last_error']);
            throw $failure;
        }
        $released = $this->execute('RELEASE SAVEPOINT ' . $savepoint);
        if ($released['query_succeeded']) {
            ABJ404_Solution_DatabaseDriverCall::discardProbeTrace($this->wpdb, $trace);
            return true;
        }
        if ($this->abandonedBecause === null && strpos($released['last_error'], $savepoint) !== false) {
            ABJ404_Solution_DatabaseDriverCall::discardProbeTrace($this->wpdb, $trace);
            return false;
        }
        $failure = ABJ404_Solution_MutationFailure::escaped(ABJ404_Solution_DatabaseMutationFailedException::SETUP_FAILED,
            'The transaction ownership probe failed: ' . $released['last_error']);
        throw $failure;
    }

    /**
     * Run one statement through wpdb on this transaction's session and return
     * what wpdb recorded. A failure is returned, not thrown, with the
     * database's own text in last_error.
     *
     * @return NativeResult
     */
    public function execute(string $sql): array {
        if ($this->abandonedBecause !== null) {
            return $this->failedResult($this->abandonedBecause);
        }
        if (preg_match(self::REPLAY_SAFE_STATEMENT, $sql) === 1) {
            $returned = $this->send($sql);
            if ($this->sessionReplaced()) {
                return $this->abandon('while the statement ran');
            }
            return $this->resultFromEnvelope($returned);
        }
        // wpdb cannot find the written table in the SET below, so its check
        // for text the table cannot store is applied here.
        $unstorable = ABJ404_Solution_StatementTextCharsetCheck::refusalFor($this->wpdb, $sql);
        if ($unstorable !== null) {
            ABJ404_Solution_DatabaseDriverCall::setLastError($this->wpdb, $unstorable);
            return $this->reportedAsRun($sql, $this->failedResult($unstorable));
        }
        // The user variable carries the text to PREPARE: a quoted literal after
        // PREPARE ... FROM is read in the server's system character set
        // (utf8mb3), which silently turns every 4-byte character into '?'.
        // The variable holds the text as a binary string (the _binary
        // introducer), never as a string in the connection character set:
        // MySQL converts a variable to character_set_connection before it
        // parses the text in character_set_client, so a variable in the
        // connection set is misread (cut at the first character the two sets
        // store differently, or 4-byte characters turned into '?') whenever
        // the session's client and connection sets differ, as they do after
        // anything but SET NAMES changed the session's collation. A binary
        // string is not converted, so the parser reads exactly the bytes wpdb
        // sent, as it does for a statement sent directly (KD-624).
        // One statement name is enough: each statement is prepared and run
        // before the next is prepared, and preparing a name that exists
        // replaces it, so a session never holds more than one.
        // DAO-bypass-approved: builds one statement for send(); wpdb itself escapes the value.
        $carrier = $this->wpdb->prepare('SET @abj404_txn_statement_text = _binary %s', $sql);
        if (!is_string($carrier) || $carrier === '') {
            // wpdb::prepare() returns nothing for a call it rejects, and has
            // already reported why through _doing_it_wrong().
            $error = 'wpdb could not prepare the statement that carries this transaction statement; it was not run.';
            ABJ404_Solution_DatabaseDriverCall::setLastError($this->wpdb, $error);
            return $this->reportedAsRun($sql, $this->failedResult($error));
        }
        $steps = array(
            $carrier,
            'PREPARE abj404_txn_statement FROM @abj404_txn_statement_text',
            'EXECUTE abj404_txn_statement',
        );
        $returned = false;
        foreach ($steps as $step) {
            $returned = $this->send($step);
            if ($this->sessionReplaced()) {
                return $this->abandon('before the statement could run on it; the statement was not run there');
            }
            if ($returned === false || (string)$this->wpdb->last_error !== '') {
                return $this->reportedAsRun($sql, $this->resultFromEnvelope($returned));
            }
        }
        $result = $this->resultFromEnvelope($returned);
        // wpdb records nothing for EXECUTE, so every write reads its own
        // receipt, whatever comment or SET STATEMENT wrapper leads it.
        if (ABJ404_Solution_DatabaseMutationReceipt::writeCommand($sql) !== null) {
            $result = $this->withReceipt($sql, $result);
        }
        return $this->reportedAsRun($sql, $result);
    }

    /**
     * Name the carried statement in wpdb's last_query, as wpdb would after
     * sending it directly: decoded by its own placeholder filter. The carrier,
     * PREPARE, EXECUTE and receipt are this class's bookkeeping, and the
     * failure diagnostics that report last_query must name the statement the
     * server ran or refused. An abandoned connection keeps the ROLLBACK it
     * sent last, which is what the abandon reason describes.
     *
     * @param NativeResult $result
     * @return NativeResult
     */
    private function reportedAsRun(string $sql, array $result): array {
        if ($this->abandonedBecause === null) {
            ABJ404_Solution_DatabaseDriverCall::setLastQuery($this->wpdb, (string)$this->wpdb->remove_placeholder_escape($sql));
        }
        return $result;
    }

    /**
     * Send one statement through wpdb::query() with core's error printer off
     * (this class reports every failure to its caller, so core's error line
     * would be a second report of the same statement).
     *
     * @return int|bool|mixed What wpdb::query() returned.
     */
    private function send(string $statement) {
        $clock = ABJ404_Solution_ServiceLocator::clock();
        $startedAt = $clock->nowFloat();
        $printer = ABJ404_Solution_DatabaseDriverCall::suppressPrinter($this->wpdb, true);
        try {
            // DAO-bypass-approved: a transaction statement runs once on the session holding the transaction; queryAndGetResults() would reconnect, retry or repair it outside that session.
            return ABJ404_Solution_DatabaseDriverCall::query($this->wpdb, $statement);
        } finally {
            ABJ404_Solution_DatabaseDriverCall::restorePrinter($this->wpdb, $printer);
            if (function_exists('abj404_query_budget_record')) {
                abj404_query_budget_record(self::SOURCE_LABEL, ($clock->nowFloat() - $startedAt) * 1000.0, 0);
            }
        }
    }

    /** Whether wpdb now sends on a different connection than the one that holds the transaction. */
    private function sessionReplaced(): bool {
        return self::sessionOf($this->wpdb) !== $this->session;
    }

    /**
     * Add the executed statement's affected rows and insert id, read on the
     * same session. A receipt that cannot be read fails the statement, so the
     * caller rolls the transaction back rather than act on a guessed count.
     *
     * @param NativeResult $result
     * @return NativeResult
     */
    private function withReceipt(string $sql, array $result): array {
        // The leading comment of the receipt query routes it, like the PREPARE
        // and EXECUTE before it, to the writer connection under HyperDB and
        // LudicrousDB.
        $returned = $this->send(ABJ404_Solution_DatabaseMutationReceipt::QUERY);
        if ($this->sessionReplaced()) {
            return $this->abandon('after the statement ran, before its receipt was read');
        }
        $read = $this->resultFromEnvelope($returned);
        $receipt = $read['query_succeeded']
            ? ABJ404_Solution_DatabaseMutationReceipt::fromRow($sql, $read['rows'][0] ?? null) : null;
        if ($receipt === null) {
            $error = 'The transaction statement ran, but its affected-row receipt could not be read'
                . ($read['last_error'] !== '' ? ': ' . $read['last_error'] : '.');
            ABJ404_Solution_DatabaseDriverCall::setLastError($this->wpdb, $error);
            return $this->failedResult($error);
        }
        $result['rows_affected'] = $receipt->rowCount();
        $result['insert_id'] = $receipt->insertId();
        return $result;
    }

    /**
     * Put the original error back in wpdb's last_error after lifecycle cleanup
     * statements overwrote it.
     *
     * @throws ABJ404_Solution_DatabaseMutationFailedException SETUP_FAILED when wpdb does not keep it.
     */
    public function restoreLastError(string $error): void {
        ABJ404_Solution_DatabaseDriverCall::setLastError($this->wpdb, $error);
        if ((string)$this->wpdb->last_error !== $error) {
            $failure = ABJ404_Solution_MutationFailure::escaped(ABJ404_Solution_DatabaseMutationFailedException::SETUP_FAILED,
                'wpdb last_error did not retain the original error.');
            throw $failure;
        }
    }

    /**
     * Run one session-control statement (START TRANSACTION, SAVEPOINT, SET
     * TRANSACTION ...) that must succeed before any work can begin.
     *
     * @throws ABJ404_Solution_DatabaseMutationFailedException SETUP_FAILED when the database refuses it.
     */
    public function runSetupStatement(string $statement): void {
        $result = $this->execute($statement);
        if ($result['query_succeeded']) {
            return;
        }
        $failure = ABJ404_Solution_MutationFailure::escaped(ABJ404_Solution_DatabaseMutationFailedException::SETUP_FAILED, $result['last_error']);
        throw $failure;
    }

    /**
     * Roll back the transaction this caller opened. A refusal is returned, not
     * thrown, so the caller can finish its own cleanup and report both errors.
     * After the session was replaced there is nothing left to roll back here:
     * the server discarded the transaction with the lost session, so the
     * abandonment is returned as the cleanup failure and nothing is retried.
     *
     * @return Throwable|null Null when the rollback succeeded.
     */
    public function rollbackOwned(): ?Throwable {
        $result = $this->execute('ROLLBACK');
        if ($result['query_succeeded']) {
            return null;
        }
        return ABJ404_Solution_MutationFailure::escaped(ABJ404_Solution_DatabaseMutationFailedException::STATEMENT_REFUSED, $result['last_error']);
    }

    /**
     * Validate the WordPress database envelope by capability, without
     * requiring the concrete wpdb class, because compatible drop-ins are
     * supported. prepare() escapes the statement text this class sends to
     * PREPARE.
     *
     * @phpstan-assert-if-true wpdb $wpdb
     */
    private function isWordPressEnvelope(object $wpdb): bool {
        return is_callable(array($wpdb, 'query'))
            && is_callable(array($wpdb, 'prepare'))
            && property_exists($wpdb, 'dbh')
            && property_exists($wpdb, 'last_error')
            && property_exists($wpdb, 'last_result')
            && property_exists($wpdb, 'rows_affected')
            && property_exists($wpdb, 'insert_id');
    }

    /**
     * @param int|bool|mixed $returned What wpdb::query() returned.
     * @return NativeResult
     */
    private function resultFromEnvelope($returned): array {
        $error = (string)$this->wpdb->last_error;
        if ($returned === false && $error === '') {
            // wpdb returns false without an error text when it refuses the
            // statement before sending it (invalid characters for the charset).
            $error = 'wpdb refused the statement without a database error.';
            ABJ404_Solution_DatabaseDriverCall::setLastError($this->wpdb, $error);
        }
        if ($returned === false || $error !== '') {
            return $this->failedResult($error);
        }
        $rows = array();
        $lastResult = is_array($this->wpdb->last_result) ? $this->wpdb->last_result : array();
        foreach ($lastResult as $row) {
            $rows[] = (array)$row;
        }
        return array(
            'rows' => $rows,
            'last_error' => '',
            'last_result' => $rows,
            'rows_affected' => 0,
            'insert_id' => 0,
            'num_rows' => count($rows),
            'query_succeeded' => true,
            'cause' => null,
        );
    }

    /**
     * Stop using this connection: its session was replaced, so the
     * transaction it carried is gone. One ROLLBACK goes to the replacement
     * session so a replayed START TRANSACTION or SAVEPOINT cannot leave the
     * request's later writes inside a transaction nobody commits.
     *
     * @return NativeResult
     */
    private function abandon(string $when): array {
        $reason = 'The database connection was replaced ' . $when . '. wpdb reconnected after losing'
            . ' the transaction\'s session, and the server rolled that transaction back, so the transaction'
            . ' is reported failed and nothing more runs in it.';
        $printer = ABJ404_Solution_DatabaseDriverCall::suppressPrinter($this->wpdb, true);
        try {
            // DAO-bypass-approved: one ROLLBACK on the replacement session, never retried; the failure is reported in the abandon reason below.
            $closed = ABJ404_Solution_DatabaseDriverCall::query($this->wpdb, 'ROLLBACK');
        } finally {
            ABJ404_Solution_DatabaseDriverCall::restorePrinter($this->wpdb, $printer);
        }
        if ($closed === false) {
            $reason .= ' ROLLBACK on the replacement session also failed: ' . (string)$this->wpdb->last_error;
        }
        $this->abandonedBecause = $reason;
        ABJ404_Solution_DatabaseDriverCall::setLastError($this->wpdb, $reason);
        return $this->failedResult($reason);
    }

    /**
     * @return NativeResult
     */
    private function failedResult(string $error): array {
        return array(
            'rows' => array(),
            'last_error' => $error,
            'last_result' => array(),
            'rows_affected' => 0,
            'insert_id' => 0,
            'num_rows' => 0,
            'query_succeeded' => false,
            'cause' => null,
        );
    }

    private function newSavepointName(): string {
        $token = preg_replace('/[^A-Za-z0-9_]/', '_', (string)ABJ404_Solution_ProcessIdentity::processToken());
        if (!is_string($token) || $token === '') {
            $failure = ABJ404_Solution_MutationFailure::escaped(ABJ404_Solution_DatabaseMutationFailedException::SETUP_FAILED,
                'The process identity returned an invalid savepoint token.');
            throw $failure;
        }
        $counter = self::$nextSavepointId++;
        return 'abj404_txn_' . substr($token, 0, 20) . '_' . $counter
            . '_' . substr(hash('sha256', $token . ':' . $counter), 0, 10);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseTransactionConnection::class);
}
