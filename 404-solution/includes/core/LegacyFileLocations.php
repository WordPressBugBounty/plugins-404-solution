<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Relocates diagnostics from the old layout and owns their name-based cleanup.
 * A mixed-release request can autoload the migration even when its boot code
 * predates it (production report 762).
 */
final class ABJ404_Solution_LegacyFileLocations {

    public const LOCK_KEY = 'legacy_files';

    private const CLAIM_SUFFIX = '.claim';

    /** A lock file the 4.4.2 file-mode locks left behind is removed once it is older than this, in seconds: no critical
     * section legitimately held a lock longer (the synchronizer's own ceiling was 300). */
    private const LOCK_FILE_STALE_SECONDS = 300;

    /**
     * Move the current site's legacy files within the caller's time slice.
     * @param bool $maintenanceLeaseHeld The maintenance stage already holds the lease used for daily log rotation.
     * @return array{complete: bool, moved: int, deleted: int, left: list<string>}
     */
    public static function migrate(float $deadline, bool $maintenanceLeaseHeld = false): array {
        $result = array('complete' => false, 'moved' => 0, 'deleted' => 0, 'left' => array());
        if (ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
            return $result;
        }
        $directory = ABJ404_Solution_LegacyStorageLayout::uploadsDirectory();
        if ($directory === null) {
            return $result;
        }
        $old = ABJ404_Solution_LegacyStorageLayout::previousUploadsDirectory($directory);
        $plugin = ABJ404_Solution_LegacyStorageLayout::pluginDirectory();
        $oldPresent = ABJ404_Solution_LegacyFilesystem::isDirectory($old);
        $pluginFiles = self::pluginFiles($plugin);
        if ($oldPresent === null || $pluginFiles === null) {
            return $result;
        }
        if (!$oldPresent && $pluginFiles === array()) {
            $result['complete'] = true;
            return $result;
        }
        if (!ABJ404_Solution_UploadsDirectory::prepare($directory)
                || ABJ404_Solution_LegacyFilesystem::run(static fn() => is_writable($directory), 'check destination', $directory) !== true) {
            return $result;
        }

        $sync = ABJ404_Solution_ServiceLocator::get('sync_utils');
        $maintenance = '';
        if (!$maintenanceLeaseHeld) {
            // An upgrade can load this file through the previous release's class map.
            require_once __DIR__ . '/BackgroundLockNames.php';
            $maintenance = $sync->synchronizerAcquireLockTry(ABJ404_Solution_BackgroundLockNames::MAINTENANCE_PASS);
            if ($maintenance === '') {
                return $result;
            }
        }
        try {
            $owner = $sync->synchronizerAcquireLockTry(self::LOCK_KEY);
            if ($owner === '') {
                return $result;
            }
            try {
                return self::migrateLocked(array('old' => $old, 'plugin' => $plugin, 'destination' => $directory), $deadline);
            } finally {
                $sync->synchronizerReleaseLock($owner, self::LOCK_KEY);
            }
        } finally {
            if ($maintenance !== '') {
                $sync->synchronizerReleaseLock($maintenance, ABJ404_Solution_BackgroundLockNames::MAINTENANCE_PASS);
            }
        }
    }

