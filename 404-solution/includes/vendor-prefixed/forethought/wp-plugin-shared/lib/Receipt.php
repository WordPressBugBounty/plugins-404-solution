<?php
/** Result of a user-initiated delivery. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared;

/** Delivery status, attempt count and result for a report. */
final class Receipt
{
    /** Report UUID. */
    public string $id;
    /** The delivery status supplied by the outbox. */
    public string $status;
    /** Number of delivery attempts made. */
    public int $attempts;
    /**
     * The attempt this sendNow() call made, or null when it made none.
     *
     * The declared type is wider for a request that began before the plugin was updated: it can hold the result class of
     * an earlier release, which had the same members under Sending\AttemptResult.
     *
     * @var AttemptResult|null
     */
    public ?object $result;

    /**
     * Record the outcome of sending or queuing the report.
     *
     * @param AttemptResult|null $result
     */
    public function __construct(string $id, string $status, int $attempts, ?object $result = null)
    {
        $this->id = $id;
        $this->status = $status;
        $this->attempts = $attempts;
        $this->result = $result;
    }
}
