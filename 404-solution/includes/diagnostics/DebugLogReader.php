<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\LogEntry;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: covered by tests/LoggingTest.php and tests/LogExcerptAdminActionsTest.php through public Logging entry points.

/**
 * Stream stored debug records into the diagnostic and support report views.
 *
 * Owns multiline ERROR/WARN parsing for cron error reports and support
 * excerpts. It does not know where the log file lives; callers provide a
 * concrete path from the debug-log store.
 *
 * Reads the file once, then the bounded database buffer. Both sources project
 * through LegacyLogProjection. DebugLogSupportExcerpt keeps the support window.
 *
 * @phpstan-type DebugLogSnapshot array{status: string, num: int, line: string|null,
 *     total_error_count: int, file_size: int, tail: string, latest_error_offset: int,
 *     error_context_start: int, error_context: string,
 *     error_entries: array<int, array<int, string>>, recent_lines: array<int, string>}
 */
class ABJ404_Solution_DebugLogReader {

    /** Existing wire budget shared by the recent tail and anchored evidence. */
    const REPORT_EVIDENCE_MAX_BYTES = ABJ404_Solution_LegacyLogLine::REPORT_EVIDENCE_MAX_BYTES;

    /** Maximum bytes reserved for an error that sits outside the recent tail. */
    const ERROR_EXCERPT_MAX_BYTES = ABJ404_Solution_LegacyLogLine::ERROR_EXCERPT_MAX_BYTES;

    /** Context retained immediately before the latest reportable error. */
    const ERROR_CONTEXT_PREFIX_BYTES = 8192;

    /** Maximum bytes admitted from one physical line before continuation parsing. */
    const MAX_PHYSICAL_LINE_BYTES = self::ERROR_EXCERPT_MAX_BYTES + 1;

    /** Marker retained when a reportable entry reaches its byte budget. */
    const TRUNCATION_MARKER = ABJ404_Solution_LegacyLogLine::TRUNCATION_MARKER;

    /** @var callable */
    private $errorLogger;

    /** @phpstan-var array<string, DebugLogSnapshot> request-scoped file snapshots */
    private $snapshots = array();

    /** @param callable $errorLogger Receives message and optional exception. */
    public function __construct(callable $errorLogger) {
        $this->errorLogger = $errorLogger;
    }

    /**
     * @return array{status: string, num: int, line: string|null, total_error_count: int,
     *     file_size: int, tail: string, latest_error_offset: int, error_context_start: int,
     *     error_context: string, error_entries: array<int, array<int, string>>,
     *     recent_lines: array<int, string>} Immutable request-scoped file snapshot.
     */
    public function getSnapshot(string $debugPath): array {
        return $this->snapshot($debugPath);
    }

    /** @return array{num: int, line: string|null, total_error_count: int} */
    public function getLatestErrorLine(string $debugPath): array {
        $evidence = $this->snapshot($debugPath);
        return array(
            'num' => $evidence['num'],
            'line' => $evidence['line'],
            'total_error_count' => $evidence['total_error_count'],
        );
    }

