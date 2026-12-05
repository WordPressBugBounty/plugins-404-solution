<?php
/** Report delivery before a plugin adopts the sending job. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\AdoptResult;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\JobDisabled;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Outbox;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Receipt;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\UserInitiated;

/** Perform no delivery or storage work. */
final class DisabledOutbox implements Outbox, Job
{
    /** Register no hooks. */
    public function register(): void
    {
    }

    /** Queue nothing while sending is disabled. */
    public function enqueue(Report $report): void
    {
    }

    /** Drain nothing while sending is disabled. */
    public function drain(): void
    {
    }

    /** Return an empty preview. */
    public function preview(Report $report): array
    {
        return [];
    }

    /** @throws JobDisabled Direct delivery is unavailable. */
    public function sendNow(Report $report, UserInitiated $act, bool $deferAttempt = false): Receipt
    {
        throw new JobDisabled('sending');
    }

    /** @throws JobDisabled Imports are unavailable. */
    public function adopt(string $kind, iterable $legacyRecords): AdoptResult
    {
        throw new JobDisabled('sending');
    }

    /** @throws JobDisabled Stored delivery state is unavailable. */
    public function status(string $store, string $id): ?Receipt
    {
        throw new JobDisabled('sending');
    }

    /** @throws JobDisabled Adoption holds are unavailable. */
    public function releaseAdopted(string $store, string $id): void
    {
        throw new JobDisabled('sending');
    }
}