    /** Plan removal of known files from the current site's two uploads directories. */
    public static function prepareUninstall(): ?Closure {
        $directory = ABJ404_Solution_LegacyStorageLayout::uploadsDirectory();
        if ($directory === null) {
            throw new RuntimeException('Could not resolve the legacy uploads directory.');
        }
        $plans = array();
        $old = ABJ404_Solution_LegacyStorageLayout::previousUploadsDirectory($directory);
        $suffixes = array(
            $directory => ABJ404_Solution_LegacyDiagnosticTransfer::UPLOAD_COPY_SUFFIX,
            $old => self::CLAIM_SUFFIX,
        );
        foreach ($suffixes as $path => $suffix) {
            $entries = self::directoryEntries($path);
            if ($entries === null) {
                throw new RuntimeException('Could not read the legacy uploads directory.');
            }
            $files = array();
            $workspaces = array();
            foreach ($entries as $name) {
                $entry = $path . $name;
                if ((ABJ404_Solution_LegacyStorageLayout::isOwnedFile($name) || self::uploadDiagnosticName($name, $suffix) !== null)
                        && ABJ404_Solution_LegacyFilesystem::isFile($entry)) {
                    $files[] = $entry;
                } elseif (ABJ404_Solution_RedirectExportWorkspaceCleanup::isWorkspaceName($name)
                        && ABJ404_Solution_LegacyFilesystem::isDirectory($entry) === true) {
                    $workspaces[] = $entry;
                }
            }
            if ($files !== array() || $workspaces !== array() || array_intersect($entries, ABJ404_Solution_LegacyStorageLayout::GUARDS) !== array()) {
                $plans[$path] = array('files' => $files, 'workspaces' => $workspaces);
            }
        }
        return $plans === array() ? null : static function () use ($plans): void {
            foreach ($plans as $path => $targets) {
                $present = ABJ404_Solution_LegacyFilesystem::isDirectory($path);
                if ($present === null) {
                    throw new RuntimeException('Could not verify the legacy uploads directory.');
                }
                if (!$present) {
                    continue;
                }
                foreach ($targets['files'] as $file) {
                    if (ABJ404_Solution_LegacyFilesystem::isFile($file)) {
                        ABJ404_Solution_LegacyFilesystem::unlink($file);
                    }
                    if (ABJ404_Solution_LegacyFilesystem::exists($file)) {
                        throw new RuntimeException('Could not remove an owned legacy upload file.');
                    }
                }
                foreach ($targets['workspaces'] as $workspace) {
                    if (ABJ404_Solution_RedirectExportWorkspaceCleanup::removeDirectory($workspace) === 'failed') {
                        throw new RuntimeException('Could not remove an owned export workspace.');
                    }
                }
                self::removeDirectoryIfEmptyExceptGuards($path);
            }
        };
    }

    /**
     * @param array{old: string, plugin: string, destination: string} $paths
     * @return array{complete: bool, moved: int, deleted: int, left: list<string>}
     */
    private static function migrateLocked(array $paths, float $deadline): array {
        $result = array('complete' => false, 'moved' => 0, 'deleted' => 0, 'left' => array());
        $destination = $paths['destination'];
        $oldFiles = self::directoryEntries($paths['old']);
        $pluginFiles = self::pluginFiles($paths['plugin']);
        if ($oldFiles === null || $pluginFiles === null) {
            return $result;
        }
        $parts = self::removeInterruptedCopies($destination, $oldFiles, $pluginFiles, $deadline);
        $result['deleted'] = $parts['deleted'];
        if (!$parts['complete']) {
            return $result;
        }
        $complete = true;
        foreach ($oldFiles as $name) {
            if (ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                return $result;
            }
            self::tally($result, $complete, $name, self::migrateEntry($paths['old'], $destination, $name, $deadline));
        }
        foreach ($pluginFiles as $name => $taken) {
            if (ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                return $result;
            }
            foreach (self::drainPluginFile($paths['plugin'], $destination, (string)$name, $taken, $deadline) as $outcome) {
                self::tally($result, $complete, (string)$name, $outcome);
            }
        }
        if ($complete && $result['left'] === array() && ABJ404_Solution_LegacyFilesystem::isDirectory($paths['old']) === true) {
            $complete = self::removeDirectoryIfEmptyExceptGuards($paths['old']);
        }
        if ($complete && $result['left'] !== array()) {
            abj404_logPhpFallback('logger-internal', 'Legacy uploads directory retained with '
                . count($result['left']) . ' foreign entries.');
        }
        $result['complete'] = $complete;
        return $result;
    }

    /**
     * @param array{complete: bool, moved: int, deleted: int, left: list<string>} $result
     */
    private static function tally(array &$result, bool &$complete, string $name, string $outcome): void {
        if ($outcome === 'pending') {
            $complete = false;
        } elseif ($outcome === 'foreign') {
            $result['left'][] = $name;
        } elseif ($outcome === 'moved' || $outcome === 'deleted') {
            $result[$outcome]++;
        }
    }

