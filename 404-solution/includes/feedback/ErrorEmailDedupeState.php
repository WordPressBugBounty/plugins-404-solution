<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Persistence layer for the "last sent error line" dedupe pointer used by
 * ABJ404_Solution_Logging::emailErrorLogIfNecessary().
 *
 * The durable scalar lives in abj404_settings and is reached only through
 * ABJ404_Solution_LoggingStateStore. Its raw accessors avoid the settings
 * normalize-and-log pipeline. Request-local high-water marks prevent repeated
 * sends while a PHP request is still running.
 *
 * Pure persistence: no policy, no presentation, no email dispatch. Returns
 * the current pointer, decides whether a candidate error-line is already
 * recorded, and writes the pointer forward.
 */
class ABJ404_Solution_ErrorEmailDedupeState {

    /** @var int Latest error-log line emailed during this PHP request. */
    private static $lastSentErrorLineThisRequest = 0;
    /** @var string Latest error signature emailed during this PHP request. */
    private static $lastSentErrorSignatureThisRequest = '';
    /** @var string Debug file path associated with the request-local dedupe state. */
    private static $lastSentDebugFilePathThisRequest = '';

    /**
     * Recursion-safe accessor for the durable last-sent-line scalar. Owns the
     * storage key; reads/writes only via its raw accessors so the dedupe
     * pointer never passes through the settings normalize pipeline.
     *
     * @var ABJ404_Solution_LoggingStateStore
     */
    private $loggingStateStore;

    /** @param ABJ404_Solution_LoggingStateStore $loggingStateStore */
    public function __construct($loggingStateStore) {
        $this->loggingStateStore = $loggingStateStore;
    }

    /**
     * @param string|null $releasedSentinelPath Upgrade-only: 4.4.2's LoggingFeedbackDispatcher, still in memory during
     *     an update, passes its sentinel file. The pointer lives in the state store. Delete with 4.4.2 update support.
     * @return int Durable last-sent line number, or -1 when no record exists.
     */
    public function readSentLine(?string $releasedSentinelPath = null): int {
        return $this->loggingStateStore->getLastSentLine();
    }

    /**
     * Decide whether the latest-found error line has already been emailed.
     *
     * Combines the durable pointer (sentLine) with the request-local high-
     * water marks. Two requests for the same debug file path within a single
     * PHP process are deduped on either:
     *
     *   - the line number having already advanced past the latest, OR
     *   - the error signature exactly matching the last one we sent (which
     *     catches cases where the log file has been rotated and line numbers
     *     reset but the same recurring error is still on top).
     *
     * @param int $sentLine Durable pointer (from readSentLine()).
     * @param array{num: int, line: string|null, total_error_count?: int} $latestErrorLineFound
     * @param string $debugFilePath
     * @return bool true if the latest-found line has already been sent.
     */
    public function isAlreadySent(int $sentLine, array $latestErrorLineFound, string $debugFilePath): bool {
        $latestNum = (int)($latestErrorLineFound['num'] ?? -1);
        $latestSignature = (string)($latestErrorLineFound['line'] ?? '');

        $effectiveSentLine = $sentLine;
        if (self::$lastSentDebugFilePathThisRequest === $debugFilePath) {
            $effectiveSentLine = max($effectiveSentLine, self::$lastSentErrorLineThisRequest);
        }
        if ($latestNum <= $effectiveSentLine) {
            return true;
        }
        if (self::$lastSentDebugFilePathThisRequest === $debugFilePath
            && $latestSignature !== ''
            && $latestSignature === self::$lastSentErrorSignatureThisRequest) {
            return true;
        }
        return false;
    }

    /**
     * Verify the advancing pointer before dispatch. Unconfirmed persistence
     * must not allow the same report to be sent every time cron runs.
     *
     * @param array{num: int, line: string|null, total_error_count?: int} $latestErrorLineFound
     */
    public function recordSentLine(string $debugFilePath, array $latestErrorLineFound): bool {
        $latestNum = (int)($latestErrorLineFound['num'] ?? -1);
        $this->loggingStateStore->setLastSentLine($latestNum);
        if ($this->loggingStateStore->getLastSentLine() !== $latestNum) {
            return false;
        }
        self::$lastSentErrorLineThisRequest = $latestNum;
        self::$lastSentErrorSignatureThisRequest = (string)($latestErrorLineFound['line'] ?? '');
        self::$lastSentDebugFilePathThisRequest = $debugFilePath;
        return true;
    }

    /**
     * The call the previous release's LoggingFeedbackDispatcher makes: the sentinel file path first, then the debug
     * file and the latest error line. That release kept the pointer in the sentinel file; this one keeps it in the
     * state store that readSentLine() reads, so the sentinel path is ignored. The dispatcher of that release is
     * the only caller and a request that runs while the plugin updates can still hold it. Delete with 4.4.2 update support.
     *
     * @param string $sentinelFilePath Ignored.
     * @param array{num: int, line: string|null, total_error_count?: int} $latestErrorLineFound
     */
    public function recordSent(string $sentinelFilePath, string $debugFilePath, array $latestErrorLineFound): bool {
        return $this->recordSentLine($debugFilePath, $latestErrorLineFound);
    }

    /**
     * Test seam: reset the request-local statics. Called from test setUp() to
     * keep ParaTest workers' Logging::emailErrorLogIfNecessary() runs from
     * leaking dedupe state across tests in the same worker. Not used in
     * production.
     */
    public static function resetRequestLocalsForTesting(): void {
        self::$lastSentErrorLineThisRequest = 0;
        self::$lastSentErrorSignatureThisRequest = '';
        self::$lastSentDebugFilePathThisRequest = '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ErrorEmailDedupeState::class);
}
