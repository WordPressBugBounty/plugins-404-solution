<?php

if (!defined('ABSPATH')) {
    exit;
}

/** Canonical plugin uploads path and its filesystem write boundary. */
final class ABJ_404_Solution_UploadsDirectory {

    private const SLUG = '404-solution';

    private const GUARDS = array(
        '.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
        'index.html' => '',
    );

    /**
     * Resolve the current site's plugin directory without creating it.
     * @param string|null $basedir Base from already-validated WordPress upload metadata.
     */
    public static function path(?string $basedir = null): string {
        $basedir = $basedir ?? wp_upload_dir(null, false)['basedir'];
        return rtrim($basedir, '/\\') . DIRECTORY_SEPARATOR . self::SLUG . DIRECTORY_SEPARATOR;
    }

    /**
     * Prepare a diagnostic destination. Keep the unfiltered path alongside the
     * selected path so a site-selected directory can keep its own policy.
     * An already-loaded older resolver supplies only the selected path.
     */
    public static function prepareDiagnostic(string $directory, ?string $unfiltered = null): string {
        if ($directory === '') {
            return '';
        }
        $unfiltered = $unfiltered ?? (function_exists('abj404_getUploadsDir') ? abj404_getUploadsDir() : '');
        if ($unfiltered !== '') {
            $unfiltered = rtrim($unfiltered, '/\\') . DIRECTORY_SEPARATOR;
            $canonical = basename($unfiltered) === 'temp_' . ABJ404_PP ? self::path() : $unfiltered;
            if (basename($canonical) === self::SLUG && ($directory === $unfiltered || $directory === $canonical)) {
                return self::prepare($canonical) ? $canonical : '';
            }
        }
        return class_exists('ABJ_404_Solution_FileSystemService')
            && ABJ_404_Solution_FileSystemService::createDirectoryWithErrorMessages($directory) ? $directory : '';
    }

    /** Create the canonical directory and any missing guards before writing. */
    public static function prepare(string $directory, ?string &$failureMessage = null): bool {
        $directory = rtrim($directory, '/\\');
        $warning = '';
        // An already-loaded older FileSystemService has no warning-capture method.
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning .= ' (' . $message . ')';
            return true;
        }, E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE);
        try {
            $failure = self::createGuards($directory);
        } catch (Throwable $error) {
            $failure = $error->getMessage();
        } finally {
            restore_error_handler();
        }
        $failureMessage = $failure === null ? null : $failure . $warning;
        if ($failureMessage === null) {
            return true;
        }
        if (function_exists('abj404_logPhpFallback')) {
            abj404_logPhpFallback('logger-internal', 'Unable to protect uploads directory ' . $directory . ': '
                . $failureMessage);
        }
        return false;
    }

    /** @return string|null The failed filesystem operation, or null on success. */
    private static function createGuards(string $directory): ?string {
        if ($directory === '') {
            return 'Invalid directory';
        }
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            return 'Directory creation failed';
        }
        if (is_link($directory)) {
            return 'Symlinked directory';
        }
        foreach (self::GUARDS as $name => $contents) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (is_link($path)) {
                return 'Symlinked guard: ' . $name;
            }
            if (!is_file($path)) {
                $handle = fopen($path, 'xb');
                if (is_resource($handle)) {
                    $written = false;
                    try {
                        $written = $contents === '' ? 0 : fwrite($handle, $contents);
                    } finally {
                        $complete = fclose($handle) && $written === strlen($contents);
                        if (!$complete) {
                            unlink($path);
                        }
                    }
                    if (!$complete) {
                        return 'Guard write failed: ' . $name;
                    }
                    continue;
                }
                // Another request may have created the same guard first.
                clearstatcache(true, $path);
            }
            if (is_link($path) || !is_file($path) || ($contents !== '' && !filesize($path))) {
                return 'Guard unavailable: ' . $name;
            }
        }
        return null;
    }
}
