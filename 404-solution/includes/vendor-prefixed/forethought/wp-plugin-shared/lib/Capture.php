<?php
/** Plugin error capture contract. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

use Throwable;

/** Wrap callbacks, accept explicit reports and observe fatal failures. */
interface Capture
{
    /** Wrap a hook callback in the plugin's capture boundary. */
    public function guard(callable $hookCallback, string $label): callable;

    /**
     * Record an explicit plugin error and optional cause. A cause handed over here, or thrown inside a guarded
     * callback, is recorded wherever it was raised.
     *
     * A consumer receives the redacted report after logging regardless of standing consent.
     * It replaces automatic enqueue for this call. The log excerpt requires standing consent.
     *
     * @param (callable(Report): void)|null $consumer
     */
    public function report(string $code, array $context = [], ?Throwable $e = null, ?callable $consumer = null): void;

    /**
     * Return the raw fatal row shared with observers, or null while no fatal has been observed.
     *
     * The row preserves the original type, message, file and line from PHP or WordPress.
     */
    public function fatal(): ?array;

    /** Register an observer for captured fatal errors. */
    public function onFatal(callable $observer): void;

    /** Refresh the cached beacon context while the request is healthy. */
    public function refreshBeaconContext(): void;
}
