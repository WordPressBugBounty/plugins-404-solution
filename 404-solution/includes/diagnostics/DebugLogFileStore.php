<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: covered by tests/LoggingTest.php public Logging entry-point tests for debug writes and log rotation.

/**
 * File-store for the plugin debug log.
 *
 * Owns debug-log path derivation, compatibility archive lookup, deletion, and
 * the dedupe-pointer reset that must happen whenever line numbers become
 * invalid. The shared runtime owns normal writes and rotation.
 *
 * @phpstan-import-type Snapshot from ABJ404_Solution_LogFallbackStore
 */
class ABJ404_Solution_DebugLogFileStore {

    /** Hard bound for the active file; cron rotation remains as a repair path. */
    const MAX_DEBUG_FILE_BYTES = 10 * 1024 * 1000;

    private const KEYLESS_LOG = 'abj404_debug.txt';

    /** @var ABJ404_Solution_LoggingStateStore The single recursion-safe chokepoint for logging-owned scalars. */
    private $stateStore;

    /**
     * Per-blog memo of the resolved debug filename. Logging writes one file
     * for the lifetime of a single blog context, so the key is read/generated
     * once per blog and reused; this also keeps the filename stable when the
     * underlying option write does not round-trip within the request (e.g. a
     * deferred object cache), which would otherwise make getDebugFilename()
     * regenerate the key and have deleteDebugFile() wipe a file just written.
     * Cleared by deleteDebugFile(). Scoped to the blog id active at cache time
     * (not just the request) because the underlying debug_file_key lives in
     * abj404_settings, a per-blog option: a multisite background batch that
     * switch_to_blog()s mid-request would otherwise permanently pin the
     * memoized filename to whichever blog happened to trigger the first
     * resolution, silently splitting the debug log across two files once the
     * blog context restores.
     *
     * @var string|null
     */
    private $cachedDebugFilename = null;

    /** @var int|null Blog id $cachedDebugFilename was resolved for. */
    private $cachedDebugFilenameBlogId = null;

    /** @var callable|null The previous release's line sanitizer, held only for its writeLine() callers. */
    private $releasedSanitizeLogLine = null;


    /**
     * Through 4.4.2 this took the logger's line sanitizer first and the state store second, and the logger wrote
     * its lines through writeLine(). A request that runs while the plugin updates can still hold that release's
     * Logging, which builds the store that way the first time it writes a line, so a sanitizer in the first slot is
     * accepted (and the state store read from the second) instead of failing every later log call of that request.
     *
     * @param ABJ404_Solution_LoggingStateStore|callable|null $stateStore Recursion-safe accessor for the
     *        debug-file suffix and last-sent-line scalars (raw read/write only); the previous release's sanitizer
     *        when the second argument is given.
     * @param ABJ404_Solution_LoggingStateStore|null $releasedStateStore The state store in the previous release's order.
     */
    public function __construct($stateStore = null, ?ABJ404_Solution_LoggingStateStore $releasedStateStore = null) {
        if (!$stateStore instanceof ABJ404_Solution_LoggingStateStore && is_callable($stateStore)) {
            $this->releasedSanitizeLogLine = $stateStore;
            $stateStore = $releasedStateStore;
        }
        $this->stateStore = $stateStore instanceof ABJ404_Solution_LoggingStateStore
            ? $stateStore : ABJ404_Solution_LoggingStateStore::resolve();
    }

    /**
     * The write the previous release's Logging asks of its store: one raw line for the active debug file. The
     * current writer is the shared runtime, which the previous release's Logging cannot reach, so the sanitized
     * line is kept the way a line the logger cannot write is kept (the database fallback the Debug Log screen
     * reads, else PHP's own error log) rather than dropped.
     *
     * @param string $line
     * @param string $debugFilePath Unused: the line is kept where the current release reads it, not in that file.
     * @return bool True when the line was retained.
     */
    public function writeLine(string $line, string $debugFilePath): bool {
        $sanitize = $this->releasedSanitizeLogLine;
        $sanitized = $sanitize !== null ? (string)call_user_func($sanitize, $line) : $line;
        return self::recordFallbackLine($sanitized, 'line written by the previous release during an update');
    }

