<?php
/** Own PHP's chained handlers, reserve, and fatal snapshot for runtime capture. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;

use Closure;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture\Boot\BootGuard;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** Adapt native PHP lifecycle callbacks to the capture job. */
final class ShutdownCapture
{
    private const OOM_HEADROOM_BYTES = 33554432;

    private CaptureSection $section;
    private array $scopePaths;

    /** @var callable(array, string, string, bool): bool */
    private $reportNative;
    /** @var callable(Throwable): bool */
    private $reportThrowable;
    /** @var callable(string, Throwable): void */
    private $diagnose;
    /** @var callable|null */
    private $previousErrorHandler = null;
    /** @var callable|null */
    private $previousExceptionHandler = null;

    private ?string $reserve = null;
    /** @var array|null The first observed fatal row, if any. */
    private ?array $snapshot = null;
    /** @var array{file: string, line: int}|null Where the throwable the exception handler recorded was raised. */
    private ?array $uncaught = null;
    /** @var list<callable(array): void> */
    private array $observers = [];

    /**
     * @param callable(array, string, string, bool): bool $reportNative
     * @param callable(Throwable): bool $reportThrowable
     * @param callable(string, Throwable): void $diagnose
     */
    public function __construct(
        CaptureSection $section,
        array $scopePaths,
        callable $reportNative,
        callable $reportThrowable,
        callable $diagnose
    ) {
        $this->section = $section;
        $this->scopePaths = $scopePaths;
        $this->reportNative = $reportNative;
        $this->reportThrowable = $reportThrowable;
        $this->diagnose = $diagnose;
    }

    /** Register the WordPress snapshots and one runtime PHP shutdown callback. */
    public function register(): void
    {
        // Load the capability boundary before an OOM can enter shutdown.
        class_exists(PhpRuntime::class);
        WpPhpErrorMessageFilter::register(Closure::fromCallable([$this, 'rememberFatal']));
        \add_action('shutdown', fn () => $this->snapshot(), PHP_INT_MIN, 0);
        $this->reserve = str_repeat('R', $this->section->reserveBytes);
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the capture's one handler records PHP diagnostics and passes each to the previous handler, and WordPress has no hook for PHP errors
        $this->previousErrorHandler = set_error_handler(fn (...$args) => $this->handleError(...$args));
        $this->previousExceptionHandler = set_exception_handler(fn (Throwable $error) => $this->handleException($error));
        register_shutdown_function(Closure::fromCallable([$this, 'finish']));
    }

    /** Read the PHP row while there is still no fatal snapshot. */
    public function fatal(): ?array
    {
        if ($this->snapshot === null) {
            $this->rememberFatal(error_get_last());
        }
        return $this->snapshot;
    }

    /** Add an observer to the existing handler without registering another one. */
    public function onFatal(callable $observer): void
    {
        $this->observers[] = $observer;
    }

