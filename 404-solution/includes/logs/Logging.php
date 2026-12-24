<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\Redactor;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once dirname(__DIR__) . '/feedback/SupportLogExcerpt.php';

/* Static functions that can be used from anywhere.  */

class ABJ404_Solution_Logging {

    /** If an error happens then we will also output these.
     * @var array<int, string|callable(): string>
     */
    private static $storedDebugMessages = array();

    /** Used to store the last line sent from the debug file. */
    const LAST_SENT_LINE = 'last_sent_line';
    
    /** Used to store the the debug filename. */
    const DEBUG_FILE_KEY = 'debug_file_key';
    
    /** @var self|null */
    private static $instance = null;
    /**
     * Test seam: install or clear the cached singleton instance without
     * private-field reflection. Pass null to reset between tests; pass a
     * configured instance (or double) to install it. Mirrors the setInstance()
     * contract on DataAccess / PluginLogic (M105 singleton-reset seam).
     *
     * @param self|null $instance
     * @return void
     */
    public static function setInstance($instance) {
        self::$instance = $instance;
    }
    /**
     * Return the current singleton instance without consulting the container
     * or building a new one. Used by `ABJ404_Solution_ServiceLocator::get()` to honor a test-installed
     * singleton override (or any other code that has populated `$instance`
     * directly) without forcing the container to cache a stale binding.
     * Mirrors the `peekInstance()` pattern on PluginLogic.
     *
     * @return self|null
     */
    public static function peekInstance() {
        return self::$instance;
    }

    /**
     * Factory for the DI container.
     *
     * This avoids recursion when the container's 'logging' service is defined in terms of getInstance().
     *
     * @return ABJ404_Solution_Logging
     */
    public static function createForContainer() {
        // Honor a pre-existing singleton override only when it satisfies the
        // canonical Logging contract. Sibling factories that bind
        // `$c->get('logging')` are strictly typed against
        // ABJ404_Solution_Logging; returning an anonymous double from here
        // would violate that contract and fatal at the call site. Anonymous
        // doubles still take effect via the ABJ404_Solution_ServiceLocator::get() override gate for
        // callers that route through ABJ404_Solution_ServiceLocator::get('logging') directly.
        if (self::$instance instanceof self) {
            // Drain any pending-errors buffer through the existing logger
            // before returning it, so the textdomain-too-early closure
            // contract holds even when a caller pre-populated the singleton.
            $existing = self::$instance;
            self::flushPendingErrorsTo($existing);
            return $existing;
        }

        // Create a fresh instance without consulting the container.
        $logger = new ABJ404_Solution_Logging();

        // Set the singleton before flushing so a recursive resolution
        // through this same factory does not build a second instance and
        // re-enter the flush loop.
        self::$instance = $logger;

        self::flushPendingErrorsTo($logger);

        return $logger;
    }

    /**
     * Drain $GLOBALS['abj404_pending_errors'] through $logger->errorMessage()
     * and clear the buffer. Safe to call when the buffer is empty.
     *
     * @param self $logger
     * @return void
     */
    private static function flushPendingErrorsTo(self $logger): void {
        if (!isset($GLOBALS['abj404_pending_errors']) || !is_array($GLOBALS['abj404_pending_errors'])) {
            return;
        }
        $pending = $GLOBALS['abj404_pending_errors'];
        unset($GLOBALS['abj404_pending_errors']);
        foreach ($pending as $message) {
            if (is_string($message)) {
                $logger->errorMessage($message);
            }
        }
    }

    /** @return self */
    public static function getInstance() {
        if (self::$instance !== null) {
            return self::$instance;
        }

        // If the DI container is initialized, prefer it.
        if (class_exists('ABJ404_Solution_ServiceContainer')) {
            $service = ABJ404_Solution_ServiceContainer::safeGet('logging');
            if ($service instanceof ABJ404_Solution_Logging) {
                self::$instance = $service;
                return self::$instance;
            }
        }

        $fresh = new ABJ404_Solution_Logging();
        self::$instance = $fresh;

        // log any errors that were stored before the logger existed.
        self::flushPendingErrorsTo($fresh);

        return $fresh;
    }
    private function __construct() {
    }

