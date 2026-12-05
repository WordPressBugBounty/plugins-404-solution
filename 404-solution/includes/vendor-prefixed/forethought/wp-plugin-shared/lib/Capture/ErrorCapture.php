<?php
/** Implement one plugin's guarded, handled and native error capture. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capture;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capture\Boot\BootGuard;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log\LogEntry;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Outbox;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use Throwable;
use WeakReference;

/** Scope all capture to one runtime and keep package failures inside the boundary. */
final class ErrorCapture implements Capture, Job
{
    private const PHP_FATAL_CODE = 'capture.php_fatal';
    private const NATIVE_DEFAULTS = ['level' => 'warning', 'send' => true, 'standardHandler' => false];

    private CaptureSection $section;
    private RuntimeConfig $runtime;
    private Clock $clock;
    private ReportBuilder $reports;
    private ShutdownCapture $shutdown;
    private ?string $beaconFile = null;
    /** @var array<string, scalar> */
    private array $beaconContext = [];
    /** @var array<int, WeakReference> */
    private array $seen = [];
    /** @var array<string, true> Package failure codes already logged this request. */
    private array $diagnosed = [];
    private bool $recording = false;

    /** Bind the adopted jobs without invoking plugin callables or registering handlers. */
    public function __construct(CaptureSection $section, RuntimeConfig $runtime, Log $log, Outbox $outbox, Clock $clock)
    {
        $this->section = $section;
        $this->runtime = $runtime;
        $this->clock = $clock;
        $this->reports = new ReportBuilder($runtime, $log, $outbox, $clock, $section->includeMessage);
        $this->shutdown = new ShutdownCapture(
            $section,
            $runtime->scopePaths(),
            fn (array $error, string $level, string $file, bool $recorded): bool =>
                $this->recordNative($error, $level, $file, $recorded),
            fn (Throwable $error): bool => $this->collect('capture.exception', [], $error),
            fn (string $code, Throwable $cause) => $this->diagnose($code, $cause)
        );
    }

    /** Resolve plugin callbacks while healthy and install runtime capture. */
    public function register(): void
    {
        $this->cacheBeaconFile();
        $this->refreshBeaconContext();
        $this->shutdown->register();
    }

    /** Preserve the hook's value on success and capture any thrown error once. */
    public function guard(callable $hookCallback, string $label): callable
    {
        return function (...$args) use ($hookCallback, $label) {
            try {
                return $hookCallback(...$args);
            } catch (Throwable $error) {
                $this->report('capture.hook_exception', ['hook' => $label], $error);
                return null;
            }
        };
    }

    /**
     * Record an explicit handled error and its optional cause.
     * Handing a throwable over makes it the plugin's, wherever it was raised.
     *
     * @param (callable(Report): void)|null $consumer
     */
    public function report(string $code, array $context = [], ?Throwable $e = null, ?callable $consumer = null): void
    {
        try {
            $this->collect($code, $context, $e, true, $consumer);
        } catch (Throwable $cause) {
            $this->diagnose('CAPTURE_REPORT_FAILED', $cause);
        }
    }

    /** Return the same raw fatal row as the shutdown observers. */
    public function fatal(): ?array
    {
        return $this->shutdown->fatal();
    }

    /** Run an observer after capture with the same native fatal snapshot. */
    public function onFatal(callable $observer): void
    {
        $this->shutdown->onFatal($observer);
    }

