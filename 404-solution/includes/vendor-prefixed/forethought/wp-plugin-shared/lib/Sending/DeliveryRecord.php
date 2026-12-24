<?php
/** Read one stored delivery row: its attempt count, its due time and its identity among the stored rows. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/**
 * @internal
 */
final class DeliveryRecord
{
    /** Recover legacy sending states as soon as their stored attempt time permits. */
    public static function isPending(array $record): bool
    {
        return in_array($record['state'] ?? 'queued', ['queued', 'sending'], true);
    }

    /** Read the number of prior attempts, tolerating historical missing metadata. */
    public static function attempts(array $record): int
    {
        return is_int($record['attempts'] ?? null) ? max(0, $record['attempts']) : 0;
    }

    /** Return the due time, treating an absent or unusable legacy deadline as due now. */
    public static function dueAt(array $record, int $now): int
    {
        $next = $record['next_attempt_at'] ?? null;
        if (is_int($next)) {
            return $next;
        }
        $time = is_string($next) ? strtotime($next, $now) : false;
        return $time === false ? $now : $time;
    }

    /** The stored row with this request ID, or null. */
    public static function find(array $records, string $id): ?array
    {
        foreach ($records as $record) {
            if (is_array($record) && ($record['request_id'] ?? null) === $id) {
                return $record;
            }
        }
        return null;
    }

    /** The typed error for a stored record or its store. */
    public static function error(string $code, string $message, ?Throwable $cause = null): PackageError
    {
        return new PackageError($code, 'sending.record', $message, 'Check the configured store and its record codec.', $cause);
    }
}