    /** @var ABJ404_Solution_DebugLogFileStore|null */
    private $debugLogFileStore = null;
    /** @var ABJ404_Solution_DebugLogReader|null */
    private $debugLogReader = null;
    /** @var ABJ404_Solution_LoggingMessageWriter|null */
    private $messageWriter = null;
    /** @var ABJ404_Solution_LoggingCapabilityDiagnostics|null */
    private $capabilityDiagnostics = null;
    /** @var ABJ404_Solution_LoggingFeedbackDispatcher|null */
    private $feedbackDispatcher = null;
    /** @var ABJ404_Solution_LogTimestampFormatter|null */
    private $timestampFormatter = null;
    /** @var ABJ404_Solution_LogDebugModeResolver|null */
    private $debugModeResolver = null;

    /** @return ABJ404_Solution_DebugLogFileStore */
    private function getDebugLogFileStore(): ABJ404_Solution_DebugLogFileStore {
        if ($this->debugLogFileStore === null) {
            $this->debugLogFileStore = new ABJ404_Solution_DebugLogFileStore(
                ABJ404_Solution_LoggingStateStore::resolve());
        }
        return $this->debugLogFileStore;
    }

    /** @return ABJ404_Solution_DebugLogReader */
    private function getDebugLogReader(): ABJ404_Solution_DebugLogReader {
        if ($this->debugLogReader === null) {
            $this->debugLogReader = new ABJ404_Solution_DebugLogReader(
                array($this, 'errorMessage'));
        }
        return $this->debugLogReader;
    }

    /** @return ABJ404_Solution_LoggingMessageWriter */
    private function getMessageWriter(): ABJ404_Solution_LoggingMessageWriter {
        if ($this->messageWriter === null) {
            $this->messageWriter = new ABJ404_Solution_LoggingMessageWriter(
                array($this, 'getTimestamp'),
                array($this, 'isDebug'),
                array($this, 'writeStructuredLine'),
                self::$storedDebugMessages,
                array('ABJ404_Solution_RoutineLoggingBridge', 'trace')
            );
        }
        return $this->messageWriter;
    }

    /** @return ABJ404_Solution_LoggingCapabilityDiagnostics */
    private function getCapabilityDiagnostics(): ABJ404_Solution_LoggingCapabilityDiagnostics {
        if ($this->capabilityDiagnostics === null) {
            $this->capabilityDiagnostics = new ABJ404_Solution_LoggingCapabilityDiagnostics();
        }
        return $this->capabilityDiagnostics;
    }

    /** @return ABJ404_Solution_LoggingFeedbackDispatcher */
    private function getFeedbackDispatcher(): ABJ404_Solution_LoggingFeedbackDispatcher {
        if ($this->feedbackDispatcher === null) {
            $this->feedbackDispatcher = new ABJ404_Solution_LoggingFeedbackDispatcher($this);
        }
        return $this->feedbackDispatcher;
    }

    /** @return ABJ404_Solution_LogTimestampFormatter */
    private function getTimestampFormatter(): ABJ404_Solution_LogTimestampFormatter {
        if ($this->timestampFormatter === null) {
            $this->timestampFormatter = new ABJ404_Solution_LogTimestampFormatter();
        }
        return $this->timestampFormatter;
    }

    /** @return ABJ404_Solution_LogDebugModeResolver */
    private function getDebugModeResolver(): ABJ404_Solution_LogDebugModeResolver {
        if ($this->debugModeResolver === null) {
            $this->debugModeResolver = new ABJ404_Solution_LogDebugModeResolver();
        }
        return $this->debugModeResolver;
    }

    /** @return boolean true if debug mode is on. false otherwise. */
    function isDebug() {
        return $this->getDebugModeResolver()->isDebug();
    }

    /** for the current timezone.
     * @return string */
    function getTimestamp() {
        return $this->getTimestampFormatter()->format();
    }

    /** Send a message to the log file if debug mode is on.
     * This goes to a file and is used by every other class so it goes here.
     * @param string $message
     * @param \Throwable|null $e If present then a stack trace is included.
     * @return void
     */
    function debugMessage(string $message, $e = null): void {
        $this->getMessageWriter()->debugMessage($message, $e);
    }

    /** Debug breadcrumb that is expensive to build; see LoggingMessageWriter::debugMessageLazy().
     * @param callable(): string $build Returns the message text. */
    function debugMessageLazy(callable $build): void {
        $this->getMessageWriter()->debugMessageLazy($build);
    }

