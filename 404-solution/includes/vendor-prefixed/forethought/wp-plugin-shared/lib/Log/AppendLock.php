<?php
/** The active log file's append lock and the process-wide record that this process holds it. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ErrorException;

/**
 * Take the lock that orders every physical write and read snapshot of the active file, and remember in this
 * process that it is held, so a nested write skips the file instead of waiting on its own lock
 * (docs/fallback-drain-ordering.md, section 2).
 */
final class AppendLock
{
    /** Pauses between lock attempts when a ring is configured; about one second in total. */
    private const WAITS_MICROS = [1000, 2000, 4000, 8000, 16000, 32000, 64000, 128000, 256000, 500000];

    /** Whether this process holds the active file's append lock for a write or read snapshot. */
    private static bool $held = false;

    /** Whether a lock taken earlier in this process is still held. */
    public static function isHeld(): bool
    {
        return self::$held;
    }

    /** Record that this process now holds the lock; call it as soon as {@see acquire()} succeeds. */
    public static function enter(): void
    {
        self::$held = true;
    }

    /** Record that this process no longer relies on the lock; call it in a `finally` after {@see enter()}. */
    public static function leave(): void
    {
        self::$held = false;
    }

    /**
     * Take the active file's append lock. With a ring the wait is bounded: the holder may be
     * waiting on a ring row that this request's own open transaction has locked.
     *
     * @param resource $handle
     * @param bool $bounded Whether a database ring is configured, which makes a plain wait unsafe.
     * @return string|null The failed lock operation, or null on success.
     */
    public static function acquire($handle, int $mode, bool $bounded, ?ErrorException &$warning): ?string
    {
        if (!$bounded) {
            // No database work runs under the lock without a ring, so a plain wait cannot form a cycle.
            return LogFilesystem::capture(static fn (): bool => flock($handle, $mode), $warning) ? null : 'lock';
        }
        foreach ([0, ...self::WAITS_MICROS] as $micros) {
            if ($micros > 0) {
                usleep($micros);
            }
            $wouldBlock = 0;
            $locked = LogFilesystem::capture(
                static function () use ($handle, $mode, &$wouldBlock): bool {
                    return flock($handle, $mode | LOCK_NB, $wouldBlock);
                },
                $warning
            );
            if ($locked) {
                return null;
            }
            if (!$wouldBlock) {
                return 'lock';
            }
        }
        return 'lock_wait';
    }
}