    /**
     * Remove staged copies whose claimed source no longer exists.
     *
     * @param list<string> $oldFiles
     * @param array<string, string|null> $pluginFiles
     * @return array{complete: bool, deleted: int}
     */
    private static function removeInterruptedCopies(string $directory, array $oldFiles, array $pluginFiles, float $deadline): array {
        $entries = self::directoryEntries($directory);
        $deleted = 0;
        foreach ($entries ?? array() as $name) {
            if (ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                return array('complete' => false, 'deleted' => $deleted);
            }
            $upload = self::uploadDiagnosticName($name, ABJ404_Solution_LegacyDiagnosticTransfer::UPLOAD_COPY_SUFFIX);
            $orphan = $upload !== null
                ? !in_array($upload . self::CLAIM_SUFFIX, $oldFiles, true)
                : ABJ404_Solution_LegacyStorageLayout::isMigrationPart($name) && ($pluginFiles[substr($name, 0, -5)] ?? null) === null;
            if ($orphan && ABJ404_Solution_LegacyFilesystem::isFile($directory . $name)) {
                if (!ABJ404_Solution_LegacyFilesystem::unlink($directory . $name)) {
                    return array('complete' => false, 'deleted' => $deleted);
                }
                $deleted++;
            }
        }
        return array('complete' => $entries !== null, 'deleted' => $deleted);
    }

    /** @return 'moved'|'deleted'|'guard'|'pending'|'foreign' */
    private static function migrateEntry(string $from, string $to, string $name, float $deadline): string {
        $source = $from . $name;
        if (!ABJ404_Solution_LegacyFilesystem::isFile($source)) {
            if (ABJ404_Solution_RedirectExportWorkspaceCleanup::isWorkspaceName($name)
                    && ABJ404_Solution_LegacyFilesystem::isDirectory($source) === true) {
                $workspace = ABJ404_Solution_RedirectExportWorkspaceCleanup::removeDirectory($source);
                return array('removed' => 'deleted', 'foreign' => 'foreign', 'failed' => 'pending')[$workspace];
            }
            return 'foreign';
        }
        if (in_array($name, ABJ404_Solution_LegacyStorageLayout::GUARDS, true)) {
            return 'guard';
        }
        $diagnostic = self::uploadDiagnosticName($name) ?? self::uploadDiagnosticName($name, self::CLAIM_SUFFIX);
        if ($diagnostic !== null) {
            if ($diagnostic === $name) {
                // Old writers can recreate the original name while a copy is in progress.
                $claim = $source . self::CLAIM_SUFFIX;
                if (ABJ404_Solution_LegacyFilesystem::exists($claim)
                        || !ABJ404_Solution_LegacyFilesystem::rename($source, $claim)) {
                    return 'pending';
                }
                $source = $claim;
            }
            return $diagnostic === ABJ404_Solution_LegacyStorageLayout::BEACON
                ? ABJ404_Solution_LegacyDiagnosticTransfer::moveBeacon($source, $to . $diagnostic, $deadline)
                : ABJ404_Solution_LegacyDiagnosticTransfer::moveDebugLog($source, $to . $diagnostic, null, $deadline);
        }
        if (!ABJ404_Solution_LegacyStorageLayout::isOwnedFile($name)) {
            return 'foreign';
        }
        if (ABJ404_Solution_LegacyStorageLayout::isSyncOwnerFile($name) && !self::isStaleOwnerFile($source)) {
            return 'pending';
        }
        return ABJ404_Solution_LegacyFilesystem::unlink($source) ? 'deleted' : 'pending';
    }

    private static function uploadDiagnosticName(string $name, string $suffix = ''): ?string {
        if ($suffix !== '') {
            if (substr($name, -strlen($suffix)) !== $suffix) {
                return null;
            }
            $name = substr_replace($name, '', -strlen($suffix));
        }
        return $name === ABJ404_Solution_LegacyStorageLayout::BEACON || ABJ404_Solution_LegacyStorageLayout::isDebugLog($name)
            ? $name : null;
    }

