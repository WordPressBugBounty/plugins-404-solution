<?php
/** WordPress 5.0 scheduling with write verification. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron\EventStore;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** @internal Maintain one scheduled drain for the configured hook. */
final class Cron
{
    private string $hook;
    /** @var callable(int, array, ?string): mixed */
    private $write;

    /** Bind the plugin-owned cron hook and the plugin's literal scheduling call for it. */
    public function __construct(string $hook, callable $write)
    {
        $this->hook = $hook;
        $this->write = $write;
    }

    /** Ensure a pending event by observing WordPress's schedule after a write. */
    public function ensure(int $when): bool
    {
        if (EventStore::next($this->hook) !== null) {
            return true;
        }
        if (EventStore::scheduleSingle($when, $this->hook, [], $this->write)) {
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
