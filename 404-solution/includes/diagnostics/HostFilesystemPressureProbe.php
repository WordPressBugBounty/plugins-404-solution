<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Measures filesystem capacity and create/write/cleanup ability for host diagnostics.
 */
final class ABJ404_Solution_HostFilesystemPressureProbe {

    /** @return array<string, mixed> */
    public static function capture(): array {
        $paths = self::defaultProbePaths();
        $pluginDirectory = rtrim($paths['plugin_diagnostics'] ?? '', '/\\');
        // An older boot may have resolved the old uploads folder. Filtered
        // paths can add capacity readings but do not choose a write location.
        if (basename($pluginDirectory) !== '404-solution') {
            $pluginDirectory = '';
        }
        if (function_exists('apply_filters')) {
            try {
                $filtered = apply_filters('abj404_host_pressure_probe_paths', $paths);
                $paths = is_array($filtered) ? $filtered : array('configuration' => null);
            } catch (Throwable $e) {
                self::reportFailure('filesystem probe-path filter failed: ' . get_class($e) . ' code=' .
                    $e->getCode() . ' message=' . $e->getMessage());
                return array(
                    'configuration' => array(
                        'status' => 'unavailable',
                        'reason' => 'path_filter_failed',
                        'path' => '',
                        'attempted_paths' => array(
                            'apply_filters(abj404_host_pressure_probe_paths)' =>
                                'exception:' . get_class($e),
                        ),
                    ),
                );
            }
        }

        static $requestCache = array();
        $cacheKey = hash('sha256', serialize(array($paths, $pluginDirectory)));
        if (isset($requestCache[$cacheKey])) {
            return $requestCache[$cacheKey];
        }

        $probes = array();
        foreach ($paths as $label => $path) {
            $probeLabel = is_string($label) && $label !== '' ? $label : 'path_' . count($probes);
            $probes[$probeLabel] = self::probe($path, $pluginDirectory);
        }
        $requestCache[$cacheKey] = $probes;
        return $probes;
    }

    /** @return array<string, string> */
    private static function defaultProbePaths(): array {
        $paths = array();
        if (function_exists('wp_upload_dir')) {
            try {
                $uploads = wp_upload_dir(null, false);
                if (is_string($uploads['basedir'] ?? null) && $uploads['basedir'] !== '') {
                    $paths['wordpress_uploads'] = rtrim($uploads['basedir'], '/\\');
                }
            } catch (Throwable $e) {
                self::reportFailure('uploads path lookup failed: ' . get_class($e) . ' code=' .
                    $e->getCode() . ' message=' . $e->getMessage());
            }
        }
        $contentDirectory = function_exists('get_theme_root') ? dirname((string)get_theme_root()) : '';
        if ($contentDirectory !== '') {
            // allow-silent-error: wp-content/cache is an optional host-managed directory; absence or an open_basedir denial just leaves it out of the probe set.
            $cacheDirectory = ABJ404_Solution_HostFilesystemCall::isDir($contentDirectory . '/cache');
            if ($cacheDirectory['result']) {
                $paths['wordpress_cache'] = $contentDirectory . '/cache';
            }
        }
        if (function_exists('abj404_getUploadsDir')) {
            try {
                $pluginUploads = abj404_getUploadsDir();
                if (is_string($pluginUploads) && $pluginUploads !== '') {
                    $paths['plugin_diagnostics'] = $pluginUploads;
                }
            } catch (Throwable $e) {
                self::reportFailure('plugin diagnostics path lookup failed: ' . get_class($e) . ' code=' .
                    $e->getCode() . ' message=' . $e->getMessage());
            }
        }
        return $paths;
    }

