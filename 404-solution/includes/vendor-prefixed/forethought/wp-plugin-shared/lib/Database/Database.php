<?php
/** Checked statement and transaction entry points for a WordPress plugin. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

interface Database
{
    public const TRANSACTION_ACTIVE = 'active';
    public const TRANSACTION_INACTIVE = 'inactive';
    public const TRANSACTION_UNKNOWN = 'unknown';

    /**
     * Read every row of a statement.
     *
     * Every read and write() also takes two independent booleans. `logErrors => false` (default true) reports nothing
     * about this statement's failure; `skipRepair => true` (default false) leaves a missing or damaged table as it is.
     * The failure is thrown either way, and every other retry and recovery still runs.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(string $name, string $sql, array $options = []): array;

    /** @return array<string, mixed>|null */
    public function row(string $name, string $sql, array $options = []): ?array;

    /** Read the first column of the first row, preserving an empty string. */
    public function value(string $name, string $sql, array $options = []): ?string;

    /** @return list<string|null> */
    public function column(string $name, string $sql, array $options = []): array;

    /**
     * Return changed rows, the insert ID and any result rows for a checked statement.
     * The caller interprets status rows returned by maintenance statements such as OPTIMIZE and ANALYZE.
     *
     * A MariaDB diagnostic write may use `timeout` with positive integer `seconds` and `purpose => 'diagnostic'`.
     * The write must be safe to replay because MyISAM and Aria keep rows written before the statement is killed.
     *
     * A write withdraws the `read_only`, `disk_full` and `quota` blockers only when the driver's answer proves stored rows,
     * or when a schema statement succeeds. A write that changes no row still succeeds and leaves them.
     *
     * `replayOutOfSync => true` (INSERT only, default false) drains the connection and sends the statement once more when
     * the driver refused it with error 2014, which means it was never sent. It never applies inside a transaction or to a
     * lost connection; `idempotent` is the separate promise that covers a statement the server may have run.
     *
     * A failed compensating rollback after explicit transaction completion uses the same error contract as transaction().
     *
     * An `ALTER` or `CREATE`, or a `ddl` statement whose verb is not recognized, runs with NO_AUTO_VALUE_ON_ZERO added to the session SQL mode for that statement only, so a stored 0 id is kept.
     */
    public function write(string $name, string $sql, array $options = []): WriteResult;

    /**
     * Run one WordPress operation that can issue SQL, preserving its own return value.
     *
     * With `ddl`, the operation takes the metadata lock wait cap and the same keep-zero SQL mode bracket as write().
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function call(string $name, callable $operation, array $options = []);

    /**
     * Execute a body on one native session. Use this runner for its database I/O.
     *
     * Options: `expect` (kinds the caller handles). `join` uses a savepoint in the current transaction,
     * including one opened by the caller, and starts an owned transaction otherwise. The caller keeps
     * commit, full rollback and retry authority for a borrowed transaction. `isolation => 'serializable'`
     * sets the isolation for each owned attempt and cannot be combined with `join`.
     * `wordpress` declares that the body runs WordPress APIs through call(): the body is then never
     * re-run (a hook may already have had an effect outside the database) and every wpdb statement
     * must find the original server session alive. Without `wordpress`, the body is re-run up to
     * three times on a deadlock or lock wait, and call() is refused.
     *
     * If native rollback fails, a DatabaseError with code DATABASE_ROLLBACK_FAILED reports the
     * rollback classification and carries the original failure as getPrevious().
     *
     * @template T
     * @param callable(Database): T $body
     * @return T
     */
    public function transaction(string $name, callable $body, array $options = []);

    /** Access one option by byte-exact compare-and-swap. */
    public function optionRow(string $optionName): OptionRow;

    /**
     * Whether the current physical session holds a transaction: TRANSACTION_ACTIVE, TRANSACTION_INACTIVE or
     * TRANSACTION_UNKNOWN. Opens none while autocommit is on. The cause of UNKNOWN is written as a diagnostic.
     */
    public function transactionState(string $name): string;

    /** Return the recent write-blocking kind, if any. */
    public function writesBlocked(): ?string;

    /**
     * Withdraw the missing-table notice for a table the plugin has recreated.
     *
     * Call it only after checking that the table exists, outside a transaction and on the site whose request reported the
     * table missing. `$table` is the full physical name. The notice stays when it names another table or none.
     */
    public function tableRestored(string $table): void;
}
