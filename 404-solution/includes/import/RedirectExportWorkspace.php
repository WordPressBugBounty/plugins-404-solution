<?php

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Filesystem boundary for confidential, request-owned export scratch files.
 *
 * Each export gets an unguessable directory in the guarded plugin uploads.
 * Normal returns, exceptions and PHP shutdown remove it. Daily retention
 * removes workspaces left when PHP cannot run its shutdown handlers.
 */
final class ABJ_404_Solution_RedirectExportWorkspace {

    private const CSV_FILES = array('native' => 'export.csv', 'redirection' => 'export-redirection.csv');
    /**
     * The one scratch file a server-level or edge export (see ABJ_404_Solution_ServerRedirectRuleFormats) is written to.
     * Format-neutral on purpose: the browser filename travels in Content-Disposition, so a new format never
     * needs a matching name here and cleanup always recognises the file.
     */
    private const DOWNLOAD_FILE = 'server-export';
    private const GUARD_FILES = array('index.html', '.htaccess');

    /** @var string Empty after close(), making explicit/shutdown cleanup idempotent. */
    private $directory;

    private function __construct(string $directory) {
        $this->directory = $directory;
    }

    /** @return self|WP_Error A private workspace, or the actual storage failure. */
    public static function create() {
        try {
            $uploads = wp_upload_dir(null, false);
            if (!empty($uploads['error'])) {
                return self::unavailable(is_string($uploads['error']) ? $uploads['error'] : 'WordPress could not resolve uploads.');
            }
            $uploadsBase = $uploads['basedir'] ?? null;
            if (!is_string($uploadsBase) || rtrim(trim($uploadsBase), '/\\') === '') {
                return self::unavailable('WordPress supplied no uploads base directory.');
            }
            $base = ABJ_404_Solution_UploadsDirectory::path($uploadsBase);
            $failure = null;
            if (!ABJ_404_Solution_UploadsDirectory::prepare($base, $failure)) {
                return self::unavailable('Could not protect ' . $base . ' (' . $failure . ').');
            }
            $directory = $base . 'export-' . bin2hex(random_bytes(16));
            $created = ABJ_404_Solution_FileSystemService::captureFilesystemWarnings(
                static fn(): bool => mkdir($directory, 0700)
            );
            if (!$created['result']) {
                return self::unavailable('Could not create an export directory in ' . $base
                    . ' (' . ($created['warning'] ?? 'mkdir failed') . ').');
            }
            $workspace = new self($directory);
            $permissions = ABJ_404_Solution_FileSystemService::captureFilesystemWarnings(
                static fn() => fileperms($directory)
            );
            if (!is_int($permissions['result']) || ($permissions['result'] & 0077) !== 0) {
                $workspace->close();
                return self::unavailable('Could not verify private export directory permissions ('
                    . ($permissions['warning'] ?? $directory) . ').');
            }
            if (!ABJ_404_Solution_UploadsDirectory::prepare($directory, $failure)) {
                $workspace->close();
                return self::unavailable('Could not protect the export workspace (' . $failure . ').');
            }
            return $workspace;
        } catch (\Throwable $error) {
            return self::unavailable('Private export storage failed (' . (string)$error->getCode() . '): ' . $error->getMessage());
        }
    }

    /** Fixed, workspace-owned filenames; no caller-supplied path can escape it. */
    public function csvPath(string $format = 'native'): string {
        return $this->directory . DIRECTORY_SEPARATOR . (self::CSV_FILES[$format] ?? self::CSV_FILES['native']);
    }

    /**
     * Where a generated server-format export is written before it is served.
     *
     * @return string The workspace-owned path; the caller names the download in its own response headers.
     */
    public function downloadPath(): string {
        return $this->directory . DIRECTORY_SEPARATOR . self::DOWNLOAD_FILE;
    }

    /** Remove this request's workspace. Safe to call again at shutdown. */
    public function close(): void {
        if ($this->directory === '') { return; }
        self::removeDirectory($this->directory);
        $this->directory = '';
    }

