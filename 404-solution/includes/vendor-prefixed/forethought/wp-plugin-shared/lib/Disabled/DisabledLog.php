<?php
/** Local logging before a plugin adopts the log job. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Cursor;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\LogWriteResult;

/** Access no storage and expose an empty log. */
final class DisabledLog implements Log, Job
{
    /** Register no hooks. */
    public function register(): void
    {
    }

    /** Ignore writes while logging is disabled and report refusal. */
    public function write(string $level, string $event, array $context = []): LogWriteResult
    {
        return new LogWriteResult(LogWriteResult::REFUSED);
    }

    /** Return no entries. */
    public function tail(int $n): iterable
    {
        return [];
    }

    /** Return no entries for any cursor. */
    public function entries(Cursor $from): iterable
    {
        return [];
    }
}
