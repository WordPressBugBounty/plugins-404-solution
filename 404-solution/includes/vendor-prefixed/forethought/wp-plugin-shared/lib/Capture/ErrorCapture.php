<?php
/** Implement one plugin's guarded, handled and native error capture. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture\Boot\BootGuard;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Outbox;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use Throwable;
use WeakReference;

/** Scope all capture to one runtime and keep package failures inside the boundary. */
final class ErrorCapture implements Capture, Job
{
    private RuntimeConfig $runtime;
    private ReportBuilder $reports;
    private ShutdownCapture $shutdown;
    private CrashBeacon $beacon;
    private NativeErrorPolicy $nativePolicy;
    /** @var array<int, WeakReference> */
    private array $seen = [];
    /** @var array<string, true> Package failure codes already logged this request. */
    private array $diagnosed = [];
    private bool $recording = false;

    /** Bind the adopted jobs without invoking plugin callables or registering handlers. */
    public function __construct(CaptureSection $section, RuntimeConfig $runtime, Log $log, Outbox $outbox, Clock $clock)
    {
        $this->runtime = $runtime;
        $this->reports = new ReportBuilder($runtime, $log, $outbox, $clock, $section->includeMessage);
        $diagnose = fn (string $code, Throwable $cause) => $this->diagnose($code, $cause);
        $this->beacon = new CrashBeacon($section, $runtime, $clock, $diagnose);
        $this->nativePolicy = new NativeErrorPolicy($section, $diagnose);
        $this->shutdown = new ShutdownCapture(
            $section,
            $runtime->scopePaths(),
            fn (array $error, string $level, string $file, bool $recorded): bool =>
                $this->recordNative($error, $level, $file, $recorded),
            fn (Throwable $error): bool => $this->collect('capture.exception', [], $error),
            $diagnose
        );
    }

    /** Resolve plugin callbacks while healthy and install runtime capture. */
    public function register(): void
    {
        $this->beacon->resolveFile();
        $this->beacon->refreshContext();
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
        $this->beacon->refreshContext();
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
            // The log and report use plain text. Decode the throwable's HTML special characters before redaction.
            'message' => $cause === null ? $code : htmlspecialchars_decode($cause->getMessage(), ENT_QUOTES | ENT_HTML401),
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
        $decision = NativeErrorPolicy::DEFAULTS;
        if ($level === 'fatal') {
            $this->beacon->write($error, $file);
        } elseif (!BootGuard::isFatal($error)) {
            $decision = $this->nativePolicy->decide($error);
            $level = $decision['level'];
        }
        if (!$alreadyReported && $level !== 'none') {
            $this->publish([
                'code' => $level === 'fatal' ? CrashBeacon::PHP_FATAL_CODE : 'capture.php_error',
                'level' => $level, 'file' => $file, 'line' => $error['line'],
                'message' => $error['message'], 'trace' => $error['trace'] ?? [],
                'context' => ['error_type' => $error['type']],
            ], null, $decision['send']);
        }
        return $decision['standardHandler'];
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
