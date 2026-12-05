<?php

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Relocates diagnostics from the old layout and owns their name-based cleanup.
 * A mixed-release request can autoload the migration even when its boot code
 * predates it (production report 762).
 */
final class ABJ_404_Solution_LegacyFileLocations {

    public const LOCK_KEY = 'legacy_files';

    /**
     * Move the current site's legacy files within the caller's time slice.
     * @return array{complete: bool, moved: int, deleted: int, left: list<string>}
     */
    public static function migrate(float $deadline): array {
        $result = array('complete' => false, 'moved' => 0, 'deleted' => 0, 'left' => array());
        if (ABJ_404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
            return $result;
        }
        $directory = ABJ_404_Solution_LegacyStorageLayout::uploadsDirectory();
        if ($directory === null) {
            return $result;
        }
        $old = ABJ_404_Solution_LegacyStorageLayout::previousUploadsDirectory($directory);
        $plugin = ABJ_404_Solution_LegacyStorageLayout::pluginDirectory();
        $oldPresent = ABJ_404_Solution_LegacyFilesystem::isDirectory($old);
        $pluginFiles = self::pluginFiles($plugin);
        if ($oldPresent === null || $pluginFiles === null) {
            return $result;
        }
        if (!$oldPresent && $pluginFiles === array()) {
            $result['complete'] = true;
            return $result;
        }
        if (!ABJ_404_Solution_UploadsDirectory::prepare($directory)
                || ABJ_404_Solution_LegacyFilesystem::run(static fn() => is_writable($directory), 'check destination', $directory) !== true) {
            return $result;
        }

        $sync = ABJ_404_Solution_ServiceLocator::get('sync_utils');
        $owner = $sync->synchronizerAcquireLockTry(self::LOCK_KEY);
        if ($owner === '') {
            return $result;
        }
        try {
            return self::migrateLocked(array('old' => $old, 'plugin' => $plugin, 'destination' => $directory), $deadline);
        } finally {
            $sync->synchronizerReleaseLock($owner, self::LOCK_KEY);
        }
    }