    /** Send a message to the log.
     * This goes to a file and is used by every other class so it goes here.
     * @param string $message
     * @return void
     */
    function infoMessage(string $message): void {
        $this->getMessageWriter()->infoMessage($message);
    }
    /** Send a message to the log.
     * This goes to a file and is used by every other class so it goes here.
     * @param string $message
     * @return void
     */
    function warn(string $message): void {
        $this->getMessageWriter()->warn($message);
    }

    /** Durable WARN for a catch that degrades and carries on. See LoggingMessageWriter::describeCaught().
     * @param string $context What was attempted and what the code did instead.
     * @param \Throwable $e The caught failure. */
    function warnCaught(string $context, \Throwable $e): void {
        $this->warn(ABJ404_Solution_LoggingMessageWriter::describeCaught($context, $e));
    }

    /** Always send a message to the error_log.
     * This goes to a file and is used by every other class so it goes here.
     * @param string $message
     * @param \Exception|null $e
     * @return void
     */
    function errorMessage(string $message, $e = null): void {
        $this->getMessageWriter()->errorMessage($message, $e);
    }
    
    /** Log the user capabilities.
     * @param string $msg
     * @return void
     */
    function logUserCapabilities(string $msg): void {
        $this->debugMessage($this->getCapabilityDiagnostics()->format($msg));
    }

    /** Write a raw legacy caller line through the structured debug log, or retain it during an outage.
     *
     * This also covers disk-space failures (originally reported by 1 user, 2% of errors).
     * The fallback keeps logging failures from looping when a disk is full.
     *
     * @param string $line
     * @return bool True when the file or database retained the line.
     */
    function writeLineToDebugFile($line) {
        $line = (string)$line;
        if ($line === '') {
            return true;
        }
        [$level, $context] = $this->structuredFieldsFromLegacyLine($line);
        return $this->writeLogRecord($level, $line, $context);
    }

    /** Write exactly one structured normal record through the shared runtime. */
    public function writeStructuredLine(string $level, string $event): bool {
        return $this->writeLogRecord($level, $event, []);
    }

    /** @param array{legacy_import?: true} $context */
    private function writeLogRecord(string $level, string $event, array $context): bool {
        return ABJ404_Solution_RoutineLoggingBridge::traceAuthorized(
            'write',
            'write_flush_return',
            static function () use ($level, $event, $context): bool {
                $cause = 'shared runtime log unavailable';
                $loggingFailure = null;
                try {
                    $runtime = ABJ404_Solution_SharedRuntime::get();
                    if ($runtime !== null) {
                        $result = $runtime->log()->write($level, $event, $context);
                        if ($result->durable()) {
                            return true;
                        }
                        $cause = 'shared runtime log refused the record';
                    }
                } catch (Throwable $error) {
                    $loggingFailure = $error;
                }
                if ($loggingFailure !== null) {
                    $cause = 'shared runtime log threw ' . get_class($loggingFailure) . ' code ' . $loggingFailure->getCode();
                }
                $line = isset($context['legacy_import']) ? $event : '(' . strtoupper($level) . '): ' . $event;
                return self::recordEmergencyLine($line, $cause);
            }
        );
    }

    /**
     * Preserve a preformatted caller's timestamp and level using the existing legacy projection.
     * @return array{string, array{legacy_import?: true}}
     */
    private function structuredFieldsFromLegacyLine(string $line): array {
        if (preg_match(ABJ404_Solution_LegacyLogHeader::PATTERN, $line, $parts) === 1) {
            return [strtolower($parts[2]), ['legacy_import' => true]];
        }
        return ['info', []];
    }
    
    /** When primary logging fails, keep a redacted line or fixed marker within the usual database bounds. */
    public static function recordEmergencyLine(string $line, string $cause): bool {
        return ABJ404_Solution_DebugLogFileStore::recordFallbackLine(self::redactedLine($line), $cause);
    }

    /** The masked line, or a notice naming why it is withheld. Never the unmasked line, never a throw. */
    private static function redactedLine(string $line): string {
        try {
            return (new Redactor())->redact($line);
        } catch (Throwable $error) {
            $code = $error instanceof PackageError ? $error->getCode() : get_class($error);
            return '(ERROR): Log details omitted because PII redaction failed (' . $code . ').';
        }
    }