    /**
     * Accept an already-sanitized line when the normal logger cannot be used.
     * Returns true when the database took it, otherwise reports both causes
     * and the line through PHP's own error log.
     */
    public static function recordFallbackLine(string $line, string $cause): bool {
        $failure = ABJ404_Solution_LogFallbackStore::append([$line]);
        if ($failure === null) {
            return true;
        }
        abj404_logPhpFallback('logger-internal', $cause . '; database fallback failed (' . $failure . '): ' . $line);
        return false;
    }

    /** Transfer legacy diagnostic lines, confirming the active file before source cleanup.
     * @param list<string> $lines
     */
    public static function importFallbackLines(array $lines): bool {
        $lines = array_values(array_filter($lines, static fn($line): bool => $line !== ''));
        $lines = array_slice($lines, -ABJ404_Solution_LogFallbackStore::MAX_LINES);
        foreach ($lines as $line) {
            try {
                $runtime = ABJ404_Solution_SharedRuntime::get();
                if ($runtime === null) {
                    return false;
                }
                $entry = \ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\LogEntry::fromLine($line);
                if ($runtime->log()->write($entry->level ?? 'info', $line, array('legacy_import' => true))->sink
                    !== \ABJ404_Solution_Vendor\Forethought\WpPluginShared\LogWriteResult::FILE) {
                    return false;
                }
            } catch (Throwable $error) {
                abj404_logPhpFallback('logger-internal', 'Legacy diagnostic transfer failed ('
                    . get_class($error) . ' code ' . $error->getCode() . ').');
                return false;
            }
        }
        return true;
    }

    /** Resolve the active log path without creating or migrating files. */
    public function getDebugFilePath(): string {
        return function_exists('wp_upload_dir')
            ? ABJ404_Solution_UploadsDirectory::path() . $this->getDebugFilename()
            : '';
    }

    /**
     * The file the previous release kept beside the active log to remember the last emailed error line. The current
     * release keeps that pointer in the logging state store and never writes this file, but the previous release's
     * Logging asks for the path before it rotates the log and before its dispatcher reads the pointer, so a request
     * that holds that Logging while an update replaces the files still needs the answer. Delete with 4.4.2 update support.
     */
    public function getDebugFilePathSentFile(): string {
        return ABJ404_Solution_UploadsDirectory::path() . 'abj404_debug_sent_line.txt';
    }

    /** @return string */
    public function getDebugFilename(): string {
        $currentBlogId = function_exists('get_current_blog_id') ? (int)get_current_blog_id() : 0;
        if ($this->cachedDebugFilename !== null && $this->cachedDebugFilenameBlogId === $currentBlogId) {
            return $this->cachedDebugFilename;
        }
        try {
            // Logging MUST read its metadata via the raw, side-effect-free
            // state store, never getOptions(). getOptions() runs the normalize
            // pipeline, which logs a warning on any schema-validation failure;
            // that warning re-enters this method and recurses without bound
            // until memory is exhausted (the 4.3.0 "broken sites after the
            // latest update" OOM at PluginLogicOptionsResolver line ~250). The
            // store reaches storage with the raw accessor only.
            $filename = self::filenameForKey($this->stateStore->getDebugFileKey());

            if ($filename === null) {
                $syncUtils = ABJ404_Solution_ServiceLocator::get('sync_utils');
                if (!is_object($syncUtils) || !method_exists($syncUtils, 'uniqidReal')) {
                    return self::KEYLESS_LOG;
                }
                // The store a request that began before an update holds cannot create a key: the keyless log serves it.
                if (!method_exists($this->stateStore, 'ensureDebugFileKey')) {
                    return self::KEYLESS_LOG;
                }
                // The read above can fail without saying so (WordPress answers it with the default), so a missing key
                // is not yet "no key is stored": the store asks the database itself, reuses any stored key, and throws
                // (the log then takes the keyless name for this call) when the row cannot be read.
                $filename = self::filenameForKey($this->stateStore->ensureDebugFileKey((string)$syncUtils->uniqidReal()))
                    ?? self::KEYLESS_LOG;
            }

            $this->cachedDebugFilename = $filename;
            $this->cachedDebugFilenameBlogId = $currentBlogId;
            return $this->cachedDebugFilename;
        } catch (\Throwable $e) { // allow-silent-catch: debug filename derivation; fallback name keeps logging available during degraded boot
            return self::KEYLESS_LOG;
        }
    }