    /**
     * The one physical read used by error reports, support requests, previews,
     * and dedupe checks during this request.
     *
     * @return array{status: string, num: int, line: string|null, total_error_count: int,
     *     file_size: int, tail: string, latest_error_offset: int, error_context_start: int,
     *     error_context: string, error_entries: array<int, array<int, string>>,
     *     recent_lines: array<int, string>}
     */
    private function snapshot(string $debugFilePath): array {
        if (array_key_exists($debugFilePath, $this->snapshots)) {
            return $this->snapshots[$debugFilePath];
        }
        $openedSnapshot = $this->openSnapshotFile($debugFilePath);
        $snapshot = $this->emptySnapshot($openedSnapshot['status']);
        $snapshot['file_size'] = $openedSnapshot['file_size'];
        $handle = $openedSnapshot['handle'];
        $bufferedLines = self::bufferedLines();
        if ($handle === null && $bufferedLines === []) {
            return $this->snapshots[$debugFilePath] = $snapshot;
        }

        $supportExcerpt = new ABJ404_Solution_DebugLogSupportExcerpt();
        $collectingErrorLines = false;
        $latestErrorTruncated = false;
        $bytesRead = 0;
        $tailChunks = array();
        $tailHead = 0;
        $tailBytes = 0;
        $previousChunks = array();
        $previousHead = 0;
        $previousByteCount = 0;
        $contextActive = false;
        $fileRead = ['bytes' => 0, 'projection_delta' => 0, 'failed' => false];
        try {
            foreach ($this->chunks($handle, $debugFilePath, $bufferedLines, $fileRead)
                as [$line, $linesRead, $isFirstChunkOfPhysicalLine, $structuredLevel]
            ) {
                $lineOffset = $bytesRead;
                $lineBytes = strlen($line);
                $bytesRead += $lineBytes;
                $this->appendBoundedChunk(
                    $tailChunks,
                    $tailHead,
                    $tailBytes,
                    $line,
                    self::REPORT_EVIDENCE_MAX_BYTES
                );
                [$errorMarker, $reportable, $continuesEntry] = ABJ404_Solution_LegacyLogLine::reportChunk(
                    $line,
                    $structuredLevel,
                    $isFirstChunkOfPhysicalLine
                );
                $supportExcerpt->feed($line, $linesRead, $reportable, $continuesEntry);

                $isError = $errorMarker !== false && $snapshot['num'] !== $linesRead;
                if ($isError) {
                    $snapshot['num'] = $linesRead;
                    $latestErrorTruncated = false;
                    $snapshot['line'] = ABJ404_Solution_LegacyLogLine::boundedLine($line, $latestErrorTruncated);
                    $snapshot['total_error_count']++;
                    $markerOffset = (int)$errorMarker;
                    $snapshot['latest_error_offset'] = $lineOffset + $markerOffset;
                    $lineContextStart = max(0, $markerOffset - self::ERROR_CONTEXT_PREFIX_BYTES);
                    $prefix = $lineContextStart === 0
                        ? implode('', $previousChunks) : '';
                    $snapshot['error_context_start'] = max(
                        0,
                        $lineOffset + $lineContextStart - strlen($prefix)
                    );
                    $snapshot['error_context'] = substr(
                        $prefix . substr($line, $lineContextStart),
                        0,
                        self::ERROR_EXCERPT_MAX_BYTES
                    );
                    $contextActive = strlen($snapshot['error_context']) < self::ERROR_EXCERPT_MAX_BYTES;
                    $collectingErrorLines = true;
                } else {
                    if ($collectingErrorLines
                        && $snapshot['line'] !== null
                        && $continuesEntry
                    ) {
                        ABJ404_Solution_LegacyLogLine::appendToText(
                            $snapshot['line'],
                            $line,
                            $latestErrorTruncated
                        );
                    } else {
                        $collectingErrorLines = false;
                    }
                    if ($contextActive) {
                        $remaining = self::ERROR_EXCERPT_MAX_BYTES - strlen($snapshot['error_context']);
                        $snapshot['error_context'] .= substr($line, 0, $remaining);
                        $contextActive = strlen($snapshot['error_context']) < self::ERROR_EXCERPT_MAX_BYTES;
                    }
                }
                $this->appendBoundedChunk(
                    $previousChunks,
                    $previousHead,
                    $previousByteCount,
                    $line,
                    self::ERROR_CONTEXT_PREFIX_BYTES
                );
            }

            $supportEvidence = $supportExcerpt->finish();
            if (!$fileRead['failed'] || $bufferedLines !== []) {
                $snapshot['status'] = 'ok';
                $snapshot['file_size'] = $handle !== null ? $fileRead['bytes'] : $snapshot['file_size'];
                $snapshot['tail'] = implode('', $tailChunks);
                if ($snapshot['num'] >= 0) {
                    // EvidenceBudget measures back from the physical file size.
                    // Express the projected offsets relative to that same end.
                    $snapshot['latest_error_offset'] += $fileRead['projection_delta'];
                    $snapshot['error_context_start'] += $fileRead['projection_delta'];
                }
                $snapshot['error_entries'] = $supportEvidence['error_entries'];
                $snapshot['recent_lines'] = $supportEvidence['recent_lines'];
            } else {
                $snapshot = $this->emptySnapshot('unreadable');
            }
        } catch (\Throwable $e) {
            call_user_func(
                $this->errorLogger,
                'Error reading log file snapshot: ' . get_class($e) . ': ' . $e->getMessage(),
                $e instanceof \Exception ? $e : null
            );
            $snapshot = $this->emptySnapshot('unreadable');
        } finally {
            if (!$this->closeSnapshotFile($handle, $debugFilePath) && $bufferedLines === []) {
                $snapshot = $this->emptySnapshot('unreadable');
            }
        }
        return $this->snapshots[$debugFilePath] = $snapshot;
    }

