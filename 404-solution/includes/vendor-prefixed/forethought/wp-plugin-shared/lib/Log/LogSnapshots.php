<?php
/** Capture one consistent view of the active file and the fallback ring for a reader. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/**
 * Open the active file, fix its byte boundary and read the ring while no drain can change the file, then hand the
 * snapshot to the caller's view (LogReader::tail() or entries()).
 *
 * @phpstan-import-type Snapshot from LogReader
 */
final class LogSnapshots
{
    private FallbackSink $fallback;

    /** Read the ring through the given sink. No filesystem call runs here. */
    public function __construct(FallbackSink $fallback)
    {
        $this->fallback = $fallback;
    }

    /**
     * Stream a view over a snapshot, retrying where rotation moves the active file under the capture.
     *
     * @param callable(): ?string $resolvePath Run once the read is known to proceed, because it calls the plugin.
     * @param callable(Snapshot): iterable $view
     */
    public function view(callable $resolvePath, callable $view, bool $requiresActivePrefix): iterable
    {
        $ringed = $this->fallback->isConfigured();
        // A nested read cannot wait for its own drain or safely observe it halfway through.
        if ($ringed && AppendLock::isHeld()) {
            return;
        }
        $path = $resolvePath();
        for ($attempt = 0; $attempt < LogReader::MAX_ACTIVE_ATTEMPTS; $attempt++) {
            $handle = LogReader::open($path);
            // The ring's physical positions depend on the readable file prefix.
            if ($handle === false && $requiresActivePrefix && $ringed) {
                return;
            }
            try {
                if (!is_resource($handle)) {
                    $stat = null;
                    $pending = $this->fallback->pending($path);
                    // A writer can create the first file and drain before the ring read completes.
                    if ($handle === null && $ringed && $path !== null && LogReader::isFile($path)) {
                        continue;
                    }
                } else {
                    $captured = $this->captureActive($path, $handle);
                    if ($captured === null) {
                        continue;
                    }
                    [$stat, $pending] = $captured;
                }
                yield from $view([
                    'path' => $path, 'handle' => $handle ?: null, 'stat' => $stat, 'pending' => FallbackSink::records($pending),
                ]);
                return;
            } catch (PackageError $error) {
                Diagnostic::write($error);
                return;
            } finally {
                if (is_resource($handle)) {
                    LogFilesystem::close($handle);
                }
            }
        }
        Diagnostic::write(LogReader::readFailure('active_changed'));
    }

    /**
     * Capture the byte boundary and ring while no drain can change the active file.
     *
     * @param resource $handle
     * @return array{array, ?array}|null Null if rotation moved this inode before the snapshot.
     */
    private function captureActive(string $path, $handle): ?array
    {
        $lock = $this->fallback->isConfigured();
        if ($lock) {
            $failure = AppendLock::acquire($handle, LOCK_SH, true, $warning);
            if ($failure !== null) {
                $error = LogReader::readFailure($failure, $warning);
                throw $error;
            }
            AppendLock::enter();
        }
        try {
            $stat = LogFilesystem::capture(static fn () => fstat($handle), $warning);
            if ($stat === false) {
                $error = LogReader::readFailure('size', $warning);
                throw $error;
            }
            if (!LogReader::matchesActive($path, $stat, $warning)) {
                if ($warning !== null) {
                    Diagnostic::write(LogReader::readFailure('stat', $warning));
                }
                return null;
            }
            $captured = [$stat, $this->fallback->pending($path)];
            // Release before the view streams. On every other exit the caller closes the handle, which releases the lock, so
            // an unlock failure can never replace the failure that is already on the way out.
            if ($lock && !LogFilesystem::capture(static fn (): bool => flock($handle, LOCK_UN), $warning)) {
                $error = LogReader::readFailure('unlock', $warning);
                throw $error;
            }
            return $captured;
        } finally {
            if ($lock) {
                AppendLock::leave();
            }
        }
    }
}
