<?php
/** Result of a user-initiated delivery. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending\AttemptResult;

/** Delivery status, attempt count and result for a report. */
final class Receipt
{
    /** Report UUID. */
    public string $id;
    /** The delivery status supplied by the outbox. */
    public string $status;
    /** Number of delivery attempts made. */
    public int $attempts;
    /** The attempt this sendNow() call made, or null when it made none. */
    public ?AttemptResult $result;

    /** Record the outcome of sending or queuing the report. */
    public function __construct(string $id, string $status, int $attempts, ?AttemptResult $result = null)
    {
        $this->id = $id;
        $this->status = $status;
        $this->attempts = $attempts;
        $this->result = $result;
    }
}
