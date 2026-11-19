<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/LogsHitsRebuildProgress.php';

/**
 * What the logs-hits rebuild does when one replay-safe unit runs out of time.
 *
 * A timed-out unit changed nothing the checkpoint depends on, so the same unit
 * is tried again later at half the size. Only a unit that keeps timing out is
 * given up on: the third consecutive timeout of the same unit abandons the
 * generation. The count lives in the checkpoint (`timeout_streak`), not in the
 * health gate, because a recoverable timeout is not a gate failure and must not
 * close the gate or raise an admin notice.
 *
 * @phpstan-import-type State from ABJ_404_Solution_LogsHitsRebuildProgress
 */
final class ABJ_404_Solution_LogsHitsRebuildTimeoutPolicy {

    /** Consecutive timeouts of one unit that abandon its generation (the third one). */
    public const MAX_TIMEOUTS_PER_UNIT = 3;
    /** A timed-out unit is never shrunk below this many log rows or redirect ids. */
    public const MIN_UNIT_SIZE = 100;

    /**
     * The checkpoint to retry from after a unit timed out.
     *
     * @param State $state The checkpoint state from before the unit that timed out.
     * @param int $fullMergeUnitSize Redirect ids in a merge unit that has not been shrunk.
     * @return State|null The state to retry from, or null when the unit has now
     *         timed out too many times in a row and its generation is abandoned.
     */
    public static function stateAfterTimeout(array $state, int $fullMergeUnitSize): ?array {
        $streak = ($state['timeout_streak'] ?? 0) + 1;
        if ($streak >= self::MAX_TIMEOUTS_PER_UNIT) {
            return null;
        }
        $state['timeout_streak'] = $streak;
        if ($state['phase'] === 'preaggregate' || $state['phase'] === 'tail_fold') {
            $state['chunk_size'] = self::halved($state['chunk_size']);
        } elseif ($state['phase'] === 'merge') {
            $state['merge_chunk_size'] = self::halved($state['merge_chunk_size'] ?? $fullMergeUnitSize);
        }
        return $state;
    }

    private static function halved(int $size): int {
        return max(self::MIN_UNIT_SIZE, intdiv($size, 2));
    }
}
