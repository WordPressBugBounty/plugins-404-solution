<?php
/** Own the explicit transaction scope of one runner: begin, join, retry, commit and roll back. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class Transactions
{
    private Database $database;
    private StatementRunner $statements;
    private ?NativeSession $session = null;
    private bool $managed = false;
    private ?WordPressScope $wordpress = null;

    /** The database is the runner a transaction body receives, so its statements run in this scope. */
    public function __construct(Database $database, StatementRunner $statements)
    {
        $this->database = $database;
        $this->statements = $statements;
    }

    /** The pinned session while a transaction is open. */
    public function session(): ?NativeSession
    {
        return $this->session;
    }

    /** @return mixed */
    public function run(string $name, callable $body, array $options)
    {
        $checked = new StatementOptions('transaction', $options);
        if ($checked->join && $this->session !== null) {
            return $this->joined($name, $body);
        }
        $this->assertCanBegin($name);
        $probed = null;
        if ($checked->join) {
            $probed = new NativeSession(WpdbConnection::current($name), $name);
            $savepoint = $probed->probeSavepoint($name);
            if ($savepoint !== null) {
                return $this->borrowed($name, $body, $probed, $savepoint, $checked->expect);
            }
        }
        // A body that runs WordPress hooks can have effects outside the database, so it is never re-run.
        $attempts = $checked->wordpress ? 1 : 3;
        for ($attempt = 1; ; $attempt++) {
            $this->managed = true;
            try {
                $this->begin($name, 'START TRANSACTION', $attempt === 1 ? $probed : null, $checked->isolation);
                $value = $checked->wordpress ? $this->wordpressBody($name, $body) : $body($this->database);
                $this->session->assertUsable(WpdbConnection::current($name), $name);
                $this->session->query($name, 'COMMIT');
            } catch (Throwable $failure) {
                $started = $this->session !== null;
                $rollbackFailure = $started ? $this->rollback($name, $failure) : null;
                $this->session = null;
                $this->managed = false;
                // A connection the transaction lost stays pinned until here.
                RoutingDropIn::discardLostLinks(WpdbConnection::current($name));
                if ($started && $rollbackFailure === null && $attempt < $attempts && $failure instanceof DatabaseError
                    && !in_array($failure->kind, $checked->expect, true) && StatementReplay::waitFailure($failure)) {
                    StatementReplay::backoff();
                    continue;
                }
                $this->statements->replay->finishTransaction(false, false, $checked->expect);
                throw $rollbackFailure ?? $failure;
            }
            $wrote = $this->session->wrote();
            $this->session = null;
            $this->managed = false;
            $this->statements->replay->finishTransaction(true, $wrote, $checked->expect);
            return $value;
        }
    }

    /**
     * Handle a statement that begins, commits or rolls back: the result, or null when it is an ordinary statement.
     *
     * @param string $control 'begin', 'commit' or 'rollback', from TransactionRules::control().
     */
    public function control(string $name, string $sql, string $control): ?WriteResult
    {
        if ($this->managed) {
            $refused = TransactionRules::refused('DATABASE_TRANSACTION_CONTROL', $name, 'Transaction control belongs to transaction().');
            throw $refused;
        }
        if ($control === 'begin') {
            return $this->begin($name, $sql);
        }
        if ($this->session === null) {
            return null;
        }
        if (TransactionRules::chainsOrReleases($sql)) {
            $refused = TransactionRules::refused('DATABASE_TRANSACTION_CONTROL', $name, 'End the transaction without chaining or releasing its connection.');
            throw $refused;
        }
        return $this->finishExplicit($name, $sql, $control === 'commit');
    }

    /** Refuse a statement that would end or leave the open transaction. */
    public function checkStatement(string $name, string $sql, bool $ddl): void
    {
        if ($this->session === null) {
            return;
        }
        $this->session->assertUsable(WpdbConnection::current($name), $name);
        if (TransactionRules::endsTransaction($sql, $ddl)) {
            $refused = TransactionRules::refused('DATABASE_TRANSACTION_IMPLICIT_COMMIT', $name, 'Keep transaction-ending statements outside this transaction.');
            throw $refused;
        }
    }

    /**
     * Run a WordPress call that shares the open transaction's session.
     *
     * @return mixed
     */
    public function call(string $name, callable $operation, array $options)
    {
        if ($this->wordpress === null) {
            $this->requireStandalone($name);
        }
        if (($options['ddl'] ?? false) === true) {
            $refused = TransactionRules::refused('DATABASE_TRANSACTION_IMPLICIT_COMMIT', $name, 'Keep transaction-ending statements outside this transaction.');
            throw $refused;
        }
        $this->session->assertUsable(WpdbConnection::current($name), $name);
        // The operation can write through wpdb and run hooks; the session commits or rolls back with the scope.
        // Its result proves no stored row, so it does not mark the scope as one that wrote.
        $value = $this->statements->call($name, $operation, $options, $this->session);
        $this->session->assertUsable(WpdbConnection::current($name), $name);
        return $value;
    }

    /** @internal WordPress calls and option mutations have effects outside the native session. */
    public function requireStandalone(string $name): void
    {
        if ($this->session !== null) {
            $refused = TransactionRules::refused('DATABASE_TRANSACTION_CALL', $name, 'Run this operation outside the database transaction.');
            throw $refused;
        }
    }

    /** Scope the runner to the owner's session while leaving completion and retries to that owner. */
    private function borrowed(string $name, callable $body, NativeSession $session, string $savepoint, array $expect)
    {
        $this->session = $session;
        $this->managed = true;
        try {
            return $this->joined($name, $body, $savepoint);
        } finally {
            $this->session = null;
            $this->managed = false;
            $this->statements->replay->finishTransaction(false, false, $expect);
        }
    }

    /** Run a body inside the current transaction. Its own failure undoes only its own writes. */
    private function joined(string $name, callable $body, ?string $borrowedSavepoint = null)
    {
        $this->session->assertUsable(WpdbConnection::current($name), $name);
        $savepoint = $borrowedSavepoint ?? $this->session->savepoint($name);
        try {
            $value = $body($this->database);
            $this->session->assertUsable(WpdbConnection::current($name), $name);
        } catch (Throwable $failure) {
            try {
                $this->session->rollbackTo($name, $savepoint, $borrowedSavepoint !== null);
            } catch (DatabaseError $cause) {
                // Built before the throw because WPCS cannot escape a Throwable argument (docs/exception-escaping.md).
                $rollbackFailure = DatabaseError::rollbackFailed($name, $cause, $failure);
                throw $rollbackFailure;
            }
            throw $failure;
        }
        $this->session->release($name, $savepoint);
        return $value;
    }

    /** Keep raw WordPress results in the body and leave SQL diagnostics to checked calls. */
    private function wordpressBody(string $name, callable $body)
    {
        $this->wordpress = WordPressScope::transaction($this->session, $name);
        try {
            return MysqliReports::disconnectGuard($this->session->handle(), $name, fn () => $body($this->database));
        } finally {
            $this->wordpress->close();
            $this->wordpress = null;
        }
    }

    private function begin(string $name, string $sql, ?NativeSession $probed = null, ?string $isolation = null): WriteResult
    {
        $this->assertCanBegin($name);
        $session = $probed ?? NativeSession::pin(WpdbConnection::current($name), $name);
        $result = $probed === null ? $session->begin($name, $sql, $isolation) : $session->start($name, $sql, $isolation);
        $this->session = $session;
        return $result;
    }

    private function assertCanBegin(string $name): void
    {
        if ($this->session !== null) {
            $refused = TransactionRules::refused('DATABASE_TRANSACTION_NESTED', $name, 'Reuse the current transaction instead of starting another one.');
            throw $refused;
        }
    }

    private function finishExplicit(string $name, string $sql, bool $commit): WriteResult
    {
        $completed = false;
        try {
            if ($commit) {
                $this->session->assertUsable(WpdbConnection::current($name), $name);
            }
            $result = $this->session->query($name, $sql)['write'];
            $completed = $commit;
            return $result;
        } catch (Throwable $failure) {
            $failure = $this->rollback($name, $failure) ?? $failure;
            throw $failure;
        } finally {
            $wrote = $this->session->wrote();
            $this->session = null;
            RoutingDropIn::discardLostLinks(WpdbConnection::current($name));
            $this->statements->replay->finishTransaction($completed, $wrote);
        }
    }

    private function rollback(string $name, Throwable $primary): ?DatabaseError
    {
        try {
            $this->session->query($name, 'ROLLBACK');
            return null;
        } catch (Throwable $cause) {
            Diagnostic::write(new PackageError('DATABASE_ROLLBACK_FAILED', $name, 'Could not roll back the database transaction.',
                'Check whether the original server session is still available.', $cause));
            return DatabaseError::rollbackFailed($name, $cause instanceof DatabaseError ? $cause : null, $primary);
        }
    }
}
