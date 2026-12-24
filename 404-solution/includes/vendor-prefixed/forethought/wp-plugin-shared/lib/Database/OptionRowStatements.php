<?php
/** The statements an option row sends through its runner, and nothing else the runner can do. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

/**
 * OptionRow depends on this, so it never refers to the runner that implements it.
 *
 * @internal
 */
interface OptionRowStatements
{
    /** Report the engine version for jobs that select compatible SQL. */
    public function version(bool $primary = true): string;

    /** Read the prepared option query with the configured option lock budget. */
    public function readOptionRow(string $sql): ?array;

    /**
     * Run the prepared standalone option mutation with the configured option lock budget.
     *
     * A statement the writer's max_allowed_packet cannot take is refused with DATABASE_OPTION_TOO_LARGE before it is sent.
     *
     * @param string $table The options table the statement names, which also routes the packet limit read.
     */
    public function writeOptionRow(string $sql, string $table): WriteResult;

    /** WordPress calls and option mutations have effects outside the native session. */
    public function requireStandalone(string $name): void;
}
