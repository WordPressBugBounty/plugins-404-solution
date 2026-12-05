<?php
/** WordPress 5.0 scheduling with write verification. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Cron\EventStore;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** @internal Maintain one scheduled drain for the configured hook. */
final class Cron
{
    private string $hook;

    /** Bind the plugin-owned cron hook. */
    public function __construct(string $hook)
    {
        $this->hook = $hook;
    }

    /** Ensure a pending event by observing WordPress's schedule after a write. */
    public function ensure(int $when): bool
    {
        if (EventStore::next($this->hook) !== null) {
            return true;
        }
        if (EventStore::scheduleSingle($when, $this->hook)) {
            return true;
        }
        Diagnostic::write(new PackageError(
            'SENDING_CRON_NOT_SCHEDULED',
            'sending.cronHook',
            'WordPress did not retain the scheduled sending event.',
            'Check site cron and access to the cron option.'
        ));
        return false;
    }
}
