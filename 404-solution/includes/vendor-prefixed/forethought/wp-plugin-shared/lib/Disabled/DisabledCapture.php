<?php
/** Error capture before a plugin adopts the capture job. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;
use Throwable;

/** Perform no capture work and leave plugin callbacks untouched. */
final class DisabledCapture implements Capture, Job
{
    /** Register no hooks. */
    public function register(): void
    {
    }

    /** Return the original callback. */
    public function guard(callable $hookCallback, string $label): callable
    {
        return $hookCallback;
    }

    /**
     * Ignore reports while capture is disabled.
     *
     * @param (callable(Report): void)|null $consumer
     */
    public function report(string $code, array $context = [], ?Throwable $e = null, ?callable $consumer = null): void
    {
    }

    /** Return null while capture is disabled. */
    public function fatal(): ?array
    {
        return null;
    }

    /** Keep no fatal observers while capture is disabled. */
    public function onFatal(callable $observer): void
    {
    }

    /** Resolve no beacon context while capture is disabled. */
    public function refreshBeaconContext(): void
    {
    }
}
