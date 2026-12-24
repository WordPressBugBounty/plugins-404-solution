<?php
/**
 * Pure database connectivity error taxonomy.
 *
 * Owns string-based classification of transport-level failures: network
 * connection drops, query-execution timeouts, packet size limits, and
 * deadlock / lock-wait contention. These are the error classes the retry
 * and staged-build "resumable kill" policies act on.
 *
 * No side effects: callers reuse the matchers without inheriting recovery
 * behavior.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// allow-no-test-found: covered through DatabaseInfrastructureErrorTaxonomy facade by tests/ErrorClassifierTest.php and tests/StagedBuildHostQuirksTest.php
class ABJ404_Solution_DatabaseConnectivityErrorTaxonomy {

    /** @var array<int, string> */
    private const COMMANDS_OUT_OF_SYNC_MARKERS = array(
        'commands out of sync',
        'cr_commands_out_of_sync',
        'errno 2014',
        'errno: 2014',
        'error 2014:',
        '[2014]',
        '(2014)',
    );

    /** @var array<int, string> The engine killed this statement to break a lock cycle (1213). */
    private const DEADLOCK_MARKERS = array(
        'deadlock found',
        'lock deadlock; retry transaction',
        'error 1213',
    );

    /** @var array<int, string> The statement waited too long for a lock another session held (1205). */
    private const LOCK_WAIT_TIMEOUT_MARKERS = array(
        'lock wait timeout exceeded',
        'error 1205',
    );

    /** @var ABJ404_Solution_Functions */
    private $f;

    /**
     * @param ABJ404_Solution_Functions $functions
     */
    public function __construct($functions) {
        $this->f = $functions;
    }

    /** @param string|null $errorText @return bool */
    public function isTransientConnectionError(?string $errorText): bool {
        $errorText = $errorText ?? '';
        if ($errorText === '') {
            return false;
        }
        $lower = strtolower($errorText);
        $transientMarkers = array(
            'server has gone away',
            'lost connection to mysql server',
            'error while sending query packet',
            'packets out of order',
            'connection was killed',
        );
        foreach ($transientMarkers as $marker) {
            if ($this->f->strpos($lower, $marker) !== false) {
                return true;
            }
        }
        foreach (array('2006', '2013', '2055') as $code) {
            if ($this->f->strpos($lower, '[' . $code . ']') !== false
                || $this->f->strpos($lower, '(' . $code . ')') !== false
                || $this->f->strpos($lower, 'errno ' . $code) !== false
                || $this->f->strpos($lower, 'errno: ' . $code) !== false
                || $this->f->strpos($lower, 'error: ' . $code . ' ') !== false
                || $this->f->strpos($lower, 'error ' . $code . ':') !== false) {
                return true;
            }
        }
        return false;
    }

    /** @param string $errorText @return bool */
    public function isQueryTimeoutError(string $errorText): bool {
        return ABJ404_Solution_StatementTimeoutText::isTimeoutError($errorText);
    }

    /** @param string $errorText @return bool */
    public function isPacketTooLarge(string $errorText): bool {
        if ($errorText === '') {
            return false;
        }
        $lower = strtolower($errorText);
        return ($this->f->strpos($lower, 'max_allowed_packet') !== false ||
            $this->f->strpos($lower, 'got a packet bigger') !== false ||
            $this->f->strpos($lower, '1153') !== false);
    }

    /** @param string $errorText @return bool Deadlock (1213) or lock wait timeout (1205). */
    public function isDeadlockOrLockTimeoutError(string $errorText): bool {
        return $this->containsAnyMarker($errorText, self::DEADLOCK_MARKERS)
            || $this->containsAnyMarker($errorText, self::LOCK_WAIT_TIMEOUT_MARKERS);
    }

    /**
     * A deadlock is a cycle the engine broke by killing this statement, so running it
     * again normally succeeds; a lock wait timeout means another session held the lock.
     * The two have different causes and remedies, so a message names the one that happened.
     *
     * @param string $errorText @return bool
     */
    public function isDeadlockError(string $errorText): bool {
        return $this->containsAnyMarker($errorText, self::DEADLOCK_MARKERS);
    }

    /**
     * @param string $errorText
     * @param array<int, string> $markers Lower-case fragments.
     * @return bool
     */
    private function containsAnyMarker(string $errorText, array $markers): bool {
        if ($errorText === '') {
            return false;
        }
        $lower = strtolower($errorText);
        foreach ($markers as $marker) {
            if ($this->f->strpos($lower, $marker) !== false) {
                return true;
            }
        }
        return false;
    }

    /** @param string $errorText @return bool */
    public function isCommandsOutOfSyncError(string $errorText): bool {
        if ($errorText === '') {
            return false;
        }
        $lower = strtolower($errorText);
        foreach (self::COMMANDS_OUT_OF_SYNC_MARKERS as $marker) {
            if ($this->f->strpos($lower, $marker) !== false) {
                return true;
            }
        }
        return false;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseConnectivityErrorTaxonomy::class);
}
