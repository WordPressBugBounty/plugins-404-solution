<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Filesystem boundary for confidential, request-owned export scratch files.
 *
 * Each export gets an unguessable directory in the guarded plugin uploads.
 * Normal returns, exceptions and PHP shutdown remove it. Daily retention
 * removes workspaces left when PHP cannot run its shutdown handlers.
 */
final class ABJ404_Solution_RedirectExportWorkspace {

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
            $base = ABJ404_Solution_UploadsDirectory::path($uploadsBase);
            $failure = null;
            if (!ABJ404_Solution_UploadsDirectory::prepare($base, $failure)) {
                return self::unavailable('Could not protect ' . $base . ' (' . $failure . ').');
            }
            $directory = $base . 'export-' . bin2hex(random_bytes(16));
            $created = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
                static fn(): bool => mkdir($directory, 0700)
            );
            if (!$created['result']) {
                return self::unavailable('Could not create an export directory in ' . $base
                    . ' (' . ($created['warning'] ?? 'mkdir failed') . ').');
            }
            $workspace = new self($directory);
            $permissions = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
                static fn() => fileperms($directory)
            );
            if (!is_int($permissions['result']) || ($permissions['result'] & 0077) !== 0) {
                $workspace->close();
                return self::unavailable('Could not verify private export directory permissions ('
                    . ($permissions['warning'] ?? $directory) . ').');
            }
            if (!ABJ404_Solution_UploadsDirectory::prepare($directory, $failure)) {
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
        return $this->directory . DIRECTORY_SEPARATOR . (ABJ404_Solution_RedirectExportWorkspaceCleanup::CSV_FILES[$format] ?? ABJ404_Solution_RedirectExportWorkspaceCleanup::CSV_FILES['native']);
    }

    /**
     * Where a generated server-format export is written before it is served.
     *
     * @return string The workspace-owned path; the caller names the download in its own response headers.
     */
    public function downloadPath(): string {
        return $this->directory . DIRECTORY_SEPARATOR . ABJ404_Solution_RedirectExportWorkspaceCleanup::DOWNLOAD_FILE;
    }

    /** Remove this request's workspace. Safe to call again at shutdown. */
    public function close(): void {
        if ($this->directory === '') { return; }
        ABJ404_Solution_RedirectExportWorkspaceCleanup::removeDirectory($this->directory);
        $this->directory = '';
    }

    /** PHP exit/fatal shutdown still cleans up when control cannot reach finally. */
    public function __destruct() {
        $this->close();
    }

    /** Forwards for a 4.4.3 caller; current code asks ABJ404_Solution_RedirectExportWorkspaceCleanup. Delete with 4.4.3 update support. */
    public static function removeExpired(string $base, int $cutoff, float $deadline): bool {
        return ABJ404_Solution_RedirectExportWorkspaceCleanup::removeExpired($base, $cutoff, $deadline);
    }

    /**
     * Forwards for a 4.4.3 caller. Delete with 4.4.3 update support.
     * @return 'removed'|'foreign'|'failed'
     */
    public static function removeDirectory(string $directory): string {
        return ABJ404_Solution_RedirectExportWorkspaceCleanup::removeDirectory($directory);
    }

    /** Forwards for a 4.4.3 caller. Delete with 4.4.3 update support. */
    public static function isWorkspaceName(string $name): bool {
        return ABJ404_Solution_RedirectExportWorkspaceCleanup::isWorkspaceName($name);
    }

    private static function unavailable(string $message): WP_Error {
        return new WP_Error('export_directory_unavailable', $message);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectExportWorkspace::class);
}
