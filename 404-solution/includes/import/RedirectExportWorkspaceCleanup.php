<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Recognising and removing export workspaces: the fixed names a workspace holds, and the retention and legacy-cleanup
 * walks that delete what a crashed export left behind.
 *
 * It is a class of its own, apart from ABJ404_Solution_RedirectExportWorkspace that creates them, because that class
 * shipped before these walks did: a request that began on 4.4.2 keeps its RedirectExportWorkspace in memory after an
 * update and would be asked for methods it does not declare. Delete with 4.4.3 update support: the workspace class
 * then forwards nothing and this one is the only owner.
 */
final class ABJ404_Solution_RedirectExportWorkspaceCleanup {

    public const CSV_FILES = array('native' => 'export.csv', 'redirection' => 'export-redirection.csv');
    /**
     * The one scratch file a server-level or edge export (see ABJ404_Solution_ServerRedirectRuleFormats) is written to.
     * Format-neutral on purpose: the browser filename travels in Content-Disposition, so a new format never
     * needs a matching name here and cleanup always recognises the file.
     */
    public const DOWNLOAD_FILE = 'server-export';
    private const GUARD_FILES = array('index.html', '.htaccess');

    /** Remove stale exports until the maintenance phase deadline. */
    public static function removeExpired(string $base, int $cutoff, float $deadline): bool {
        $base = rtrim($base, '/\\');
        $opened = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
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
                if (ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                    return false;
                }
                if (!self::isWorkspaceName($name)) {
                    continue;
                }
                $directory = $base . DIRECTORY_SEPARATOR . $name;
                $mtime = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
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
        $result = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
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

    private static function logCleanupWarning(string $directory, ?string $warning): void {
        if ($warning !== null) {
            PhpRuntime::writeErrorLog('404 Solution: private export cleanup failed: '
                . $directory . ' (' . $warning . ')');
        }
    }
}
