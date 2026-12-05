<?php
/** Plugin log writing and reading contract. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

/** Access the owning plugin's local log. */
interface Log
{
    /** Record a structured event and report which durable sink, if any, kept it. */
    public function write(string $level, string $event, array $context = []): LogWriteResult;

    /** Iterate over at most the last $n retained entries, oldest first. */
    public function tail(int $n): iterable;

    /** Iterate after a physical line in the active log and its pending fallback. */
    public function entries(Cursor $from): iterable;
}