    /** @return mixed The previous handler's exact verdict when one is installed. */
    private function handleError(int $type, string $message, string $file, int $line, ...$extra)
    {
        $previous = $this->previousErrorHandler;
        $result = false;
        if ($previous !== null) {
            try {
                $result = $previous($type, $message, $file, $line, ...$extra);
            } catch (Throwable $cause) {
                ($this->diagnose)('CAPTURE_PREVIOUS_ERROR_HANDLER_FAILED', $cause);
            }
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- reads the active error_reporting inside the error handler to honor the @ operator as PHP's own handler does, and never changes it
        if ((error_reporting() & $type) === 0) {
            return $result;
        }

        $error = ['type' => $type, 'message' => $message, 'file' => $file, 'line' => $line];
        if ($result === false && BootGuard::isFatal($error)) {
            // Let PHP terminate so the runtime shutdown path captures it once.
            return false;
        }
        try {
            $relative = BootGuard::relativeFile($file, $this->scopePaths);
            if ($relative !== null) {
                $standardHandler = ($this->reportNative)($error, 'warning', $relative, false);
                return $previous === null ? !$standardHandler : $result;
            }
        } catch (Throwable $cause) {
            ($this->diagnose)('CAPTURE_PHP_ERROR_FAILED', $cause);
        }
        return $result;
    }

    private function handleException(Throwable $error): void
    {
        try {
            if (($this->reportThrowable)($error)) {
                $this->uncaught = ['file' => $error->getFile(), 'line' => $error->getLine()];
            }
        } catch (Throwable $cause) {
            ($this->diagnose)('CAPTURE_EXCEPTION_FAILED', $cause);
        }
        if ($this->previousExceptionHandler !== null) {
            ($this->previousExceptionHandler)($error);
            return;
        }
        throw $error;
    }

    private function snapshot(): void
    {
        $this->reserve = null;
        $this->fatal();
    }

    private function rememberFatal(?array $error): void
    {
        if ($this->snapshot === null && BootGuard::isFatal($error)) {
            $this->reserve = null;
            $this->snapshot = $error;
        }
    }

    private function finish(): void
    {
        // A native OOM can exhaust the stack allocation for a nested call.
        $this->reserve = null;
        $error = $this->fatal();
        if ($error === null) {
            return;
        }
        try {
            $recorded = $this->duplicatesException($error);
            $file = BootGuard::fatalFile($error, $this->scopePaths);
            // A recorded throwable still owes its beacon, even when PHP's message names no scope path.
            if ($file === null && $recorded) {
                $file = BootGuard::externalFile($error['file']);
            }
            if ($file !== null) {
                $this->makeRoomForOutOfMemory($error);
                ($this->reportNative)($error, 'fatal', $file, $recorded);
            }
        } catch (Throwable $cause) {
            ($this->diagnose)('CAPTURE_FATAL_FAILED', $cause);
        }

        foreach ($this->observers as $observer) {
            try {
                $observer($error);
            } catch (Throwable $cause) {
                ($this->diagnose)('CAPTURE_FATAL_OBSERVER_FAILED', $cause);
            }
        }
    }

    /**
     * Whether PHP raised this fatal by rethrowing the throwable the exception handler recorded. The row takes
     * its position from that throwable. The class in the message cannot identify it: PHP names the innermost
     * wrapped class first and prints no colon after the class of an empty message.
     */
    private function duplicatesException(array $error): bool
    {
        return $this->uncaught !== null && $error['type'] === E_ERROR
            && $error['file'] === $this->uncaught['file']
            && $error['line'] === $this->uncaught['line']
            && strpos($error['message'], 'Uncaught ') === 0;
    }

    private function makeRoomForOutOfMemory(array $error): void
    {
        if ($error['type'] !== E_ERROR || strpos($error['message'], 'Allowed memory size of ') !== 0
            || !PhpRuntime::isFunctionAvailable('ini_set')
        ) {
            return;
        }
        try {
            $setting = trim((string) ini_get('memory_limit'));
            if (preg_match('/^(\d+)\s*([kmg]?)\z/i', $setting, $matches) !== 1) {
                return;
            }
            $units = ['' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824];
            $bytes = (int) $matches[1] * $units[strtolower($matches[2])];
            if ($bytes > 0 && $bytes <= PHP_INT_MAX - self::OOM_HEADROOM_BYTES
                && PhpRuntime::setIni([
                    'directive' => 'memory_limit',
                    'value' => (string) ($bytes + self::OOM_HEADROOM_BYTES),
                ]) === false
            ) {
                throw new PackageError(
                    'CAPTURE_OOM_HEADROOM_FAILED', 'capture.memory_limit',
                    'PHP refused the bounded shutdown memory increase.', 'Check the PHP memory limit policy.'
                );
            }
        } catch (Throwable $cause) {
            ($this->diagnose)('CAPTURE_OOM_HEADROOM_FAILED', $cause);
        }
    }
}