    /**
     * Take a plugin folder file the previous release appends to, then move it. The previous release writes without the
     * lock this migration holds, so the file is renamed (see LegacyStorageLayout::takenName) before a byte of it is read.
     * A writer that opened the name meanwhile creates a new file under it, which is taken in turn once this one is done.
     *
     * @param string|null $taken The name the file is under when an earlier pass already took it.
     * @return list<'moved'|'deleted'|'pending'> One outcome per file taken; a taken file that is not done ends the list.
     */
    private static function drainPluginFile(string $plugin, string $destination, string $name, ?string $taken,
                                            float $deadline): array {
        $outcomes = array();
        while (true) {
            if ($taken === null) {
                $taken = ABJ404_Solution_LegacyStorageLayout::takenName($name);
                if (!ABJ404_Solution_LegacyFilesystem::rename($plugin . $name, $plugin . $taken)) {
                    // The previous release also moves its own debug file away when it rotates it: nothing left to take.
                    return ABJ404_Solution_LegacyFilesystem::isFile($plugin . $name) ? array('pending') : $outcomes;
                }
            }
            $transferred = ABJ404_Solution_LegacyStorageLayout::takenFile($taken)['transferred'] ?? 0;
            $outcome = $name === ABJ404_Solution_LegacyStorageLayout::FALLBACK
                ? ABJ404_Solution_LegacyFallbackTransfer::drain($plugin, $name, $transferred, $deadline)
                : ABJ404_Solution_LegacyDiagnosticTransfer::moveDebugLog(
                    $plugin . $taken, $destination . $name, $destination . $name . '.part', $deadline
                );
            $outcomes[] = $outcome;
            if ($outcome === 'pending' || !ABJ404_Solution_LegacyFilesystem::isFile($plugin . $name)) {
                return $outcomes;
            }
            if (ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                $outcomes[] = 'pending';
                return $outcomes;
            }
            $taken = null;
        }
    }

    private static function isStaleOwnerFile(string $path): bool {
        $mtime = ABJ404_Solution_LegacyFilesystem::modified($path);
        if ($mtime === null || ABJ404_Solution_ServiceLocator::clock()->now() - $mtime <= self::LOCK_FILE_STALE_SECONDS) {
            return false;
        }
        if (substr($path, -6) !== '.guard') {
            return true;
        }
        $owner = substr($path, 0, -6);
        return !ABJ404_Solution_LegacyFilesystem::isFile($owner) || self::isStaleOwnerFile($owner);
    }

    private static function removeDirectoryIfEmptyExceptGuards(string $directory): bool {
        $entries = self::directoryEntries($directory);
        if ($entries === null || array_diff($entries, ABJ404_Solution_LegacyStorageLayout::GUARDS) !== array()) {
            return false;
        }
        foreach ($entries as $guard) {
            if (!ABJ404_Solution_LegacyFilesystem::isFile($directory . $guard)) {
                return false;
            }
        }
        foreach ($entries as $guard) {
            if (!ABJ404_Solution_LegacyFilesystem::unlink($directory . $guard)) {
                return false;
            }
        }
        return ABJ404_Solution_LegacyFilesystem::run(static fn() => rmdir($directory), 'remove empty directory', $directory);
    }

    /** @return list<string>|null Null means the directory could not be inspected. */
    private static function directoryEntries(string $directory): ?array {
        $present = ABJ404_Solution_LegacyFilesystem::isDirectory($directory);
        if ($present !== true) {
            return $present === false ? array() : null;
        }
        $entries = ABJ404_Solution_LegacyFilesystem::run(static fn() => scandir($directory), 'list directory', $directory);
        return is_array($entries) ? array_values(array_diff($entries, array('.', '..'))) : null;
    }

    /**
     * The only names ever read from the plugin folder: the files the previous release appends to, and the names this
     * migration gave them when it took them.
     *
     * @return array<string, string|null>|null Each file by its original name, with the name it is under now when it was
     *         already taken (null while it is untaken). Null means the folder could not be inspected.
     */
    private static function pluginFiles(string $directory): ?array {
        if ($directory === '') {
            return array();
        }
        $present = ABJ404_Solution_LegacyFilesystem::isDirectory($directory);
        if ($present !== true) {
            return $present === false ? array() : null;
        }
        $files = ABJ404_Solution_LegacyFilesystem::run(static fn() => glob($directory . 'abj404_debug*'),
            'list plugin legacy logs', $directory);
        if (!is_array($files)) {
            return null;
        }
        $found = array();
        foreach (array_map('basename', $files) as $name) {
            if (!ABJ404_Solution_LegacyFilesystem::isFile($directory . $name)) {
                continue;
            }
            $taken = ABJ404_Solution_LegacyStorageLayout::takenFile($name);
            if ($taken !== null) {
                $found[$taken['name']] = $name;
            } elseif (ABJ404_Solution_LegacyStorageLayout::isTakenFromPluginFolder($name)) {
                $found += array($name => null);
            }
        }
        return $found;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LegacyFileLocations::class);
}
