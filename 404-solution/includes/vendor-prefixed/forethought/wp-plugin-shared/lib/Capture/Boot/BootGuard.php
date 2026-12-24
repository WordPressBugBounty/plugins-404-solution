<?php
/** Capture a plugin load fatal even when its prefixed autoloader is broken. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture\Boot;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\HostPathRedactor;

/** Standalone bootstrap and primitive version-1 crash beacon writer. */
final class BootGuard
{
    private const FATAL_TYPES = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
    private const REQUEST_FIELDS = ['request_kind', 'request_action'];

    private bool $armed = true;

    /**
     * Arm before loading any plugin dependencies. Call the returned closure
     * once runtime capture is active, so it owns subsequent fatal beacons.
     *
     * @param array{scopePaths: list<string>, version: string, beaconFile: string} $opts
     * @return callable(): void
     */
    public static function arm(array $opts): callable
    {
        $guard = new self();
        $complete = static fn () => $guard->disarm();
        $scope = $opts['scopePaths'] ?? null;
        $version = $opts['version'] ?? null;
        $path = $opts['beaconFile'] ?? null;
        if (!is_array($scope) || !is_string($version) || $version === '' || !self::isLocalPath($path)) {
            self::diagnose('CAPTURE_BOOT_CONFIG_INVALID');
            return $complete;
        }

        register_shutdown_function(static fn () => $guard->captureBootFatal($scope, $version, $path));
        return $complete;
    }

    private function disarm(): void
    {
        $this->armed = false;
    }

    private function captureBootFatal(array $scope, string $version, string $path): void
    {
        if (!$this->armed) {
            return;
        }
        $fatal = error_get_last();
        if (!self::isFatal($fatal)) {
            return;
        }
        $file = self::fatalFile($fatal, $scope);
        if ($file === null) {
            return;
        }
        $failure = self::writeBeacon($path, $fatal, [
            'file' => $file, 'plugin_version' => $version, 'captured_at' => time(),
        ]);
        if ($failure !== null) {
            self::diagnose($failure);
        }
    }

    /**
     * Check for a local absolute path without a wrapper or NUL byte.
     *
     * @internal
     * @param mixed $path
     */
    public static function isLocalPath($path): bool
    {
        return is_string($path) && $path !== '' && strpos($path, "\0") === false
            && ($path[0] === '/' || substr($path, 0, 2) === '\\\\'
                || preg_match('~^[a-z]:/~i', str_replace('\\', '/', $path)) === 1);
    }

    /** @internal Classify a native PHP shutdown error row. */
    public static function isFatal(?array $error): bool
    {
        return in_array($error['type'] ?? null, self::FATAL_TYPES, true)
            && is_string($error['file'] ?? null) && $error['file'] !== '';
    }

    /** @internal Return the file relative to the first matching scope, or null outside it. */
    public static function relativeFile(string $file, array $scopePaths): ?string
    {
        $file = str_replace('\\', '/', $file);
        foreach ($scopePaths as $path) {
            if (!self::isLocalPath($path)) {
                continue;
            }
            $root = rtrim(str_replace('\\', '/', $path), '/');
            if ($file === $root) {
                return basename($file);
            }
            if (strpos($file, $root . '/') === 0) {
                return substr($file, strlen($root) + 1);
            }
        }
        return null;
    }

    /**
     * The report path of a fatal that involves a scope path, or null. A fatal raised in outside code involves
     * one when PHP's message, which carries an uncaught throwable's trace, names it.
     *
     * @internal
     */
    public static function fatalFile(array $fatal, array $scopePaths): ?string
    {
        $file = self::relativeFile($fatal['file'], $scopePaths);
        if ($file !== null) {
            return $file;
        }
        $message = str_replace('\\', '/', (string) ($fatal['message'] ?? ''));
        foreach ($scopePaths as $path) {
            if (!self::isLocalPath($path)) {
                continue;
            }
            // The root has to end where it matches, so a sibling whose name only starts the same stays outside.
            $root = preg_quote(rtrim(str_replace('\\', '/', $path), '/'), '~');
            if (preg_match('~' . $root . '(?=[/:(\']| on line )~', $message) === 1) {
                return self::externalFile($fatal['file']);
            }
        }
        return null;
    }

    /** @internal The report path of a file outside every scope path, without the host's directories. */
    public static function externalFile(string $file): string
    {
        return 'external/' . basename(str_replace('\\', '/', $file));
    }

    /**
     * Preserve the first beacon and return a diagnostic code on write failure.
     *
     * @internal
     * @param array{file: string, plugin_version: string, captured_at: int, failure_frame?: array|null, request_kind?: scalar, request_action?: scalar} $fields
     */
    public static function writeBeacon(string $path, array $fatal, array $fields): ?string
    {
        $record = [
            'beacon_schema_version' => 1,
            'plugin_version' => $fields['plugin_version'],
            'error_type' => $fatal['type'],
            'file' => $fields['file'],
            'line' => $fatal['line'] ?? 0,
            'message' => self::lightRedact($fatal['message'] ?? ''),
            'captured_at' => $fields['captured_at'],
        ];
        if (is_array($fields['failure_frame'] ?? null)) {
            $record['failure_frame'] = $fields['failure_frame'];
        }
        foreach (self::REQUEST_FIELDS as $key) {
            if (isset($fields[$key])) {
                $record[$key] = $fields[$key];
            }
        }
        $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            return 'CAPTURE_BEACON_ENCODE_FAILED';
        }

        // As in the legacy store, filesystem warnings here must never reach
        // a previously installed handler that turns warnings into exceptions.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- mutes filesystem warnings for one write so an installed handler that throws on warnings never sees them, then restores it
        set_error_handler(static fn (): bool => true, E_WARNING | E_NOTICE);
        try {
            // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- creates the boot crash beacon with exclusive create (mode xb) before WordPress loads WP_Filesystem, which has no exclusive create
            $stream = fopen($path, 'xb');
            if ($stream === false) {
                return is_file($path) ? null : 'CAPTURE_BEACON_OPEN_FAILED';
            }
            $written = fwrite($stream, $json);
            $flushed = fflush($stream);
            $closed = fclose($stream);
            // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
            return $written === strlen($json) && $flushed && $closed ? null : 'CAPTURE_BEACON_WRITE_FAILED';
        } finally {
            restore_error_handler();
        }
    }

    private static function lightRedact(string $message): string
    {
        // The guard can write a beacon even when the bundle's autoloader failed.
        if (!class_exists(HostPathRedactor::class, false)) {
            $source = __DIR__ . '/../../Log/HostPathRedactor.php';
            if (!is_readable($source)) {
                return '';
            }
            require_once $source;
        }
        $message = HostPathRedactor::redact(substr($message, 0, 256)) ?? '';
        $message = preg_replace('/[^\x20-\x7E]/', '', $message) ?? '';
        // Byte counts are the diagnostic for out-of-memory errors.
        $message = preg_replace('/\b\d{4,}\b(?!\s*bytes\b)/i', 'N', $message) ?? '';
        return trim(substr($message, 0, 256));
    }

    private static function diagnose(string $code): void
    {
        if (!class_exists(PhpRuntime::class, false)) {
            require_once __DIR__ . '/../../Capability/PhpRuntime.php';
        }
        PhpRuntime::writeErrorLog('[wp-plugin-shared] ' . $code . ' capture.beaconFile');
    }
}
