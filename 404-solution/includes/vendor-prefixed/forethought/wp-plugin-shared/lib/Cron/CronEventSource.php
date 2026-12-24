<?php
/** What the cron job needs from a job that contributes a recovery event. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron;

/**
 * A job whose queued work the cron job recovers: the outbox is the one implementation. Cron names this interface so it
 * depends on no job section; the job's own section already depends on Cron.
 *
 * @internal
 */
interface CronEventSource
{
    /** @internal Leave the request's shutdown work unscheduled when deactivation finishes this request. */
    public function stopShutdownDrain(): void;

    /**
     * @internal The recovery declaration of this job's queued work, in the shape of the declared cron events.
     *
     * @return array<string, mixed>
     */
    public function cronEvent(): array;
}
