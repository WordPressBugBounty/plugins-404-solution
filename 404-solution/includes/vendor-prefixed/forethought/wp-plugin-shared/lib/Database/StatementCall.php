<?php
/** One statement as the failure policy sees it: where it runs, how it is retried and what may replace it. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use Closure;

/** @internal */
final class StatementCall
{
    public object $db;
    public StatementOptions $options;
    public ?string $sql;
    public ?NativeSession $session;
    /** The first attempt, with its session limits applied. */
    public Closure $operation;
    /** The same statement without the server-side time wrapper, when the wrapper may be refused. */
    public ?Closure $unwrapped = null;
    /** The replay of a lock wait inside the remaining lock budget, when the budget applies. */
    public ?Closure $budgeted = null;
    public ?float $deadline = null;
    /** The statement's name, which its own failure carries. Not a constructor argument: a runner loaded before an update passes five. */
    public ?string $name = null;

    public function __construct(object $db, StatementOptions $options, ?string $sql, ?NativeSession $session, Closure $operation)
    {
        $this->db = $db;
        $this->options = $options;
        $this->sql = $sql;
        $this->session = $session;
        $this->operation = $operation;
    }
}
