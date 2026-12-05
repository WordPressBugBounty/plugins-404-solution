<?php
/** The shared database API, including ownership of explicit transaction scopes. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** A runner with no configuration is the side-effect-free package adapter. */
final class Runner implements Database, Job
{
    /** @internal DDL also uses the exclusive metadata wait policy. */
    public const DDL = ['ALTER', 'CREATE', 'DROP', 'RENAME', 'TRUNCATE', 'REPAIR', 'OPTIMIZE', 'ANALYZE'];
    private const IMPLICIT_COMMIT = ['CHECK', 'FLUSH', 'GRANT', 'INSTALL', 'LOCK', 'RESET', 'REVOKE', 'UNINSTALL', 'UNLOCK', 'XA'];

    private StatementRunner $statements;
    private ?NativeSession $session = null;
    private bool $managed = false;
    private ?WordPressScope $wordpress = null;

    /** A plain runner keeps checked SQL available after a runtime configuration failure. */
    public function __construct(?DatabaseSection $config = null, ?Log $log = null, ?Capture $capture = null)
    {
        $this->statements = new StatementRunner($config, $log, $capture);
    }

    /** Register the configured notice renderer. */
    public function register(): void
    {
        if ($this->statements->notices !== null) {
            $this->statements->notices->register();
        }
    }

    public function rows(string $name, string $sql, array $options = []): array
    {
        return $this->read($name, $sql, $options, static fn (array $rows): array => $rows);
    }

    public function row(string $name, string $sql, array $options = []): ?array
    {
        return $this->read($name, $sql, $options, static fn (array $rows): ?array => $rows[0] ?? null);
    }

    public function value(string $name, string $sql, array $options = []): ?string
    {
        return $this->read($name, $sql, $options, static fn (array $rows): ?string => self::firstColumn($rows[0] ?? []));
    }

    public function column(string $name, string $sql, array $options = []): array
    {
        return $this->read($name, $sql, $options, static fn (array $rows): array => array_map([self::class, 'firstColumn'], $rows));
    }

    public function write(string $name, string $sql, array $options = []): WriteResult
    {
        $checked = new StatementOptions('write', $options);
        $verb = Reporting::verb($sql);
        $checked->ddl = $checked->ddl || in_array($verb, self::DDL, true);
        if ($checked->ddl && $checked->seconds !== null) {
            StatementOptions::invalid('timeout', 'A diagnostic statement timeout cannot be used for DDL.');
        }
        $control = self::transactionControl($verb, $sql);
        if ($control !== null) {
            if ($this->managed) {
                throw self::refused('DATABASE_TRANSACTION_CONTROL', \esc_html($name), 'Transaction control belongs to transaction().');
            }
            if ($control === 'begin') {
                return $this->begin($name, $sql);
            }
            if ($this->session !== null) {
                if (preg_match('/\b(?:AND\s+CHAIN|(?<!NO )RELEASE)\b/i', $sql) === 1) {
                    throw self::refused('DATABASE_TRANSACTION_CONTROL', \esc_html($name), 'End the transaction without chaining or releasing its connection.');
                }
                return $this->finishExplicit($name, $sql, $control === 'commit');
            }
        }
        $this->checkStatement($name, $sql, $checked->ddl);
        return $this->statements->write($name, $sql, $checked, $this->session);
    }

    public function call(string $name, callable $operation, array $options = [])
    {
        if ($this->session === null) {
            return $this->statements->call($name, $operation, $options, null);
        }
        if ($this->wordpress === null) {
            $this->requireStandalone($name);
        }
        $this->session->assertUsable(WpdbConnection::current($name), $name);
        // The operation can write through wpdb and run hooks; the session commits or rolls back with the scope.
        $value = $this->statements->call($name, $operation, $options, $this->session);
        $this->session->markWrite();
        $this->session->assertUsable(WpdbConnection::current($name), $name);
        return $value;
    }