    /** Cache a bounded primitive snapshot of current request context. */
    public function refreshBeaconContext(): void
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
            $this->beaconContext = $safe;
        } catch (Throwable $cause) {
            $this->diagnose('CAPTURE_BEACON_CONTEXT_FAILED', $cause);
        }
    }

    private function cacheBeaconFile(): void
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
            $this->beaconFile = $path;
        } catch (Throwable $cause) {
            $this->diagnose('CAPTURE_BEACON_PATH_FAILED', $cause);
        }
    }

    /** @param (callable(Report): void)|null $consumer */
    private function collect(
        string $code,
        array $context,
        ?Throwable $cause,
        bool $explicit = false,
        ?callable $consumer = null
    ): bool {
        $file = null;
        if ($cause !== null) {
            $id = spl_object_id($cause);
            if (isset($this->seen[$id]) && $this->seen[$id]->get() === $cause) {
                return true;
            }
            // Nobody handed an uncaught throwable over, so it has to have come through the plugin's code.
            if (!$explicit && !$this->passedThroughScope($cause)) {
                return false;
            }
            $this->seen[$id] = WeakReference::create($cause);
            $file = $this->reportedFile($cause);
            $context += ['exception' => get_class($cause), 'exception_code' => $cause->getCode()];
        }
        $this->publish([
            'code' => $code, 'context' => $context, 'level' => 'error', 'file' => $file,
            'line' => $cause === null ? null : $cause->getLine(),
            'message' => $cause === null ? $code : $cause->getMessage(),
            'trace' => $cause === null ? [] : $cause->getTrace(),
        ], $consumer);
        return true;
    }

    /** True when the throwable, or one it wraps, was raised in a scope path or has a frame inside one. */
    private function passedThroughScope(Throwable $error): bool
    {
        $scope = $this->runtime->scopePaths();
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            foreach (array_merge([$cause->getFile()], array_column($cause->getTrace(), 'file')) as $file) {
                if (BootGuard::relativeFile($file, $scope) !== null) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The report path of a recorded throwable. It never carries the host's directories. */
    private function reportedFile(Throwable $error): string
    {
        $file = BootGuard::relativeFile($error->getFile(), $this->runtime->scopePaths());
        if ($file !== null) {
            return $file;
        }
        if ($error instanceof DatabaseError) {
            $origin = BootGuard::relativeFile($error->getFile(), [dirname(__DIR__) . '/Database']);
            if ($origin !== null) {
                return 'Database/' . $origin;
            }
        }
        return BootGuard::externalFile($error->getFile());
    }

    private function recordNative(array $error, string $level, string $file, bool $alreadyReported): bool
    {
        $decision = self::NATIVE_DEFAULTS;
        if ($level === 'fatal') {
            $this->writeBeacon($error, $file);
        } elseif (!BootGuard::isFatal($error)) {
            $decision = $this->nativeDecision($error);
            $level = $decision['level'];
        }
        if (!$alreadyReported && $level !== 'none') {
            $this->publish([
                'code' => $level === 'fatal' ? self::PHP_FATAL_CODE : 'capture.php_error',
                'level' => $level, 'file' => $file, 'line' => $error['line'],
                'message' => $error['message'], 'trace' => $error['trace'] ?? [],
                'context' => ['error_type' => $error['type']],
            ], null, $decision['send']);
        }
        return $decision['standardHandler'];
    }

    /** @return array{level: string, send: bool, standardHandler: bool} */
    private function nativeDecision(array $error): array
    {
        $policy = $this->section->phpErrorPolicy;
        if ($policy === null) {
            return self::NATIVE_DEFAULTS;
        }
        try {
            $decision = $policy($error);
        } catch (Throwable $cause) {
            $code = 'CAPTURE_ERROR_POLICY_FAILED';
            $this->diagnose($code, new PackageError(
                $code, 'capture.phpErrorPolicy', 'The native PHP error policy threw.', 'Check the policy callback.', $cause
            ));
            return self::NATIVE_DEFAULTS;
        }
        if ($decision === null) {
            return self::NATIVE_DEFAULTS;
        }
        if (is_array($decision) && array_diff_key($decision, self::NATIVE_DEFAULTS) === []) {
            $decision += self::NATIVE_DEFAULTS;
            $level = $decision['level'];
            if ($level !== 'fatal' && ($level === 'none' || in_array($level, LogEntry::LEVELS, true))
                && is_bool($decision['send']) && is_bool($decision['standardHandler'])
            ) {
                return $decision;
            }
        }
        $code = 'CAPTURE_ERROR_POLICY_INVALID';
        $this->diagnose($code, new PackageError(
            $code, 'capture.phpErrorPolicy', 'The native PHP error policy returned an invalid decision.',
            'Return null or a decision with a supported level and boolean delivery and handler settings.'
        ));
        return self::NATIVE_DEFAULTS;
    }

    private function writeBeacon(array $error, string $file): void
    {
        if ($this->beaconFile === null) {
            return;
        }
        if (!$this->section->includeMessage) {
            $error['message'] = self::PHP_FATAL_CODE;
        }
        try {
            $failure = BootGuard::writeBeacon($this->beaconFile, $error, [
                'plugin_version' => $this->runtime->version(), 'file' => $file, 'captured_at' => $this->clock->now(),
                'failure_frame' => $this->failureFrame(),
            ] + $this->beaconContext);
            if ($failure !== null) {
                throw new PackageError($failure, 'capture.beaconFile', 'The crash beacon could not be written.', 'Check the beacon directory.');
            }
        } catch (Throwable $cause) {
            $this->diagnose('CAPTURE_BEACON_FAILED', $cause);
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
            $this->diagnose($code, new PackageError(
                $code, 'capture.failureFrame', 'The failure frame callback failed.', 'Check the frame provider.', $cause
            ));
            return null;
        }
        $code = 'CAPTURE_FAILURE_FRAME_INVALID';
        $this->diagnose($code, new PackageError(
            $code, 'capture.failureFrame', 'The failure frame is invalid.',
            'Return null or a non-empty array with string keys and bounded JSON data.'
        ));
        return null;
    }

    /** @param (callable(Report): void)|null $consumer */
    private function publish(array $event, ?callable $consumer = null, bool $send = true): void
    {
        if ($this->recording) {
            return;
        }
        $this->recording = true;
        try {
            $this->reports->publish($event, fn (string $code, Throwable $cause) => $this->diagnose($code, $cause), $consumer, $send);
        } finally {
            $this->recording = false;
        }
    }

    private function diagnose(string $code, Throwable $cause): void
    {
        $error = $cause instanceof PackageError ? $cause : new PackageError(
            $code, 'capture', 'A capture operation failed.', 'Check the capture collaborators and PHP diagnostics.', $cause
        );
        $key = 'package:' . $error->getCode();
        if (!isset($this->diagnosed[$key])) {
            $this->diagnosed[$key] = true;
            Diagnostic::write($error);
        }
    }
}