    /**
     * Transfer legacy diagnostic lines through the buffer to the active log.
     * @param list<string> $lines
     * @return bool True when the migration can remove its source file.
     */
    public function importFallbackLines(array $lines): bool {
        return ABJ404_Solution_DebugLogFileStore::importFallbackLines($lines);
    }

    /**
     * Queue a developer report for a new error. Advance the existing log
     * cursor before intake so a failed submission does not replay the line.
     *
     * @return bool Whether the queue accepted the report.
     */
    function emailErrorLogIfNecessary(): bool {
        return $this->getFeedbackDispatcher()->emailErrorLogIfNecessary();
    }

    /**
     * Drain a pending crash beacon (a fatal/OOM that could not phone home at the
     * time) and report it as a post-mortem `error` report. Called during daily
     * maintenance for opted-in sites.
     *
     * @return bool True if the crash report was queued.
     */
    function drainCrashBeaconIfNecessary(): bool {
        return $this->getFeedbackDispatcher()->drainCrashBeaconIfNecessary();
    }

    /**
     * Queue a due weekly heartbeat or reconcile a delivered snapshot.
     *
     * @return bool True if a heartbeat was sent successfully.
     */
    function sendHeartbeatIfDueWeekly(): bool {
        return $this->getFeedbackDispatcher()->sendHeartbeatIfDueWeekly();
    }

    /** @return array{num: int, line: string|null, total_error_count: int} */
    function getLatestErrorLine(): array {
        return $this->getDebugLogReader()->getLatestErrorLine($this->getDebugFilePath());
    }

    /** @return array<string, mixed> Request-scoped feedback snapshot. */
    function getDebugLogSnapshot(): array {
        return $this->getDebugLogReader()->getSnapshot($this->getDebugFilePath());
    }

    /** @return list<string> Lines held in the database after a log-file write failure. */
    public function getBufferedDebugLines(): array {
        return ABJ404_Solution_DebugLogReader::bufferedLines();
    }

    /** @return string Sanitized support excerpt from the same snapshot. */
    function getSanitizedLogExcerptForSupport() {
        return ABJ404_Solution_SupportLogExcerpt::formatSnapshot(
            $this->getDebugLogReader()->getSnapshot($this->getDebugFilePath())
        );
    }

    /**
     * Sanitize a single log line for privacy (GDPR compliance).
     *
     * @param string $line Log line to sanitize
     * @return string The masked line, or a notice when it could not be masked
     */
    public function sanitizeLogLine($line) {
        return self::redactedLine((string)$line);
    }

    /** Return the path to the debug file.
     * @return string
     */
    function getDebugFilePath() {
        return $this->getDebugLogFileStore()->getDebugFilePath();
    }
    
    /** @return string */
    function getDebugFilename(): string {
        return $this->getDebugLogFileStore()->getDebugFilename();
    }
    
    /** @return string */
    function getDebugFilePathOld(): string {
        return $this->getDebugFilePath() . "_old.txt";
    }

    /** @return string The current archive, or an older exact-name log left by migration. */
    public function getReadableDebugArchivePath(): string {
        return $this->getDebugLogFileStore()->findReadableArchive([
            'active' => $this->getDebugFilePath(),
            'archive' => $this->getDebugFilePathOld(),
        ]);
    }
    
    /** @return void */
    function limitDebugFileSize(): void {
        $this->getDebugLogFileStore()->limitDebugFileSize(
            $this->getDebugFilePathOld(),
            $this->getDebugFilePath()
        );
    }
    
    /** @return void */
    function removeLastSentErrorLineFromDatabase(): void {
        $this->getDebugLogFileStore()->removeLastSentErrorLineFromDatabase();
    }
    
    /** Deletes all files named abj404_debug_*.txt
     * @return boolean true if the file was deleted.
     */
    function deleteDebugFile() {
        return $this->getDebugLogFileStore()->deleteDebugFile();
    }
    
    /** 
     * @return int file size in bytes
     */
    function getDebugFileSize() {
        return $this->getDebugLogFileStore()->getDebugFileSize(
            $this->getDebugFilePath(),
            $this->getReadableDebugArchivePath()
        );
    }
    
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Logging::class);
}