    /** Resolve the current site's log basename during uninstall without generating a key. */
    public static function storedFilename(): string {
        $settings = ABJ404_Solution_StoredSettingsRow::read();
        $key = is_array($settings) ? ($settings[ABJ404_Solution_LoggingStateStore::DEBUG_FILE_KEY] ?? null) : null;
        return self::filenameForKey(is_string($key) ? $key : null) ?? self::KEYLESS_LOG;
    }

    private static function filenameForKey(?string $key): ?string {
        return ABJ404_Solution_DebugFileKey::isUsable($key)
            ? 'abj404_debug_' . $key . '.txt' : null;
    }

    /**
     * Read-only compatibility for the log that legacy installs wrote with no key.
     * The rotation writer always uses its original keyed archive destination.
     *
     * @param array{active: string, archive: string} $paths
     */
    public function findReadableArchive(array $paths): string {
        $archive = $paths['archive'];
        if ($paths['active'] === '' || !function_exists('wp_upload_dir')) {
            return $archive;
        }
        $directory = ABJ404_Solution_UploadsDirectory::path();
        if (dirname($paths['active']) !== rtrim($directory, '/\\')) {
            return $archive;
        }
        $current = ABJ404_Solution_HostFilesystemCall::fileExists($archive);
        if ($current['result'] || $current['warning'] !== null) {
            return $archive;
        }
        foreach ([self::KEYLESS_LOG, self::KEYLESS_LOG . '_old.txt', 'abj404_debug_old.txt'] as $name) {
            $candidate = $directory . $name;
            if ($candidate === $paths['active']) {
                continue;
            }
            $found = ABJ404_Solution_FileSystemService::captureFilesystemWarnings(
                static fn() => is_file($candidate) && !is_link($candidate)
            );
            if ($found['result'] && $found['warning'] === null) {
                return $candidate;
            }
        }
        return $archive;
    }

    /**
     * Archive the active log and reset its sent-line pointer.
     *
     * Through 4.4.2 this took the sentinel file path first, then the archive and the active file. The Logging of that
     * release calls it that way when the cleanup cron rotates a log over its size limit, and a request that runs while
     * the plugin updates can still hold that Logging, so a third argument means the previous release's order (the
     * sentinel is ignored: the pointer lives in the state store). Delete with 4.4.2 update support.
     *
     * @param string $oldDebugFilePath The archive path; the sentinel path in the previous release's order.
     * @param string $debugFilePath The active file; the archive path in the previous release's order.
     * @param string|null $releasedDebugFilePath The active file in the previous release's order, else null.
     */
    public function limitDebugFileSize(string $oldDebugFilePath, string $debugFilePath, ?string $releasedDebugFilePath = null): void {
        if ($releasedDebugFilePath !== null) {
            list($oldDebugFilePath, $debugFilePath) = array($debugFilePath, $releasedDebugFilePath);
        }
        $this->rotateFiles($oldDebugFilePath, $debugFilePath);
    }

    private function rotateFiles(string $oldDebugFilePath, string $debugFilePath): bool {
        $moved = ABJ404_Solution_HostFilesystemCall::rename($debugFilePath, $oldDebugFilePath);
        if (!$moved['result']) {
            abj404_logPhpFallback(
                'logger-internal',
                'Unable to rotate debug log: ' . $debugFilePath
                . ($moved['warning'] !== null ? ' (' . $moved['warning'] . ')' : ' (unknown rename failure)')
            );
            return false;
        }

        $this->removeLastSentErrorLineFromDatabase();
        return true;
    }

    /** @return void */
    public function removeLastSentErrorLineFromDatabase(): void {
        // Raw write only via the recursion-safe state store -- logging metadata
        // must not pass through the getOptions()/updateOptions() normalize-and-
        // log pipeline (recursion).
        $this->stateStore->setLastSentLine(0);
    }