    /** @param resource|null $handle */
    private function closeSnapshotFile($handle, string $path): bool {
        if ($handle === null) {
            return true;
        }
        $closed = ABJ404_Solution_HostFilesystemCall::fclose($handle);
        if ($closed['result'] && $closed['warning'] === null) {
            return true;
        }
        $this->reportFilesystemFailure('debug log close failed', $path, $closed['warning']);
        return false;
    }

    /** @return list<string> Displayable lines retained while the file was unwritable. */
    public static function bufferedLines(): array {
        return self::formatBufferedLines(ABJ404_Solution_LogFallbackStore::read());
    }

    /**
     * Use the same separator and line order for the live view and the drain.
     *
     * @param array{lines: list<string>, dropped: int} $buffer
     * @return list<string>
     */
    public static function formatBufferedLines(array $buffer): array {
        if ($buffer['lines'] === []) {
            return [];
        }
        $header = '[' . count($buffer['lines'])
            . ' line(s) kept in the database while the log file was unwritable; '
            . $buffer['dropped'] . " older dropped]\n";
        return array_merge([$header], array_map(static fn(string $line): string => $line . "\n", $buffer['lines']));
    }

    /**
     * @param resource|null $handle
     * @param list<string> $bufferedLines
     * @param array{bytes: int, projection_delta: int, failed: bool} $fileRead
     * @return Generator<int, array{string, int, bool, string|null}>
     */
    private function chunks($handle, string $path, array $bufferedLines, array &$fileRead): Generator {
        $physicalLine = 0;
        $atPhysicalStart = true;
        $omittingGscContinuation = false;
        while ($handle !== null && !$fileRead['failed']) {
            $raw = $this->readChunk($handle, $path, self::MAX_PHYSICAL_LINE_BYTES, $fileRead);
            if ($raw === false) {
                break;
            }
            $physicalLine += (int)$atPhysicalStart;
            $firstChunk = $atPhysicalStart;
            if ($atPhysicalStart && $raw[0] === '{' && class_exists(LogEntry::class)) {
                $raw = $this->completeJsonLine($handle, $path, $raw, $fileRead);
                $display = ABJ404_Solution_LegacyLogProjection::project($raw);
                if ($display['level'] !== null || !$omittingGscContinuation) {
                    $atPhysicalStart = substr($raw, -1) === "\n";
                    $omittingGscContinuation = false;
                    $fileRead['projection_delta'] += strlen($raw) - strlen($display['text']);
                    yield from self::displayChunks($display, $physicalLine);
                    continue;
                }
            }
            $atPhysicalStart = substr($raw, -1) === "\n";
            $warning = $firstChunk ? ABJ404_Solution_LegacyLogProjection::boundedGscWarning($raw) : null;
            if ($warning !== null) {
                $omittingGscContinuation = true;
                $warning .= "\n";
                $fileRead['projection_delta'] += strlen($raw) - strlen($warning);
                yield [$warning, $physicalLine, true, 'warn'];
            } elseif ($omittingGscContinuation && (!$firstChunk
                || !(preg_match(ABJ404_Solution_LegacyLogHeader::PATTERN, $raw) === 1
                    || preg_match('/^\((DEBUG|INFO|WARN|ERROR)\):/', $raw) === 1))
            ) {
                // Old warnings wrote pretty-printed bodies as unframed physical lines.
                $fileRead['projection_delta'] += strlen($raw);
            } else {
                $omittingGscContinuation = false;
                yield [$raw, $physicalLine, $firstChunk, null];
            }
        }
        foreach ($bufferedLines as $bufferedLine) {
            $display = ABJ404_Solution_LegacyLogProjection::project($bufferedLine);
            if ($display['level'] !== null) {
                yield from self::displayChunks($display, ++$physicalLine);
                continue;
            }
            $warning = ABJ404_Solution_LegacyLogProjection::boundedGscWarning($bufferedLine);
            if ($warning !== null) {
                $physicalLine += (int)$atPhysicalStart;
                yield [$warning . "\n", $physicalLine, true, 'warn'];
                $physicalLine += substr_count($bufferedLine, "\n") - 1;
                $atPhysicalStart = true;
                continue;
            }
            // Older option entries may still contain literal exception newlines.
            foreach (explode("\n", substr($bufferedLine, 0, -1)) as $line) {
                $physicalLine += (int)$atPhysicalStart;
                yield [$line . "\n", $physicalLine, $atPhysicalStart, null];
                $atPhysicalStart = true;
            }
        }
    }

