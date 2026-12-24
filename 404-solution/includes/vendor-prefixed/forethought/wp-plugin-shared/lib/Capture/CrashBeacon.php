<?php
/** The crash beacon: the small file a fatal leaves for the next request, built from callbacks resolved while healthy. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture\Boot\BootGuard;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use Throwable;

/**
 * Resolves the plugin's beacon path and context before a fatal can happen, then writes them through BootGuard.
 *
 * Every plugin callback runs here, in a normal request; the shutdown write only reads what was cached. A callback
 * that throws or answers the wrong shape is diagnosed and its value is left out of the beacon.
 */
final class CrashBeacon
{
    /** The report code of a native fatal, which also replaces the message when the plugin keeps messages out. */
    public const PHP_FATAL_CODE = 'capture.php_fatal';

    private CaptureSection $section;
    private RuntimeConfig $runtime;
    private Clock $clock;
    /** @var callable(string, Throwable): void */
    private $diagnose;
    private ?string $file = null;
    /** @var array<string, scalar> */
    private array $context = [];

    /**
     * Bind the section's callbacks without invoking them.
     *
     * @param callable(string, Throwable): void $diagnose Records a package failure once per code.
     */
    public function __construct(CaptureSection $section, RuntimeConfig $runtime, Clock $clock, callable $diagnose)
    {
        $this->section = $section;
        $this->runtime = $runtime;
        $this->clock = $clock;
        $this->diagnose = $diagnose;
    }

    /** Resolve the plugin's beacon path while the site is healthy, so a fatal never calls the plugin. */
    public function resolveFile(): void
    {
        $resolvePath = $this->section->beaconFile;
        if ($resolvePath === null) {
            return;
        }
        try {
            $path = $resolvePath();
            if ($path !== null && !BootGuard::isLocalPath($path)) {
                throw new PackageError(
                    'CAPTURE_BEACON_PATH_INVALID', 'capture.beaconFile',
                    'The beacon path is invalid.', 'Return an absolute local filename or null.'
                );
            }
            $this->file = $path;
        } catch (Throwable $cause) {
            ($this->diagnose)('CAPTURE_BEACON_PATH_FAILED', $cause);
        }
    }

    /** Cache a bounded primitive snapshot of current request context. */
    public function refreshContext(): void
    {
        $readContext = $this->section->beaconContext;
        if ($readContext === null) {
            return;
        }
        try {
            $context = $readContext();
            if (!is_array($context)) {
                throw new PackageError(
                    'CAPTURE_BEACON_CONTEXT_INVALID', 'capture.beaconContext',
                    'The beacon context callback did not return an array.', 'Return a flat array of scalar values.'
                );
            }
            $safe = [];
            foreach (array_slice($context, 0, 8, true) as $key => $value) {
                if (is_string($key) && is_scalar($value)) {
                    $safe[$key] = is_string($value) ? substr($value, 0, 128) : $value;
                }
            }
            $this->context = $safe;
        } catch (Throwable $cause) {
            ($this->diagnose)('CAPTURE_BEACON_CONTEXT_FAILED', $cause);
        }
    }

    /** Write the crash beacon for a fatal, once, within the boundary: a failure is diagnosed, never thrown. */
    public function write(array $error, string $file): void
    {
        if ($this->file === null) {
            return;
        }
        if (!$this->section->includeMessage) {
            $error['message'] = self::PHP_FATAL_CODE;
        }
        try {
            $failure = BootGuard::writeBeacon($this->file, $error, [
                'plugin_version' => $this->runtime->version(), 'file' => $file, 'captured_at' => $this->clock->now(),
                'failure_frame' => $this->failureFrame(),
            ] + $this->context);
            if ($failure !== null) {
                throw new PackageError($failure, 'capture.beaconFile', 'The crash beacon could not be written.', 'Check the beacon directory.');
            }
        } catch (Throwable $cause) {
            ($this->diagnose)('CAPTURE_BEACON_FAILED', $cause);
        }
    }

    private function failureFrame(): ?array
    {
        $readFrame = $this->section->failureFrame;
        if ($readFrame === null) {
            return null;
        }
        try {
            $frame = $readFrame();
            if ($frame === null) {
                return null;
            }
            if (is_array($frame) && $frame !== [] && count(array_filter(array_keys($frame), 'is_string')) === count($frame)) {
                // Leave room for the enclosing v1 record at the reader's default decode depth.
                $json = json_encode($frame, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE, 510);
                if ($json !== false && strlen($json) <= 4096) {
                    return $frame;
                }
            }
        } catch (Throwable $cause) {
            $code = 'CAPTURE_FAILURE_FRAME_FAILED';
            ($this->diagnose)($code, new PackageError(
                $code, 'capture.failureFrame', 'The failure frame callback failed.', 'Check the frame provider.', $cause
            ));
            return null;
        }
        $code = 'CAPTURE_FAILURE_FRAME_INVALID';
        ($this->diagnose)($code, new PackageError(
            $code, 'capture.failureFrame', 'The failure frame is invalid.',
            'Return null or a non-empty array with string keys and bounded JSON data.'
        ));
        return null;
    }
}
