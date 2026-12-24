<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Reads and clears the pending schema-v1 beacon written by shared capture.
 * The file lives in the plugin's uploads directory and survives updates.
 * The drain and degraded admin page read it after the failing request.
 */
class ABJ404_Solution_CrashBeaconStore {

    /** Predictable filename; the file contents are PII-redacted at rest, so a
     *  predictable path in a possibly-public uploads dir discloses nothing
     *  sensitive (consistent with the sibling abj404_debug.zip). */
    const FILE_NAME = 'abj404_crash_beacon.json';

    /** Refuse to read a file larger than this. A predictable-path file could be
     *  bloated by a corrupted write or an unrelated process; a real beacon is a
     *  few hundred bytes. */
    const MAX_READ_BYTES = 8192;

    /** @var string absolute path to the beacon file. */
    private $filePath;

    /**
     * @param string $filePath absolute path to the beacon JSON file.
     */
    public function __construct(string $filePath) {
        // Early capture only needs FILE_NAME. Load read-side dependencies
        // here so the degraded admin reader also works without autoloading.
        if (class_exists('ABJ404_Solution_ReleaseBoundary', false) && ABJ404_Solution_ReleaseBoundary::replaced()) {
            throw new RuntimeException('Plugin files were replaced before opening the crash beacon store');
        }
        require_once __DIR__ . '/CrashBeacon.php';
        require_once dirname(__DIR__) . '/core/FileSystemService.php';
        require_once dirname(__DIR__) . '/core/HostFilesystemCall.php';
        $this->filePath = $filePath;
    }

    /**
     * Resolve the store for the current site on a HEALTHY request. Prefers the
     * path cached at boot; falls back to resolving through WP. Do NOT use this in
     * the fatal handler (it may call wp_upload_dir()).
     *
     * @return self
     */
    public static function forCurrentSite(): self {
        $cached = isset($GLOBALS['abj404_crash_beacon_path']) && is_string($GLOBALS['abj404_crash_beacon_path'])
            ? $GLOBALS['abj404_crash_beacon_path'] : '';
        if ($cached !== '') {
            return new self($cached);
        }
        $dir = function_exists('abj404_getUploadsDir') ? abj404_getUploadsDir() : '';
        return new self(rtrim((string)$dir, '/\\') . DIRECTORY_SEPARATOR . self::FILE_NAME);
    }

    /** @return string */
    public function filePath(): string {
        return $this->filePath;
    }

    /** @return bool */
    public function exists(): bool {
        $result = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(function () { return is_file($this->filePath); });
        self::reportFilesystemWarning('crash-beacon exists', $result['warning']);
        return (bool)$result['result'];
    }

    /**
     * Last-modified epoch seconds, or null if the file is absent/unstatable.
     * Used by the drain to age-gate the discard of a corrupt/partial file so a
     * file caught mid-write is not deleted before its writer finishes.
     *
     * @return int|null
     */
    public function modifiedAt(): ?int {
        $exists = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(function () { return is_file($this->filePath); });
        self::reportFilesystemWarning('crash-beacon modifiedAt existence check', $exists['warning']);
        if (!$exists['result']) {
            return null;
        }
        $mtime = ABJ404_Solution_HostFilesystemCall::filemtime($this->filePath);
        self::reportFilesystemWarning('crash-beacon modifiedAt stat', $mtime['warning']);
        $m = $mtime['result'];
        return $m === false ? null : (int)$m;
    }

    /**
     * Read the pending beacon. Runs only on a healthy request, so failures are
     * surfaced via status rather than silently suppressed.
     *
     * Status values:
     *   'absent'     no file.
     *   'oversized'  file exceeds MAX_READ_BYTES (refused).
     *   'unreadable' file present but could not be read or was empty (possibly mid-write).
     *   'future'     a newer beacon_schema_version: LEAVE IT (a compatible version drains it).
     *   'corrupt'    present, readable, but not a valid known-version beacon.
     *   'ok'         parsed.
     *
     * @return array{beacon: ABJ404_Solution_CrashBeacon|null, status: string}
     */
    public function read(): array {
        $exists = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(function () { return is_file($this->filePath); });
        self::reportFilesystemWarning('crash-beacon read existence check', $exists['warning']);
        if (!$exists['result']) {
            return array('beacon' => null, 'status' => 'absent');
        }
        $sizeResult = ABJ404_Solution_HostFilesystemCall::filesize($this->filePath);
        self::reportFilesystemWarning('crash-beacon read size', $sizeResult['warning']);
        $size = $sizeResult['result'];
        if ($size === false || $size > self::MAX_READ_BYTES) {
            return array('beacon' => null, 'status' => 'oversized');
        }
        $read = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(function () { return file_get_contents($this->filePath); });
        self::reportFilesystemWarning('crash-beacon read contents', $read['warning']);
        $raw = $read['result'];
        if (!is_string($raw) || $raw === '') {
            return array('beacon' => null, 'status' => 'unreadable');
        }
        $decoded = json_decode($raw, true);
        $beacon = ABJ404_Solution_CrashBeacon::fromArray($decoded);
        if ($beacon instanceof ABJ404_Solution_CrashBeacon) {
            return array('beacon' => $beacon, 'status' => 'ok');
        }
        if (is_array($decoded) && isset($decoded['beacon_schema_version'])
                && is_scalar($decoded['beacon_schema_version'])
                && (int)$decoded['beacon_schema_version'] > ABJ404_Solution_CrashBeacon::SCHEMA_VERSION) {
            return array('beacon' => null, 'status' => 'future');
        }
        return array('beacon' => null, 'status' => 'corrupt');
    }

    /** Remove the pending beacon file (idempotent). @return void */
    public function clear(): void {
        $exists = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(function () { return is_file($this->filePath); });
        self::reportFilesystemWarning('crash-beacon clear existence check', $exists['warning']);
        if ($exists['result']) {
            $unlink = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(function () { return unlink($this->filePath); });
            self::reportFilesystemWarning('crash-beacon clear', $unlink['warning']);
        }
    }

    private static function reportFilesystemWarning(string $operation, ?string $warning): void {
        if ($warning !== null && $warning !== '' && function_exists('abj404_logPhpFallback')) {
            abj404_logPhpFallback('logger-internal', $operation . ': ' . $warning);
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_CrashBeaconStore::class);
}