    /** Plan removal of known files from the current site's two uploads directories. */
    public static function prepareUninstall(): ?Closure {
        $directory = ABJ_404_Solution_LegacyStorageLayout::uploadsDirectory();
        if ($directory === null) {
            throw new RuntimeException('Could not resolve the legacy uploads directory.');
        }
        $plans = array();
        foreach (array($directory, ABJ_404_Solution_LegacyStorageLayout::previousUploadsDirectory($directory)) as $path) {
            $entries = self::directoryEntries($path);
            if ($entries === null) {
                throw new RuntimeException('Could not read the legacy uploads directory.');
            }
            $files = array();
            $workspaces = array();
            foreach ($entries as $name) {
                $entry = $path . $name;
                if (ABJ_404_Solution_LegacyStorageLayout::isOwnedFile($name) && ABJ_404_Solution_LegacyFilesystem::isFile($entry)) {
                    $files[] = $entry;
                } elseif (ABJ_404_Solution_RedirectExportWorkspace::isWorkspaceName($name)
                        && ABJ_404_Solution_LegacyFilesystem::isDirectory($entry) === true) {
                    $workspaces[] = $entry;
                }
            }
            if ($files !== array() || $workspaces !== array() || array_intersect($entries, ABJ_404_Solution_LegacyStorageLayout::GUARDS) !== array()) {
                $plans[$path] = array('files' => $files, 'workspaces' => $workspaces);
            }
        }
        return $plans === array() ? null : static function () use ($plans): void {
            foreach ($plans as $path => $targets) {
                $present = ABJ_404_Solution_LegacyFilesystem::isDirectory($path);
                if ($present === null) {
                    throw new RuntimeException('Could not verify the legacy uploads directory.');
                }
                if (!$present) {
                    continue;
                }
                foreach ($targets['files'] as $file) {
                    if (ABJ_404_Solution_LegacyFilesystem::isFile($file)) {
                        ABJ_404_Solution_LegacyFilesystem::unlink($file);
                    }
                    if (ABJ_404_Solution_LegacyFilesystem::exists($file)) {
                        throw new RuntimeException('Could not remove an owned legacy upload file.');
                    }
                }
                foreach ($targets['workspaces'] as $workspace) {
                    if (ABJ_404_Solution_RedirectExportWorkspace::removeDirectory($workspace) === 'failed') {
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
        $parts = self::removeInterruptedCopies($destination, $pluginFiles, $deadline);
        $result['deleted'] = $parts['deleted'];
        if (!$parts['complete']) {
            return $result;
        }
        $complete = true;
        foreach ($oldFiles as $name) {
            if (ABJ_404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                return $result;
            }
            self::tally($result, $complete, $name, self::migrateEntry($paths['old'], $destination, $name, $deadline));
        }
        foreach ($pluginFiles as $name => $taken) {
            if (ABJ_404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                return $result;
            }
            foreach (self::drainPluginFile($paths['plugin'], $destination, (string)$name, $taken, $deadline) as $outcome) {
                self::tally($result, $complete, (string)$name, $outcome);
            }
        }
        if ($complete && $result['left'] === array() && ABJ_404_Solution_LegacyFilesystem::isDirectory($paths['old']) === true) {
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
     * Remove the copies a pass left that nothing can finish. A copy is finished only from the file it was copied from,
     * which is the plugin folder file taken under its taken name; one with no such file has nothing to carry on from.
     *
     * @param array<string, string|null> $pluginFiles
     * @return array{complete: bool, deleted: int}
     */
    private static function removeInterruptedCopies(string $directory, array $pluginFiles, float $deadline): array {
        $entries = self::directoryEntries($directory);
        $deleted = 0;
        foreach ($entries ?? array() as $name) {
            if (ABJ_404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                return array('complete' => false, 'deleted' => $deleted);
            }
            if (ABJ_404_Solution_LegacyStorageLayout::isMigrationPart($name)
                    && ($pluginFiles[substr($name, 0, -5)] ?? null) === null
                    && ABJ_404_Solution_LegacyFilesystem::isFile($directory . $name)) {
                if (!ABJ_404_Solution_LegacyFilesystem::unlink($directory . $name)) {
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
        if (!ABJ_404_Solution_LegacyFilesystem::isFile($source)) {
            if (ABJ_404_Solution_RedirectExportWorkspace::isWorkspaceName($name)
                    && ABJ_404_Solution_LegacyFilesystem::isDirectory($source) === true) {
                $workspace = ABJ_404_Solution_RedirectExportWorkspace::removeDirectory($source);
                return array('removed' => 'deleted', 'foreign' => 'foreign', 'failed' => 'pending')[$workspace];
            }
            return 'foreign';
        }
        if (in_array($name, ABJ_404_Solution_LegacyStorageLayout::GUARDS, true)) {
            return 'guard';
        }
        if (ABJ_404_Solution_LegacyStorageLayout::isDebugLog($name)) {
            return self::moveDebugLog($source, $to . $name, null, $deadline);
        }
        if ($name === ABJ_404_Solution_LegacyStorageLayout::BEACON) {
            return self::moveBeacon($source, $to . $name);
        }
        if (!ABJ_404_Solution_LegacyStorageLayout::isOwnedFile($name)) {
            return 'foreign';
        }
        if (ABJ_404_Solution_LegacyStorageLayout::isSyncOwnerFile($name) && !self::isStaleOwnerFile($source)) {
            return 'pending';
        }
        return ABJ_404_Solution_LegacyFilesystem::unlink($source) ? 'deleted' : 'pending';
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
                $taken = ABJ_404_Solution_LegacyStorageLayout::takenName($name);
                if (!ABJ_404_Solution_LegacyFilesystem::rename($plugin . $name, $plugin . $taken)) {
                    // The previous release also moves its own debug file away when it rotates it: nothing left to take.
                    return ABJ_404_Solution_LegacyFilesystem::isFile($plugin . $name) ? array('pending') : $outcomes;
                }
            }
            $transferred = ABJ_404_Solution_LegacyStorageLayout::takenFile($taken)['transferred'] ?? 0;
            $outcome = $name === ABJ_404_Solution_LegacyStorageLayout::FALLBACK
                ? ABJ_404_Solution_LegacyFallbackTransfer::drain($plugin, $name, $transferred, $deadline)
                : self::moveDebugLog($plugin . $taken, $destination . $name, $destination . $name . '.part', $deadline);
            $outcomes[] = $outcome;
            if ($outcome === 'pending' || !ABJ_404_Solution_LegacyFilesystem::isFile($plugin . $name)) {
                return $outcomes;
            }
            if (ABJ_404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                $outcomes[] = 'pending';
                return $outcomes;
            }
            $taken = null;
        }
    }

    /**
     * Place a debug log in the uploads directory under its name, or under the archive name when that is taken. When both
     * are taken, the newer of the source and the archive stays as the archive.
     *
     * @param string|null $part The copy to make when the source cannot be linked into place (a plugin folder file, taken
     *        by this migration). It is built a slice at a time and kept between passes, so it is the progress.
     * @return 'moved'|'deleted'|'pending'
     */
    private static function moveDebugLog(string $source, string $destination, ?string $part, float $deadline): string {
        $name = basename($destination);
        $archive = substr($name, -12) === '.txt_old.txt' || substr($name, -8) === '_old.txt'
            ? $destination : $destination . '_old.txt';
        $ready = $part ?? $source;
        foreach (array_unique(array($destination, $archive)) as $target) {
            if (!ABJ_404_Solution_LegacyFilesystem::exists($target)) {
                $move = self::publishDebugLog($source, $target, $part, $deadline);
                if ($move !== 'collision') {
                    return $move;
                }
            }
            if (ABJ_404_Solution_LegacyFilesystem::isFile($target)
                    && ABJ_404_Solution_LegacyFilesystem::exists($ready)
                    && ABJ_404_Solution_LegacyFilesystem::sameInode($ready, $target)) {
                // An interrupted copy may have already published these bytes.
                return self::removeTaken($source, $part) ? 'deleted' : 'pending';
            }
        }
        if (!ABJ_404_Solution_LegacyFilesystem::isFile($destination) || !ABJ_404_Solution_LegacyFilesystem::isFile($archive)) {
            return 'pending';
        }
        return self::keepNewestDebugLog($source, $archive, $part, $deadline);
    }

    /**
     * Both uploads names are taken and the folder keeps one current log and one archive, so the newest bytes win: a
     * source newer than the archive replaces it, and one that is not newer is dropped. The previous release keeps
     * appending to its plugin folder log, so a later drain is newer than the one the archive already holds (KD-595).
     *
     * @return 'moved'|'deleted'|'pending' Pending when either time cannot be read: nothing is deleted on unknown.
     */
    private static function keepNewestDebugLog(string $source, string $archive, ?string $part, float $deadline): string {
        $sourceTime = ABJ_404_Solution_LegacyFilesystem::modified($source);
        $archiveTime = ABJ_404_Solution_LegacyFilesystem::modified($archive);
        if ($sourceTime === null || $archiveTime === null) {
            return 'pending';
        }
        if ($sourceTime <= $archiveTime) {
            // Older than both retained files, which is what rotation drops (DebugLogFileStore::rotateFiles()).
            return self::removeTaken($source, $part) ? 'deleted' : 'pending';
        }
        $ready = self::readyToPublish($source, $part, $deadline);
        // One rename replaces the archive, so it is never missing or half written. It consumes the copy, or the source
        // itself when there is no copy.
        if ($ready === null
                || !ABJ_404_Solution_LegacyFilesystem::run(static fn() => rename($ready, $archive), 'replace older archive', $ready)) {
            return 'pending';
        }
        return ($part === null || self::removeTaken($source, $part)) ? 'moved' : 'pending';
    }

    /**
     * The file to publish: the source itself, or a finished copy of it that carries the source's modification time, so
     * the archive ages like the bytes it holds (a later drain is compared with that time).
     */
    private static function readyToPublish(string $source, ?string $part, float $deadline): ?string {
        if ($part === null) {
            return $source;
        }
        if (ABJ_404_Solution_LegacyFilesystem::copyInSlices($source, $part, $deadline) !== 'complete') {
            return null;
        }
        $time = ABJ_404_Solution_LegacyFilesystem::modified($source);
        return $time !== null && ABJ_404_Solution_LegacyFilesystem::setModified($part, $time) ? $part : null;
    }

    /** @return 'moved'|'deleted'|'pending' */
    private static function moveBeacon(string $source, string $destination): string {
        if (ABJ_404_Solution_LegacyFilesystem::exists($destination)) {
            if (!ABJ_404_Solution_LegacyFilesystem::isFile($destination)) {
                return 'pending';
            }
            $oldTime = ABJ_404_Solution_LegacyFilesystem::modified($source);
            $currentTime = ABJ_404_Solution_LegacyFilesystem::modified($destination);
            if ($oldTime === null || $currentTime === null) {
                return 'pending';
            }
            if ($oldTime <= $currentTime) {
                return ABJ_404_Solution_LegacyFilesystem::unlink($source) ? 'deleted' : 'pending';
            }
            // The healthy drain also owns legacy_files before clearing this
            // name. A fatal recorder can only create a file when it is absent.
            return ABJ_404_Solution_LegacyFilesystem::run(static fn() => rename($source, $destination), 'replace older beacon', $source)
                ? 'moved' : 'pending';
        }
        return self::publish($source, $destination) === 'published' && ABJ_404_Solution_LegacyFilesystem::unlink($source) ? 'moved' : 'pending';
    }

    /** @return 'moved'|'collision'|'pending' */
    private static function publishDebugLog(string $source, string $destination, ?string $part, float $deadline): string {
        $ready = self::readyToPublish($source, $part, $deadline);
        if ($ready === null) {
            return 'pending';
        }
        $result = self::publish($ready, $destination);
        if ($result !== 'published') {
            return $result;
        }
        return self::removeTaken($source, $part) ? 'moved' : 'pending';
    }

    /**
     * Remove what a finished move leaves, the source first: a copy left without its source is an orphan the next pass
     * removes, while a source left without its copy would be copied again.
     */
    private static function removeTaken(string $source, ?string $part): bool {
        return ABJ_404_Solution_LegacyFilesystem::unlink($source)
            && ($part === null || !ABJ_404_Solution_LegacyFilesystem::exists($part) || ABJ_404_Solution_LegacyFilesystem::unlink($part));
    }

    /** @return 'published'|'collision'|'pending' */
    private static function publish(string $source, string $destination): string {
        if (!PhpRuntime::isFunctionAvailable('link')) {
            ABJ_404_Solution_LegacyFilesystem::report('publish legacy file', $destination, 'PHP link() is unavailable');
            return 'pending';
        }
        // A writer can create the new log or beacon between the existence
        // check and placement. link() atomically claims only an absent name.
        $linked = ABJ_404_Solution_FileSystemService::captureFilesystemWarnings(
            static fn() => PhpRuntime::hardLink($source, $destination)
        );
        if ($linked['result'] === true) {
            return 'published';
        }
        if (ABJ_404_Solution_LegacyFilesystem::exists($destination)) {
            // On network filesystems a retry can return "already exists"
            // after the first metadata operation succeeded.
            return ABJ_404_Solution_LegacyFilesystem::sameInode($source, $destination) ? 'published' : 'collision';
        }
        ABJ_404_Solution_LegacyFilesystem::report('publish legacy file', $destination, $linked['warning'] ?? 'link failed with no destination');
        return 'pending';
    }

    private static function isStaleOwnerFile(string $path): bool {
        $mtime = ABJ_404_Solution_LegacyFilesystem::modified($path);
        if ($mtime === null || ABJ_404_Solution_ServiceLocator::clock()->now() - $mtime <= ABJ_404_Solution_LeakedLockReclaimer::LOCK_STALE_CEILING_SECONDS) {
            return false;
        }
        if (substr($path, -6) !== '.guard') {
            return true;
        }
        $owner = substr($path, 0, -6);
        return !ABJ_404_Solution_LegacyFilesystem::isFile($owner) || self::isStaleOwnerFile($owner);
    }

    private static function removeDirectoryIfEmptyExceptGuards(string $directory): bool {
        $entries = self::directoryEntries($directory);
        if ($entries === null || array_diff($entries, ABJ_404_Solution_LegacyStorageLayout::GUARDS) !== array()) {
            return false;
        }
        foreach ($entries as $guard) {
            if (!ABJ_404_Solution_LegacyFilesystem::isFile($directory . $guard)) {
                return false;
            }
        }
        foreach ($entries as $guard) {
            if (!ABJ_404_Solution_LegacyFilesystem::unlink($directory . $guard)) {
                return false;
            }
        }
        return ABJ_404_Solution_LegacyFilesystem::run(static fn() => rmdir($directory), 'remove empty directory', $directory);
    }

    /** @return list<string>|null Null means the directory could not be inspected. */
    private static function directoryEntries(string $directory): ?array {
        $present = ABJ_404_Solution_LegacyFilesystem::isDirectory($directory);
        if ($present !== true) {
            return $present === false ? array() : null;
        }
        $entries = ABJ_404_Solution_LegacyFilesystem::run(static fn() => scandir($directory), 'list directory', $directory);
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
        $present = ABJ_404_Solution_LegacyFilesystem::isDirectory($directory);
        if ($present !== true) {
            return $present === false ? array() : null;
        }
        $files = ABJ_404_Solution_LegacyFilesystem::run(static fn() => glob($directory . 'abj404_debug*'),
            'list plugin legacy logs', $directory);
        if (!is_array($files)) {
            return null;
        }
        $found = array();
        foreach (array_map('basename', $files) as $name) {
            if (!ABJ_404_Solution_LegacyFilesystem::isFile($directory . $name)) {
                continue;
            }
            $taken = ABJ_404_Solution_LegacyStorageLayout::takenFile($name);
            if ($taken !== null) {
                $found[$taken['name']] = $name;
            } elseif (ABJ_404_Solution_LegacyStorageLayout::isTakenFromPluginFolder($name)) {
                $found += array($name => null);
            }
        }
        return $found;
    }
}
