<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

/** Publishes diagnostic files taken from legacy storage into the current uploads directory. */
final class ABJ404_Solution_LegacyDiagnosticTransfer {

    public const UPLOAD_COPY_SUFFIX = '.upload.part';
    private const ARCHIVE_SUFFIX = '_old.txt';
    private const ROTATED_SUFFIX = '.txt_old.txt';

    /**
     * Place a debug log in the uploads directory under its name, or under the archive name when that is taken. When both
     * are taken, the newer of the source and the archive stays as the archive.
     *
     * @param string|null $part The copy to make when the source cannot be linked into place (a plugin folder file, taken
     *        by this migration). It is built a slice at a time and kept between passes, so it is the progress.
     * @return 'moved'|'deleted'|'pending'
     */
    public static function moveDebugLog(string $source, string $destination, ?string $part, float $deadline): string {
        $name = basename($destination);
        $archive = substr($name, -strlen(self::ARCHIVE_SUFFIX)) === self::ARCHIVE_SUFFIX
            ? $destination : $destination . self::ARCHIVE_SUFFIX;
        $ready = $part ?? $source;
        $copy = $part ?? $destination . self::UPLOAD_COPY_SUFFIX;
        foreach (array_unique(array($destination, $archive)) as $target) {
            if (!ABJ404_Solution_LegacyFilesystem::exists($target)) {
                $move = self::publishDebugLog($source, $target, $part, $copy, $deadline);
                if ($move !== 'collision') {
                    return $move;
                }
            }
            if (ABJ404_Solution_LegacyFilesystem::isFile($target)
                    && ABJ404_Solution_LegacyFilesystem::exists($ready)
                    && ABJ404_Solution_LegacyFilesystem::sameInode($ready, $target)) {
                // An interrupted copy may have already published these bytes.
                return self::removeTaken($source, $copy) ? 'deleted' : 'pending';
            }
        }
        if (!ABJ404_Solution_LegacyFilesystem::isFile($destination) || !ABJ404_Solution_LegacyFilesystem::isFile($archive)) {
            return 'pending';
        }
        return self::keepNewestDebugLog($source, $archive, $copy, $deadline);
    }

    /**
     * Both uploads names are taken and the folder keeps one current log and one archive, so the newest bytes win: a
     * source newer than the archive replaces it, and one that is not newer is dropped. The previous release keeps
     * appending to its plugin folder log, so a later drain is newer than the one the archive already holds (KD-595).
     *
     * @return 'moved'|'deleted'|'pending' Pending when either time cannot be read: nothing is deleted on unknown.
     */
    private static function keepNewestDebugLog(string $source, string $archive, string $copy, float $deadline): string {
        return self::withArchiveLock($archive, static function () use ($source, $archive, $copy, $deadline): string {
            if (!ABJ404_Solution_LegacyFilesystem::isFile($archive)) {
                return 'pending';
            }
            $sourceTime = ABJ404_Solution_LegacyFilesystem::modified($source);
            $archiveTime = ABJ404_Solution_LegacyFilesystem::modified($archive);
            if ($sourceTime === null || $archiveTime === null) {
                return 'pending';
            }
            if ($sourceTime <= $archiveTime) {
                return self::removeTaken($source, $copy) ? 'deleted' : 'pending';
            }
            $ready = self::readyToPublish($source, $copy, $deadline);
            return $ready !== null && self::promote($ready, $archive) && self::removeTaken($source, $copy)
                ? 'moved' : 'pending';
        });
    }

    /**
     * The file to publish: the source itself, or a finished copy of it that carries the source's modification time, so
     * the archive ages like the bytes it holds (a later drain is compared with that time).
     */
    private static function readyToPublish(string $source, ?string $part, float $deadline): ?string {
        if ($part === null) {
            return $source;
        }
        if ((ABJ404_Solution_LegacyFilesystem::exists($part) && !ABJ404_Solution_LegacyFilesystem::isFile($part))
                || ABJ404_Solution_LegacyFilesystem::copyInSlices($source, $part, $deadline) !== 'complete') {
            return null;
        }
        $time = ABJ404_Solution_LegacyFilesystem::modified($source);
        return $time !== null && ABJ404_Solution_LegacyFilesystem::setModified($part, $time) ? $part : null;
    }

