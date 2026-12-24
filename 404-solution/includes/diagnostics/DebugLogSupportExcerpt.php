<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Collects the support-request view of a debug log while the reader streams it.
 *
 * The reader supplies projected text and entry boundaries. The collector
 * keeps the most recent reportable ERROR and WARN entries as line lists,
 * and the last few display lines as context.
 */
final class ABJ404_Solution_DebugLogSupportExcerpt {

    /** @var array<int, array<int, string>> */
    private $errorEntries = array();

    /** @var array<int, string> */
    private $recentLines = array();

    /** @var int */
    private $recentBytes = 0;

    /** @var array<int, string> */
    private $currentEntry = array();

    /** @var int */
    private $currentEntryBytes = 0;

    /** @var bool */
    private $currentEntryTruncated = false;

    /** @var bool */
    private $collectingEntry = false;

    /** @var int */
    private $lastReportablePhysicalLine = -1;

    /**
     * Take one chunk of the log, in file order.
     *
     * @param int $physicalLine 1-based number of the physical line this chunk is part of.
     */
    public function feed(string $line, int $physicalLine, bool $reportable, ?bool $continuesEntry = null): void {
        $this->rememberRecentLine($line);
        if ($continuesEntry === null) {
            // Upgrade-only: 4.4.2's reader, still in memory during an update, passes "first chunk of a line" third
            // and nothing fourth, so it cannot say which lines are errors. It gets the recent lines only.
            return;
        }

        if ($reportable
            && $this->lastReportablePhysicalLine !== $physicalLine
        ) {
            if ($this->collectingEntry) {
                $this->storeCurrentEntry();
            }
            $this->currentEntryTruncated = false;
            $this->currentEntry = array(
                ABJ404_Solution_LegacyLogLine::boundedLine($line, $this->currentEntryTruncated)
            );
            $this->currentEntryBytes = strlen($this->currentEntry[0]);
            $this->collectingEntry = true;
            $this->lastReportablePhysicalLine = $physicalLine;
            return;
        }

        if ($this->collectingEntry
            && $continuesEntry
        ) {
            self::appendToLines(
                $this->currentEntry,
                $this->currentEntryBytes,
                $this->currentEntryTruncated,
                $line
            );
            return;
        }

        if ($this->collectingEntry) {
            $this->storeCurrentEntry();
        }
        $this->collectingEntry = false;
        $this->currentEntry = array();
        $this->currentEntryBytes = 0;
        $this->currentEntryTruncated = false;
    }

    /**
     * Close the entry still being collected and hand over both windows.
     *
     * @return array{error_entries: array<int, array<int, string>>, recent_lines: array<int, string>}
     */
    public function finish(): array {
        $this->storeCurrentEntry();
        return array(
            'error_entries' => $this->errorEntries,
            'recent_lines' => $this->recentLines,
        );
    }

    private function rememberRecentLine(string $line): void {
        $truncated = false;
        $bounded = ABJ404_Solution_LegacyLogLine::boundedLine($line, $truncated);
        $this->recentLines[] = $bounded;
        $this->recentBytes += strlen($bounded);
        while ($this->recentBytes > ABJ404_Solution_LegacyLogLine::REPORT_EVIDENCE_MAX_BYTES
            || count($this->recentLines) > 20
        ) {
            $removed = array_shift($this->recentLines);
            if (is_string($removed)) {
                $this->recentBytes -= strlen($removed);
            }
        }
    }

    private function storeCurrentEntry(): void {
        if (empty($this->currentEntry)) {
            return;
        }
        $this->errorEntries[] = $this->currentEntry;
        if (count($this->errorEntries) > 15) {
            array_shift($this->errorEntries);
        }
        $this->currentEntry = array();
        $this->currentEntryBytes = 0;
        $this->currentEntryTruncated = false;
    }

    /**
     * Append one continuation chunk to an entry held as a list of lines.
     *
     * @param array<int, string> $entry
     * @param int $entryBytes Running byte count of $entry, kept in step.
     * @param bool $truncated Set to true once the entry reaches its byte budget.
     */
    private static function appendToLines(
        array &$entry,
        int &$entryBytes,
        bool &$truncated,
        string $line
    ): void {
        if ($truncated) {
            return;
        }
        if ($entryBytes >= ABJ404_Solution_LegacyLogLine::ERROR_EXCERPT_MAX_BYTES) {
            self::markLinesTruncated($entry, $entryBytes, $truncated);
            return;
        }
        $available = ABJ404_Solution_LegacyLogLine::ERROR_EXCERPT_MAX_BYTES - $entryBytes;
        if (strlen($line) <= $available) {
            $entry[] = $line;
            $entryBytes += strlen($line);
            return;
        }
        self::markLinesTruncated($entry, $entryBytes, $truncated);
    }

    /** @param array<int, string> $entry */
    private static function markLinesTruncated(array &$entry, int &$entryBytes, bool &$truncated): void {
        if ($truncated) {
            return;
        }
        $targetBytes = max(0, ABJ404_Solution_LegacyLogLine::ERROR_EXCERPT_MAX_BYTES - strlen(ABJ404_Solution_LegacyLogLine::TRUNCATION_MARKER));
        $excessBytes = max(0, $entryBytes - $targetBytes);
        while ($excessBytes > 0 && $entry !== array()) {
            $lastKey = array_key_last($entry);
            $last = (string)$entry[$lastKey];
            $lastBytes = strlen($last);
            if ($lastBytes <= $excessBytes) {
                array_pop($entry);
                $entryBytes -= $lastBytes;
                $excessBytes -= $lastBytes;
                continue;
            }
            $retainedBytes = $lastBytes - $excessBytes;
            $entry[$lastKey] = (string)substr($last, 0, $retainedBytes);
            $entryBytes -= $excessBytes;
            $excessBytes = 0;
        }
        if ($entry === array()) {
            $entry[] = ABJ404_Solution_LegacyLogLine::TRUNCATION_MARKER;
        } else {
            $lastKey = array_key_last($entry);
            $entry[$lastKey] .= ABJ404_Solution_LegacyLogLine::TRUNCATION_MARKER;
        }
        $entryBytes += strlen(ABJ404_Solution_LegacyLogLine::TRUNCATION_MARKER);
        $truncated = true;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DebugLogSupportExcerpt::class);
}