    /**
     * Read a JSON record up to the file store's write limit before decoding.
     * @param resource $handle
     * @param array{bytes: int, projection_delta: int, failed: bool} $fileRead
     */
    private function completeJsonLine($handle, string $path, string $raw, array &$fileRead): string {
        if (strlen($raw) !== self::MAX_PHYSICAL_LINE_BYTES - 1 || substr($raw, -1) === "\n") {
            return $raw;
        }
        $restLimit = ABJ404_Solution_DebugLogFileStore::MAX_DEBUG_FILE_BYTES - self::MAX_PHYSICAL_LINE_BYTES + 2;
        $rest = $this->readChunk($handle, $path, $restLimit, $fileRead);
        return $rest === false ? $raw : $raw . $rest;
    }

    /**
     * @param resource $handle
     * @param positive-int $bytes
     * @param array{bytes: int, projection_delta: int, failed: bool} $fileRead
     * @return string|false
     */
    private function readChunk($handle, string $path, int $bytes, array &$fileRead) {
        $read = ABJ404_Solution_HostFilesystemCall::fgets($handle, $bytes);
        if ($read['warning'] !== null) {
            $this->reportFilesystemFailure('debug log read warning', $path, $read['warning']);
        }
        if ($read['result'] === false) {
            $fileRead['failed'] = $read['warning'] !== null;
            return false;
        }
        $fileRead['bytes'] += strlen($read['result']);
        return $read['result'];
    }

    /**
     * Restore the historical support line breaks without advancing the file cursor.
     *
     * @param array{text: string, level: string|null} $display
     * @return Generator<int, array{string, int, bool, string|null}>
     */
    private static function displayChunks(array $display, int $physicalLine): Generator {
        $text = $display['text'];
        $limit = self::MAX_PHYSICAL_LINE_BYTES - 1;
        for ($offset = 0, $size = strlen($text); $offset < $size; $offset += $length) {
            $length = min(strcspn($text, "\n", $offset, $limit) + 1, $limit);
            yield [substr($text, $offset, $length), $physicalLine, $offset === 0, $display['level']];
        }
    }