    /**
     * @param mixed $path
     * @return array<string, mixed>
     */
    private static function probe($path, string $pluginDirectory): array {
        if (!is_string($path) || $path === '') {
            return self::unavailable('invalid_path', array(
                'configured_path' => !is_string($path) ? 'not_string' : 'empty',
            ), '');
        }
        $path = rtrim($path, '/\\');
        // allow-silent-error: a probed host path can be outside open_basedir; the denial is reported below as the not_directory finding instead of as a PHP warning.
        $directoryCheck = ABJ404_Solution_HostFilesystemCall::isDir($path);
        self::reportFilesystemWarning('filesystem probe directory check', $directoryCheck['warning']);
        if (!$directoryCheck['result']) {
            return self::unavailable('not_directory', array(
                'is_dir(' . $path . ')' => 'not_directory',
            ), $path);
        }
        $freeResult = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
            static function () use ($path) {
                return PhpRuntime::diskFreeSpace($path);
            }
        );
        self::reportFilesystemWarning('filesystem probe free space', $freeResult['warning']);
        $freeBytes = $freeResult['result'];
        $totalResult = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
            static function () use ($path) {
                return PhpRuntime::diskTotalSpace($path);
            }
        );
        self::reportFilesystemWarning('filesystem probe total space', $totalResult['warning']);
        $totalBytes = $totalResult['result'];

        return array(
            'status' => 'available',
            'path' => $path,
            'free_bytes' => ABJ404_Solution_ExactInteger::read($freeBytes, 0),
            'total_bytes' => ABJ404_Solution_ExactInteger::read($totalBytes, 0),
            'create_write_probe' => $path === $pluginDirectory ? self::createWriteProbe($path)
                : self::unavailable('outside_plugin_uploads', array('write_boundary' => 'capacity_only')),
        );
    }

    /** @return array<string, mixed> */
    private static function createWriteProbe(string $path): array {
        $attemptedPaths = array();
        $writableResult = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
            static function () use ($path) { return is_writable($path); }
        );
        self::reportFilesystemWarning('filesystem probe writability check', $writableResult['warning']);
        if (!$writableResult['result']) {
            return self::unavailable('directory_not_writable', array(
                'is_writable(' . $path . ')' => 'false',
            ));
        }
        $attemptedPaths['is_writable(target_directory)'] = 'true';
        if (!ABJ404_Solution_UploadsDirectory::prepare($path)) {
            $attemptedPaths['uploads_guards(target_directory)'] = 'unavailable';
            return self::unavailable('uploads_guards_unavailable', $attemptedPaths);
        }
        $attemptedPaths['uploads_guards(target_directory)'] = 'available';
        try {
            $sentinel = $path . DIRECTORY_SEPARATOR . 'abj404-pressure-' . bin2hex(random_bytes(16));
        } catch (Throwable $error) {
            self::reportFailure('filesystem probe file name failed: ' . $error->getMessage());
            $attemptedPaths['random_bytes(16)'] = 'unavailable';
            return self::unavailable('random_name_unavailable', $attemptedPaths);
        }
        // Exclusive creation has no implicit fallback to PHP's system temp.
        $openResult = ABJ404_Solution_HostFilesystemCall::fopen($sentinel, 'xb');
        self::reportFilesystemWarning('filesystem probe open', $openResult['warning']);
        $handle = $openResult['result'];
        if ($handle === false) {
            $attemptedPaths['fopen(sentinel)'] = 'failed';
            return self::unavailable('open_failed', $attemptedPaths);
        }
        $attemptedPaths['fopen(sentinel)'] = 'opened';
        $writeResult = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
            static function () use ($handle) { return fwrite($handle, 'x'); }
        );
        self::reportFilesystemWarning('filesystem probe write', $writeResult['warning']);
        $bytesWritten = $writeResult['result'];
        $closeResult = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
            static function () use ($handle) { return fclose($handle); }
        );
        self::reportFilesystemWarning('filesystem probe close', $closeResult['warning']);
        $closed = $closeResult['result'];
        $removeResult = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
            static function () use ($sentinel) { return unlink($sentinel); }
        );
        self::reportFilesystemWarning('filesystem probe cleanup', $removeResult['warning']);
        $removed = $removeResult['result'];
        $attemptedPaths['fwrite(sentinel)'] = 'bytes_written:' . (string)$bytesWritten;
        $attemptedPaths['fclose(sentinel)'] = $closed ? 'true' : 'false';
        $attemptedPaths['unlink(sentinel)'] = $removed ? 'true' : 'false';
        if ($bytesWritten !== 1) {
            return self::unavailable('write_failed', $attemptedPaths);
        }
        if (!$closed) {
            return self::unavailable('close_failed', $attemptedPaths);
        }
        if (!$removed) {
            return self::unavailable('cleanup_failed', $attemptedPaths);
        }
        return array('status' => 'available', 'bytes_written' => 1);
    }

    /**
     * @param array<string, string> $attemptedPaths
     * @return array<string, mixed>
     */
    private static function unavailable(
        string $reason,
        array $attemptedPaths,
        ?string $path = null
    ): array {
        $reading = array(
            'status' => 'unavailable',
            'reason' => $reason,
            'attempted_paths' => $attemptedPaths,
        );
        if ($path !== null) {
            $reading['path'] = $path;
        }
        return $reading;
    }

    private static function reportFailure(string $message): void {
        if (function_exists('abj404_logPhpFallback')) {
            abj404_logPhpFallback('host-pressure', $message);
        }
    }

    private static function reportFilesystemWarning(string $operation, ?string $warning): void {
        if ($warning !== null && $warning !== '' && function_exists('abj404_logPhpFallback')) {
            abj404_logPhpFallback('logger-internal', $operation . ': ' . $warning);
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_HostFilesystemPressureProbe::class);
}
