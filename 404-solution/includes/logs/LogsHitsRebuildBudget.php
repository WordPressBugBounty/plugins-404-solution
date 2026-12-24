<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Signals that a rebuild slice has no safe query time left.
 *
 * The timeout is a liveness budget, not a security boundary. Callers should
 * catch this exception and yield the rebuild to a later request.
 */
class ABJ404_Solution_LogsHitsRebuildYield extends RuntimeException {
}

/**
 * Pure wall-clock policy for one logs-hits rebuild slice.
 *
 * The clock is injected so callers and tests use the same monotonic virtual
 * time. The five-second slice and request deadline are scheduling limits, not
 * a guarantee that a database server will cancel work at those boundaries.
 */
class ABJ404_Solution_LogsHitsRebuildBudget {

    const SLICE_SECONDS = 5.0;
    const REQUEST_SECONDS = 20.0;
    const BOOKKEEPING_RESERVE_SECONDS = 0.5;
    // Slices control admission. An admitted statement can finish using the
    // remaining request allowance without being killed at the slice boundary.
    const MIN_SLICE_HEADROOM_SECONDS = 1.5;
    const MAX_WORK_UNITS = 12;
    const INITIAL_LOG_CHUNK_SIZE = 5000;
    const TARGET_LOG_UNIT_SECONDS = 0.5;

    /** @var ABJ404_Solution_Clock */
    private $clock;

    /** @var float */
    private $deadline;

    /** @var float Hard request deadline, including time before this callback. */
    private $requestDeadline;

    /** @var int Bounds SQL and checkpoint overhead even on a very fast host. */
    private $workUnitsLeft = self::MAX_WORK_UNITS;

    /**
     * @param ABJ404_Solution_Clock $clock
     * @param array<string,mixed> $options
     */
    public function __construct(ABJ404_Solution_Clock $clock, array $options = array()) {
        $this->clock = $clock;
        $now = $clock->nowFloat();
        $this->deadline = $now + self::SLICE_SECONDS;
        $this->requestDeadline = $now + self::REQUEST_SECONDS;

        $startedAt = isset($options['request_started_at'])
            ? $options['request_started_at']
            : null;
        if (is_numeric($startedAt) && is_finite((float)$startedAt)) {
            $startedAt = (float)$startedAt;
            if ($startedAt > 0.0 && $startedAt <= $now) {
                $this->requestDeadline = min($this->requestDeadline, $startedAt + self::REQUEST_SECONDS);
            }
        }
        $this->deadline = min($this->deadline, $this->requestDeadline);
    }

    /** @return float */
    public function remainingSeconds(): float {
        return max(0.0, $this->deadline - $this->clock->nowFloat());
    }

    /** Absolute SQL deadline with time reserved to checkpoint or release ownership. */
    public function statementDeadline(): float {
        return $this->requestDeadline - self::BOOKKEEPING_RESERVE_SECONDS;
    }

    /**
     * Whether another unit has scheduling and SQL headroom.
     *
     * @return bool
     */
    public function canStart(float $estimatedSeconds = 0.0): bool {
        if ($this->workUnitsLeft <= 0) { return false; }
        $now = $this->clock->nowFloat();
        return $this->deadline - $now >= max(self::MIN_SLICE_HEADROOM_SECONDS, $estimatedSeconds)
            && $this->requestDeadline - $now >= max(1.0, $estimatedSeconds) + self::BOOKKEEPING_RESERVE_SECONDS;
    }

    /** Account for one successfully completed replay-safe phase unit. */
    public function completeUnit(): void {
        $this->workUnitsLeft--;
    }

    /** Size the next log unit from successful work, with bounded growth. */
    public function nextLogChunkSize(int $current, float $elapsed): int {
        $seconds = max(0.001, $elapsed);
        $predicted = (int)floor($current * self::TARGET_LOG_UNIT_SECONDS / $seconds);
        return max(100, min(100000, $current * 2, $predicted));
    }

    /**
     * Return a bounded SQL timeout, reserving time to persist the checkpoint.
     *
     * @throws ABJ404_Solution_LogsHitsRebuildYield
     */
    public function statementTimeout(): ABJ404_Solution_StatementTimeout {
        // Recheck after lease checks and earlier statements in the same unit.
        $timeout = ABJ404_Solution_StatementTimeout::safetyNet()->beforeDeadline(
            $this->statementDeadline(), $this->clock);
        if ($this->remainingSeconds() < self::MIN_SLICE_HEADROOM_SECONDS || $timeout === null) {
            throw new ABJ404_Solution_LogsHitsRebuildYield(
                'Logs-hits rebuild budget exhausted before the next query.',
                408
            );
        }
        return $timeout;
    }

    /**
     * The seconds a statement may run, as a plain int.
     *
     * Release 4.4.2 answered this question with a fixed 4 second kill, and its statistics rollup service and repository
     * ask it that way. A rollup pass that booted on 4.4.2 builds this class from the swapped files and asks it here; the
     * answer is the current budget's own limit (the safety net or less, never the old short kill), and the gate is the
     * same one statementTimeout() applies. Delete with 4.4.2 update support.
     *
     * @throws ABJ404_Solution_LogsHitsRebuildYield
     */
    public function timeoutSeconds(): int {
        return $this->statementTimeout()->seconds();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(
        ABJ404_Solution_LogsHitsRebuildYield::class,
        ABJ404_Solution_LogsHitsRebuildBudget::class
    );
}