    /**
     * Admit one log file to the snapshot parser while retaining native causes.
     *
     * @return array{status: string, handle: resource|null, file_size: int}
     */
    private function openSnapshotFile(string $debugFilePath): array {
        if ($debugFilePath === '') {
            return array('status' => 'missing', 'handle' => null, 'file_size' => 0);
        }

        $exists = ABJ404_Solution_HostFilesystemCall::fileExists($debugFilePath);
        if (!$exists['result']) {
            if ($exists['warning'] !== null) {
                $this->reportFilesystemFailure('debug log existence check failed', $debugFilePath, $exists['warning']);
            }
            return array(
                'status' => $exists['warning'] !== null ? 'unreadable' : 'missing',
                'handle' => null,
                'file_size' => 0,
            );
        }

        $fileSize = 0;
        $observedSize = ABJ404_Solution_HostFilesystemCall::filesize($debugFilePath);
        if ($observedSize['warning'] !== null) {
            $this->reportFilesystemFailure('debug log size check failed', $debugFilePath, $observedSize['warning']);
        }
        if (is_int($observedSize['result'])) {
            $fileSize = $observedSize['result'];
        }

        $opened = ABJ404_Solution_HostFilesystemCall::fopen($debugFilePath, 'rb');
        $handle = $opened['result'];
        if ($opened['warning'] !== null) {
            $this->reportFilesystemFailure('debug log open warning', $debugFilePath, $opened['warning']);
        }
        if (!is_resource($handle)) {
            if ($opened['warning'] === null) {
                $this->reportFilesystemFailure('debug log open failed', $debugFilePath, null);
            }
            return array('status' => 'unreadable', 'handle' => null, 'file_size' => $fileSize);
        }

        return array('status' => 'open', 'handle' => $handle, 'file_size' => $fileSize);
    }

    /**
     * Preserve a host filesystem warning without routing it through the normal
     * error logger, which would treat an expected hosting refusal as a plugin
     * error and could re-enter this reader while it is already handling I/O.
     *
     * @param string $operation
     * @param string $path
     * @param string|null $warning
     * @return void
     */
    private function reportFilesystemFailure(string $operation, string $path, ?string $warning): void {
        $detail = $warning !== null ? ' (' . $warning . ')' : ' (unknown filesystem failure)';
        if (function_exists('abj404_logPhpFallback')) {
            abj404_logPhpFallback('logger-internal', $operation . ': ' . $path . $detail);
            return;
        }

        call_user_func($this->errorLogger, $operation . ': ' . $path . $detail);
    }

    /**
     * @return array{status: string, num: int, line: string|null, total_error_count: int,
     *     file_size: int, tail: string, latest_error_offset: int, error_context_start: int,
     *     error_context: string, error_entries: array<int, array<int, string>>,
     *     recent_lines: array<int, string>}
     */
    private function emptySnapshot(string $status): array {
        return array(
            'status' => $status,
            'num' => -1,
            'line' => null,
            'total_error_count' => 0,
            'file_size' => 0,
            'tail' => '',
            'latest_error_offset' => -1,
            'error_context_start' => 0,
            'error_context' => '',
            'error_entries' => array(),
            'recent_lines' => array(),
        );
    }

    /**
     * Append without repeatedly copying the whole retained window. Numeric
     * keys may be sparse after eviction; implode intentionally ignores keys.
     *
     * @param array<int, string> $chunks
     */
    private function appendBoundedChunk(
        array &$chunks,
        int &$head,
        int &$byteCount,
        string $addition,
        int $maxBytes
    ): void {
        $chunks[] = $addition;
        $byteCount += strlen($addition);
        while ($byteCount > $maxBytes && isset($chunks[$head])) {
            $overflow = $byteCount - $maxBytes;
            $headBytes = strlen($chunks[$head]);
            if ($headBytes <= $overflow) {
                unset($chunks[$head]);
                $head++;
                $byteCount -= $headBytes;
                continue;
            }
            $trimmed = substr($chunks[$head], $overflow);
            if ($trimmed === false) {
                throw new \RuntimeException('Unable to trim bounded debug-log evidence chunk.');
            }
            $chunks[$head] = $trimmed;
            $byteCount -= $overflow;
        }
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DebugLogReader::class);
}