    public function transaction(string $name, callable $body, array $options = [])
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
                if ($checked->wordpress) {
                    $this->wordpress = new WordPressScope($this->session, $name);
                }
                $value = $body($this);
                $this->session->assertUsable(WpdbConnection::current($name), $name);
                $this->session->query($name, 'COMMIT');
            } catch (Throwable $failure) {
                $this->closeWordPress();
                $started = $this->session !== null;
                $rollbackFailure = $started ? $this->rollback($name, $failure) : null;
                $this->session = null;
                $this->managed = false;
                if ($started && $rollbackFailure === null && $attempt < $attempts && $failure instanceof DatabaseError
                    && !in_array($failure->kind, $checked->expect, true) && StatementRunner::waitFailure($failure)) {
                    StatementRunner::backoff();
                    continue;
                }
                $this->statements->finishTransaction(false, false, $checked->expect);
                $failure = $rollbackFailure ?? $failure;
                throw $failure;
            }
            $this->closeWordPress();
            $wrote = $this->session->wrote();
            $this->session = null;
            $this->managed = false;
            $this->statements->finishTransaction(true, $wrote, $checked->expect);
            return $value;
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
            $this->statements->finishTransaction(false, false, $expect);
        }
    }

    /** Run a body inside the current transaction. Its own failure undoes only its own writes. */
    private function joined(string $name, callable $body, ?string $borrowedSavepoint = null)
    {
        $this->session->assertUsable(WpdbConnection::current($name), $name);
        $savepoint = $borrowedSavepoint ?? $this->session->savepoint($name);
        try {
            $value = $body($this);
            $this->session->assertUsable(WpdbConnection::current($name), $name);
        } catch (Throwable $failure) {
            try {
                $this->session->rollbackTo($name, $savepoint, $borrowedSavepoint !== null);
            } catch (DatabaseError $cause) {
                $rollbackFailure = self::rollbackFailed($name, $cause, $failure);
                throw $rollbackFailure;
            }
            throw $failure;
        }
        $this->session->release($name, $savepoint);
        return $value;
    }

    private function closeWordPress(): void
    {
        if ($this->wordpress !== null) {
            $this->wordpress->close();
            $this->wordpress = null;
        }
    }

    public function transactionState(string $name): string
    {
        if ($this->session !== null) {
            // Inside a scope the pinned session is the transaction. Sending a statement would only repeat what it already knows.
            try {
                $this->session->assertUsable(WpdbConnection::current($name), $name);
                return self::TRANSACTION_ACTIVE;
            } catch (DatabaseError $error) {
                Diagnostic::write($error);
                return self::TRANSACTION_UNKNOWN;
            }
        }
        try {
            $session = new NativeSession(WpdbConnection::current($name), $name);
            $savepoint = $session->probeSavepoint($name);
            if ($savepoint === null) {
                return self::TRANSACTION_INACTIVE;
            }
            $session->release($name, $savepoint);
            return self::TRANSACTION_ACTIVE;
        } catch (DatabaseError $error) {
            Diagnostic::write($error);
            return self::TRANSACTION_UNKNOWN;
        }
    }

    public function optionRow(string $optionName): OptionRow
    {
        return new OptionRow($optionName, $this);
    }

    public function writesBlocked(): ?string
    {
        // WordPress's transient API can run its own SQL. Do not run it inside a pinned transaction.
        return $this->session === null && $this->statements->notices !== null
            ? $this->statements->notices->writesBlocked() : null;
    }

    /** @internal Report the engine version for jobs that select compatible SQL. */
    public function version(): string
    {
        return $this->statements->version($this->session);
    }

    /** @internal WordPress calls and option mutations have effects outside the native session. */
    public function requireStandalone(string $name): void
    {
        if ($this->session !== null) {
            throw self::refused('DATABASE_TRANSACTION_CALL', \esc_html($name), 'Run this operation outside the database transaction.');
        }
    }

    /** @return mixed */
    private function read(string $name, string $sql, array $options, callable $project)
    {
        $this->checkStatement($name, $sql, false);
        return $this->statements->read($name, $sql, $options, $this->session, $project);
    }

    private function checkStatement(string $name, string $sql, bool $ddl): void
    {
        if ($this->session === null) {
            return;
        }
        $this->session->assertUsable(WpdbConnection::current($name), $name);
        $verb = Reporting::verb($sql);
        if ($ddl || in_array($verb, self::DDL, true) || in_array($verb, self::IMPLICIT_COMMIT, true)
            || ($verb === 'SET' && stripos($sql, 'autocommit') !== false)
            || self::transactionControl($verb, $sql) !== null) {
            throw self::refused('DATABASE_TRANSACTION_IMPLICIT_COMMIT', \esc_html($name), 'Keep transaction-ending statements outside this transaction.');
        }
    }

    private function begin(string $name, string $sql, ?NativeSession $probed = null, ?string $isolation = null): WriteResult
    {
        $this->assertCanBegin($name);
        $session = $probed ?? new NativeSession(WpdbConnection::current($name), $name);
        $result = $probed === null ? $session->begin($name, $sql, $isolation) : $session->start($name, $sql, $isolation);
        $this->session = $session;
        return $result;
    }

    private function assertCanBegin(string $name): void
    {
        if ($this->session !== null) {
            throw self::refused('DATABASE_TRANSACTION_NESTED', \esc_html($name), 'Reuse the current transaction instead of starting another one.');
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
            $this->statements->finishTransaction($completed, $wrote);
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
            $native = $cause instanceof DatabaseError ? $cause : null;
            return self::rollbackFailed($name, $native, $primary);
        }
    }

    private static function rollbackFailed(string $name, ?DatabaseError $native, Throwable $primary): DatabaseError
    {
        $kind = $native->kind ?? DatabaseError::UNKNOWN;
        $details = [
            'code' => 'DATABASE_ROLLBACK_FAILED',
            'driverCode' => $native->driverCode ?? null,
            'sqlState' => $native->sqlState ?? null,
            'summary' => $native->summary ?? 'Could not roll back the database transaction.',
            'infrastructure' => $native->infrastructure ?? false,
            'cause' => $primary,
        ];
        // PHP can record the helper's arguments, including the native error's own trace.
        $native = null;
        return new DatabaseError(\esc_html($name), $kind, $details);
    }

    private static function firstColumn(array $row): ?string
    {
        $value = $row === [] ? null : reset($row);
        return $value === null ? null : (string) $value;
    }

    private static function transactionControl(string $verb, string $sql): ?string
    {
        if ($verb === 'BEGIN' || ($verb === 'START' && preg_match('/\bSTART\s+TRANSACTION\b/i', $sql) === 1)) {
            return 'begin';
        }
        if ($verb === 'COMMIT') {
            return 'commit';
        }
        return $verb === 'ROLLBACK' && preg_match('/\bROLLBACK\s+(?:WORK\s+)?TO\b/i', $sql) !== 1 ? 'rollback' : null;
    }

    private static function refused(string $code, string $name, string $hint): PackageError
    {
        return new PackageError($code, $name, 'The database transaction cannot use this operation.', $hint);
    }
}
