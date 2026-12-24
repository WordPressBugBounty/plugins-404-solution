<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/LogsHitsRebuildProgress.php';

/**
 * What the logs-hits rebuild does when one replay-safe unit runs out of time.
 *
 * Direct switches to ranged preaggregation after a statement timeout.
 * Preaggregate shrinks the log range, tail_fold shrinks the rollup key batch,
 * and merge and denormalize shrink the redirect range. Prepare, publish, cleanup and tail_stamp use
 * individual metadata probes or DDL operations. Those cannot be split without
 * breaking the schema or the publication boundary. A range at its floor also
 * has no smaller supported unit. The checkpoint carries consecutive failures
 * of the same step so a recoverable timeout does not close the health gate.
 *
 * @phpstan-import-type State from ABJ404_Solution_LogsHitsRebuildProgress
 */
final class ABJ404_Solution_LogsHitsRebuildTimeoutPolicy {

    /** Consecutive timeouts of one unit that abandon its generation (the third one). */
    public const MAX_TIMEOUTS_PER_UNIT = 3;
    /** Floor for shrinking a timed-out log, rollup-key or redirect batch. */
    public const MIN_UNIT_SIZE = 100;

    /**
     * The checkpoint to retry from after a unit timed out.
     *
     * @param State $state The checkpoint state from before the unit that timed out.
     * @param int $fullMergeUnitSize Redirect ids in a merge unit that has not been shrunk.
     * @param int|null $directChunkSize Range seeded from a genuine direct statement timeout.
     * @return State|null The state to retry from, or null when the unit has now
     *         timed out too many times in a row and its generation is abandoned.
     */
    public static function stateAfterTimeout(array $state, int $fullMergeUnitSize, ?int $directChunkSize = null): ?array {
        if ($state['phase'] === 'direct' && $directChunkSize !== null) {
            $state['phase'] = 'preaggregate';
            $state['chunk_size'] = $directChunkSize;
            unset($state['timeout_streak']);
            return $state;
        }
        $streak = ($state['timeout_streak'] ?? 0) + 1;
        if ($streak >= self::MAX_TIMEOUTS_PER_UNIT) {
            return null;
        }
        $state['timeout_streak'] = $streak;
        if ($state['phase'] === 'preaggregate' || $state['phase'] === 'tail_fold') {
            $state['chunk_size'] = self::halved($state['chunk_size']);
        } elseif ($state['phase'] === 'merge' || $state['phase'] === 'denormalize') {
            $state['merge_chunk_size'] = self::halved($state['merge_chunk_size'] ?? $fullMergeUnitSize);
        }
        return $state;
    }

    /**
     * @param State $before
     * @param State $after
     */
    public static function describeRetry(array $before, array $after, int $fullMergeUnitSize): string {
        if ($before['phase'] !== $after['phase']) { return 'A later request preaggregates smaller ranges.'; }
        if ($after['chunk_size'] < $before['chunk_size'] || ($after['merge_chunk_size'] ?? $fullMergeUnitSize)
                < ($before['merge_chunk_size'] ?? $fullMergeUnitSize)) {
            return 'A later request retries with a smaller batch.';
        }
        return 'A later request retries the same step.';
    }

    private static function halved(int $size): int {
        return min($size, max(self::MIN_UNIT_SIZE, intdiv($size, 2)));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsHitsRebuildTimeoutPolicy::class);
}
