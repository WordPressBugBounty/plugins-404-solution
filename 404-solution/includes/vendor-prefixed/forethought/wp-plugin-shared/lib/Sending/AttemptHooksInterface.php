<?php
/** Optional plugin observers around an admitted report attempt. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;

/** Let a plugin prepare or refresh credentials without owning report transport. */
interface AttemptHooksInterface
{
    /** Observe the claimed attempt before request signing. */
    public function before(string $kind): void;

    /**
     * Observe the classified result without changing the outbox decision.
     * $firstBlocking is the frozen report for the record's first attempt configured
     * to block (whether or not a request was sent: a signer or transport throw on it counts), else null.
     */
    public function after(string $kind, AttemptResult $result, ?Report $firstBlocking): void;
}
