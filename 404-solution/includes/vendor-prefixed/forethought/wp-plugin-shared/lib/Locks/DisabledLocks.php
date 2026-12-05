<?php
/** Refuse protected work without a configured locks job. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\JobDisabled;

final class DisabledLocks implements Locks
{
    public function hold(string $name, callable $body, array $options = []): Held
    {
        throw new JobDisabled('locks');
    }

    public function lease(string $name, int $ttlSeconds, ?string $token = null): ?Lease
    {
        throw new JobDisabled('locks');
    }
}
