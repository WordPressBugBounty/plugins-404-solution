<?php
/** The shared database API, including ownership of explicit transaction scopes. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

/** A runner with no configuration is the side-effect-free package adapter. */
final class Runner implements Database, Job, OptionRowStatements
{
    private StatementRunner $statements;
    private Transactions $transactions;

    /** A plain runner keeps checked SQL available after a runtime configuration failure. */
    public function __construct(?DatabaseSection $config = null, ?Log $log = null, ?Capture $capture = null)
    {
        // A configured runner sends recovery's own statements through a plain one, so a reservation never re-enters recovery.
        $configured = $config !== null && $log !== null && $capture !== null;
        $this->statements = new StatementRunner($config, $log, $capture, $configured ? new self() : null);
        $this->transactions = new Transactions($this, $this->statements);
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
        // Options loaded before an update have no such property.
        if (($checked->replayOutOfSync ?? false) && $verb !== 'INSERT') {
            StatementOptions::invalid('replayOutOfSync', 'Use this only for an INSERT statement.');
        }
        $checked->ddl = $checked->ddl || in_array($verb, TransactionRules::DDL, true);
        if ($checked->ddl && $checked->seconds !== null) {
            StatementOptions::invalid('timeout', 'A diagnostic statement timeout cannot be used for DDL.');
        }
        $control = TransactionRules::control($verb, $sql);
        $result = $control === null ? null : $this->transactions->control($name, $sql, $control);
        if ($result !== null) {
            return $result;
        }
        $this->transactions->checkStatement($name, $sql, $checked->ddl);
        return $this->statements->write($name, $sql, $checked, $this->transactions->session());
    }

    public function call(string $name, callable $operation, array $options = [])
    {
        return $this->transactions->session() === null
            ? $this->statements->call($name, $operation, $options, null)
            : $this->transactions->call($name, $operation, $options);
    }

    public function transaction(string $name, callable $body, array $options = [])
    {
        return $this->transactions->run($name, $body, $options);
    }

    public function transactionState(string $name): string
    {
        try {
            $session = $this->transactions->session();
            if ($session !== null) {
                // Inside a scope the pinned session is the transaction. Sending a statement would only repeat what it already knows.
                $session->assertUsable(WpdbConnection::current($name), $name);
                return self::TRANSACTION_ACTIVE;
            }
            $session = NativeSession::pin(WpdbConnection::current($name), $name);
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

    /** @internal Read the prepared option query with the configured option lock budget. */
    public function readOptionRow(string $sql): ?array
    {
        return $this->read('optionRow.read', $sql, [], static fn (array $rows): ?array => $rows[0] ?? null, true);
    }

    /** @internal Run the prepared standalone option mutation with the configured option lock budget. */
    public function writeOptionRow(string $sql, string $table): WriteResult
    {
        $options = new StatementOptions('write', ['expect' => [DatabaseError::DEADLOCK]]);
        return $this->statements->write('optionRow.swap', $sql, $options, $this->transactions->session(), $table);
    }

    public function writesBlocked(): ?string
    {
        // WordPress's transient API can run its own SQL. Do not run it inside a pinned transaction.
        return $this->transactions->session() === null && $this->statements->notices !== null
            ? $this->statements->notices->writesBlocked() : null;
    }

    public function tableRestored(string $table): void
    {
        $this->requireStandalone('database.tableRestored');
        if ($this->statements->notices !== null) {
            $this->statements->notices->clearMissingTable($table);
        }
    }

    /** @internal Report the engine version for jobs that select compatible SQL. */
    public function version(bool $primary = true): string
    {
        return $this->statements->version($this->transactions->session(), $primary);
    }

    /** @internal WordPress calls and option mutations have effects outside the native session. */
    public function requireStandalone(string $name): void
    {
        $this->transactions->requireStandalone($name);
    }

    /** @return mixed */
    private function read(string $name, string $sql, array $options, callable $project, bool $optionRow = false)
    {
        $this->transactions->checkStatement($name, $sql, false);
        return $this->statements->read($name, $sql, $options, $this->transactions->session(), $project, $optionRow);
    }

    private static function firstColumn(array $row): ?string
    {
        $value = $row === [] ? null : reset($row);
        return $value === null ? null : (string) $value;
    }
}