    /** @return 'moved'|'deleted'|'pending' */
    public static function moveBeacon(string $source, string $destination, float $deadline): string {
        $copy = $destination . self::UPLOAD_COPY_SUFFIX;
        $stage = static fn() => self::readyToPublish($source, $copy, $deadline);
        if (!ABJ404_Solution_LegacyFilesystem::exists($destination)) {
            return self::publish($source, $destination, $stage) === 'published' && self::removeTaken($source, $copy)
                ? 'moved' : 'pending';
        }
        if (!ABJ404_Solution_LegacyFilesystem::isFile($destination)) {
            return 'pending';
        }
        $oldTime = ABJ404_Solution_LegacyFilesystem::modified($source);
        $currentTime = ABJ404_Solution_LegacyFilesystem::modified($destination);
        $size = ABJ404_Solution_LegacyFilesystem::size($destination);
        if ($oldTime === null || $currentTime === null || $size === null) {
            return 'pending';
        }
        if ($size === 0) {
            // A fatal writer may still be filling this name. Use the reporter's grace period for empty files.
            if (ABJ404_Solution_ServiceLocator::clock()->now() - $currentTime
                    <= ABJ404_Solution_CrashBeaconReporter::CORRUPT_DISCARD_AGE_SECONDS) {
                return 'pending';
            }
        } elseif ($oldTime <= $currentTime) {
            return self::removeTaken($source, $copy) ? 'deleted' : 'pending';
        }
        // The healthy drain also owns legacy_files. The fatal writer can only open a free name.
        $ready = $stage();
        return $ready !== null && self::promote($ready, $destination) && self::removeTaken($source, $copy)
            ? 'moved' : 'pending';
    }

    /** @return 'moved'|'collision'|'pending' */
    private static function publishDebugLog(string $source, string $destination, ?string $part, string $copy,
                                            float $deadline): string {
        $ready = self::readyToPublish($source, $part, $deadline);
        if ($ready === null) {
            return 'pending';
        }
        $result = self::publish($ready, $destination, static fn() => $part !== null
            ? $ready : self::readyToPublish($source, $copy, $deadline));
        if ($result !== 'published') {
            return $result;
        }
        return self::removeTaken($source, $copy) ? 'moved' : 'pending';
    }

    /**
     * Remove what a finished move leaves, the source first: a copy left without its source is an orphan the next pass
     * removes, while a source left without its copy would be copied again.
     */
    private static function removeTaken(string $source, string $part): bool {
        return ABJ404_Solution_LegacyFilesystem::unlink($source)
            && (!ABJ404_Solution_LegacyFilesystem::exists($part) || ABJ404_Solution_LegacyFilesystem::unlink($part));
    }