    /** @return bool true if every matching debug file was deleted. */
    public function deleteDebugFile(): bool {
        $allIsWell = ABJ404_Solution_LogFallbackStore::discard();

        $this->removeLastSentErrorLineFromDatabase();

        $uploadDir = ABJ404_Solution_UploadsDirectory::path();
        $uploadDirectory = ABJ404_Solution_HostFilesystemCall::isDir($uploadDir);
        if ($uploadDirectory['warning'] !== null) {
            abj404_logPhpFallback(
                'logger-internal',
                'Unable to inspect debug-log directory: ' . $uploadDir . ' (' . $uploadDirectory['warning'] . ')'
            );
            $allIsWell = false;
        }
        if ($uploadDirectory['result']) {
            $globbed = ABJ404_Solution_HostFilesystemCall::glob($uploadDir . '/abj404_debug_*.txt');
            if ($globbed['warning'] !== null) {
                abj404_logPhpFallback(
                    'logger-internal',
                    'Unable to enumerate debug logs: ' . $uploadDir . ' (' . $globbed['warning'] . ')'
                );
                $allIsWell = false;
            }
            $files = $globbed['result'];
            if (!is_array($files)) {
                $files = array();
            }
            $files[] = $uploadDir . self::KEYLESS_LOG;
            foreach ($files as $file) {
                $isFile = ABJ404_Solution_HostFilesystemCall::isFile($file);
                if ($isFile['warning'] !== null) {
                    abj404_logPhpFallback(
                        'logger-internal',
                        'Unable to inspect debug log candidate: ' . $file . ' (' . $isFile['warning'] . ')'
                    );
                    $allIsWell = false;
                }
                if ($isFile['result'] && !ABJ404_Solution_FileSystemService::safeUnlink($file)) {
                    $allIsWell = false;
                }
            }
        }

        // Raw write only via the recursion-safe state store -- clearing the
        // debug-file key must not pass through getOptions()/updateOptions(),
        // whose normalize step logs on validation failure and would re-enter
        // logging from this delete-during-logging path (the 4.3.0 recursion).
        // The in-request filename memo is dropped too so the next
        // getDebugFilename() re-derives the key.
        $this->stateStore->setDebugFileKey(null);
        $this->cachedDebugFilename = null;
        $this->cachedDebugFilenameBlogId = null;

        return $allIsWell;
    }

    /** @return int file size in bytes */
    public function getDebugFileSize(string $debugFilePath, string $oldDebugFilePath): int {
        $file1Size = 0;
        $file2Size = 0;
        // allow-silent-error: the debug file can be rotated or deleted between file_exists and filesize; a missing file counts as 0 bytes.
        $debugExists = ABJ404_Solution_HostFilesystemCall::fileExists($debugFilePath);
        if ($debugExists['warning'] !== null) {
            abj404_logPhpFallback('logger-internal', 'Unable to inspect debug log: '
                . $debugFilePath . ' (' . $debugExists['warning'] . ')');
        }
        if ($debugExists['result']) {
            $size = ABJ404_Solution_HostFilesystemCall::filesize($debugFilePath);
            $file1Size = is_int($size['result']) ? $size['result'] : 0;
            if ($size['warning'] !== null) {
                abj404_logPhpFallback('logger-internal', 'Unable to read debug log size: '
                    . $debugFilePath . ' (' . $size['warning'] . ')');
            }
        }
        $oldExists = ABJ404_Solution_HostFilesystemCall::fileExists($oldDebugFilePath);
        if ($oldExists['warning'] !== null) {
            abj404_logPhpFallback('logger-internal', 'Unable to inspect rotated debug log: '
                . $oldDebugFilePath . ' (' . $oldExists['warning'] . ')');
        }
        if ($oldExists['result']) {
            $size = ABJ404_Solution_HostFilesystemCall::filesize($oldDebugFilePath);
            $file2Size = is_int($size['result']) ? $size['result'] : 0;
            if ($size['warning'] !== null) {
                abj404_logPhpFallback('logger-internal', 'Unable to read debug log size: '
                    . $oldDebugFilePath . ' (' . $size['warning'] . ')');
            }
        }

        return $file1Size + $file2Size;
    }

    /*
     * Upgrade-only: 4.4.2's Logging, which every request holds, asks the store for these two paths when the store is
     * first read after the swap. Delete with 4.4.2 update support.
     */

    public function getZipFilePath(): string {
        return $this->getFilePathAndMoveOldFile(abj404_getUploadsDir(), 'abj404_debug.zip');
    }

    /**
     * @param string $directory Uploads directory with its trailing slash.
     * @param string $filename
     */
    public function getFilePathAndMoveOldFile($directory, $filename): string {
        ABJ404_Solution_FileSystemService::createDirectoryWithErrorMessages($directory);
        return $directory . $filename;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DebugLogFileStore::class);
}