    /** PHP exit/fatal shutdown still cleans up when control cannot reach finally. */
    public function __destruct() {
        $this->close();
    }

    /** Remove stale exports until the maintenance phase deadline. */
    public static function removeExpired(string $base, int $cutoff, float $deadline): bool {
        $base = rtrim($base, '/\\');
        $opened = ABJ_404_Solution_FileSystemService::captureFilesystemWarnings(
            static fn() => is_link($base) || !is_dir($base) ? false : opendir($base)
        );
        $handle = $opened['result'];
        if ($handle === false) {
            self::logCleanupWarning($base, $opened['warning']);
            return $opened['warning'] === null;
        }
        $complete = true;
        try {
            while (($name = readdir($handle)) !== false) {
                if (ABJ_404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                    return false;
                }
                if (!self::isWorkspaceName($name)) {
                    continue;
                }
                $directory = $base . DIRECTORY_SEPARATOR . $name;
                $mtime = ABJ_404_Solution_FileSystemService::captureFilesystemWarnings(
                    static fn() => is_link($directory) || !is_dir($directory) ? false : filemtime($directory)
                );
                self::logCleanupWarning($directory, $mtime['warning']);
                if ($mtime['warning'] !== null) {
                    $complete = false;
                    continue;
                }
                if (is_int($mtime['result']) && $mtime['result'] < $cutoff) {
                    $complete = self::removeDirectory($directory) !== 'failed' && $complete;
                }
            }
        } finally {
            closedir($handle);
        }
        return $complete;
    }

    /**
     * Remove workspace CSVs, the server-format download and guards, leaving foreign entries and their guards.
     * @return 'removed'|'foreign'|'failed' Absence after cleanup, a foreign entry, or an I/O failure.
     */
    public static function removeDirectory(string $directory): string {
        $directory = rtrim($directory, '/\\');
        if (!self::isWorkspaceName(basename($directory))) {
            return 'foreign';
        }
        $result = ABJ_404_Solution_FileSystemService::captureFilesystemWarnings(
            static fn(): string => self::removeOwnedFiles($directory)
        );
        self::logCleanupWarning($directory, $result['warning']);
        return $result['warning'] === null ? $result['result'] : 'failed';
    }

    /** @return 'removed'|'foreign'|'failed' */
    private static function removeOwnedFiles(string $directory): string {
        if (is_link($directory)) {
            return 'foreign';
        }
        if (!is_dir($directory)) {
            return file_exists($directory) ? 'foreign' : 'removed';
        }
        $entries = scandir($directory);
        if ($entries === false) {
            return 'failed';
        }
        $foreign = false;
        foreach (array_diff($entries, array('.', '..')) as $name) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (is_link($path) || !is_file($path)) {
                $foreign = true;
            } elseif (in_array($name, self::CSV_FILES, true) || $name === self::DOWNLOAD_FILE) {
                if (!unlink($path)) {
                    return 'failed';
                }
            } elseif (!in_array($name, self::GUARD_FILES, true)) {
                $foreign = true;
            }
        }
        if ($foreign) {
            return 'foreign';
        }
        foreach (self::GUARD_FILES as $name) {
            if (in_array($name, $entries, true) && !unlink($directory . DIRECTORY_SEPARATOR . $name)) {
                return 'failed';
            }
        }
        return rmdir($directory) ? 'removed' : 'failed';
    }

    /** Identify the exact basename used to create an export workspace. */
    public static function isWorkspaceName(string $name): bool {
        return preg_match('/\Aexport-[a-f0-9]{32}\z/', $name) === 1;
    }

    private static function unavailable(string $message): WP_Error {
        return new WP_Error('export_directory_unavailable', $message);
    }

    private static function logCleanupWarning(string $directory, ?string $warning): void {
        if ($warning !== null) {
            PhpRuntime::writeErrorLog('404 Solution: private export cleanup failed: '
                . $directory . ' (' . $warning . ')');
        }
    }
}