    /**
     * @param (callable(): ?string)|null $stage Prepare a finished copy in the destination directory on demand.
     * @return 'published'|'collision'|'pending'
     */
    private static function publish(string $source, string $destination, ?callable $stage = null): string {
        if (PhpRuntime::isFunctionAvailable('link')) {
            $linked = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
                static fn() => PhpRuntime::hardLink($source, $destination)
            );
            if ($linked['result'] === true) {
                return 'published';
            }
        }
        if (ABJ404_Solution_LegacyFilesystem::exists($destination)) {
            // Network storage can report a failed link after creating it.
            return ABJ404_Solution_LegacyFilesystem::sameInode($source, $destination) ? 'published' : 'collision';
        }
        $ready = $stage === null ? null : $stage();
        if ($ready === null) {
            return 'pending';
        }
        if (substr($destination, -strlen(self::ROTATED_SUFFIX)) === self::ROTATED_SUFFIX) {
            return self::withArchiveLock($destination, static function () use ($ready, $destination): string {
                if (ABJ404_Solution_LegacyFilesystem::exists($destination)) {
                    return 'collision';
                }
                return self::promote($ready, $destination) ? 'published' : 'pending';
            });
        }
        return self::publishAtWriterName($ready, $destination);
    }

    /**
     * FileLog rotates under its active log's sidecar lock. The old _old.txt spelling is only read by the migration.
     *
     * @template T of string
     * @param callable(): T $operation
     * @return T|'pending'
     */
    private static function withArchiveLock(string $archive, callable $operation): string {
        if (substr($archive, -strlen(self::ROTATED_SUFFIX)) !== self::ROTATED_SUFFIX) {
            return $operation();
        }
        $lockPath = substr($archive, 0, -strlen(self::ARCHIVE_SUFFIX)) . '.lock';
        $opened = self::openStream($lockPath, 'c');
        $lock = $opened['handle'];
        if ($lock === null) {
            ABJ404_Solution_LegacyFilesystem::report('open log rotation lock', $lockPath, $opened['failure'] ?? 'open failed');
            return 'pending';
        }
        try {
            return ABJ404_Solution_LegacyFilesystem::run(static fn() => $lock->flock(LOCK_EX | LOCK_NB), 'lock log rotation', $lockPath)
                ? $operation() : 'pending';
        } finally {
            $lock = null;
        }
    }

    /**
     * Open a file through SplFileObject, which PHP offers whether or not the host has disabled fopen(). The handle
     * closes when its last reference goes.
     *
     * @return array{handle: SplFileObject|null, failure: string|null} The reason when the file could not be opened.
     */
    private static function openStream(string $path, string $mode): array {
        // fopen() creates first where it can, for the reason given at LegacyFilesystem::open().
        if (function_exists('fopen') && is_resource($created = @fopen($path, $mode))) {
            fclose($created);
            $mode = $mode === 'xb' ? 'r+b' : $mode;
        }
        try {
            return array('handle' => new SplFileObject($path, $mode), 'failure' => null);
        } catch (Exception $error) {
            return array('handle' => null, 'failure' => $error->getMessage());
        }
    }

    /** @return 'published'|'collision'|'pending' */
    private static function publishAtWriterName(string $ready, string $destination): string {
        // The fatal recorder also uses exclusive creation. The active log writer instead locks and checks its inode.
        $opened = self::openStream($destination, 'xb');
        $claim = $opened['handle'];
        if ($claim === null) {
            if (ABJ404_Solution_LegacyFilesystem::exists($destination)) {
                return 'collision';
            }
            ABJ404_Solution_LegacyFilesystem::report('reserve legacy file', $destination, $opened['failure'] ?? 'exclusive create failed');
            return 'pending';
        }
        try {
            if (basename($destination) !== ABJ404_Solution_LegacyStorageLayout::BEACON) {
                if (!ABJ404_Solution_LegacyFilesystem::run(static fn() => $claim->flock(LOCK_EX | LOCK_NB), 'lock active log', $destination)) {
                    return 'pending';
                }
                $held = ABJ404_Solution_LegacyFilesystem::run(static fn() => $claim->fstat(), 'inspect log reservation', $destination);
                clearstatcache(true, $destination);
                $named = ABJ404_Solution_LegacyFilesystem::run(static fn() => lstat($destination), 'inspect active log', $destination);
                if (!is_array($held) || !is_array($named)) {
                    return 'pending';
                }
                if ($held['size'] !== 0 || $held['ino'] === 0 || $held['ino'] !== $named['ino'] || $held['dev'] !== $named['dev']) {
                    return 'collision';
                }
            }
            return self::promote($ready, $destination) ? 'published' : 'pending';
        } finally {
            $claim = null;
        }
    }

    private static function promote(string $ready, string $destination): bool {
        return ABJ404_Solution_LegacyFilesystem::run(static fn() => rename($ready, $destination), 'publish legacy file', $destination);
    }
}
