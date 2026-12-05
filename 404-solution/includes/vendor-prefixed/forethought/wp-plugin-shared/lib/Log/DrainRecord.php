<?php
/** Which fallback ring lines the active log file already holds, kept beside the file. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ErrorException;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/**
 * Record, per ring row identity, how far that row's lines have been written to the log file.
 *
 * The ring row says what is still to drain, but a reader can see it stale: the drainer's acknowledge may be
 * uncommitted inside its caller's transaction, a REPEATABLE READ snapshot may predate it, or a replica may lag.
 * The file the lines went to is not subject to any of that, so the answer is kept beside it. Writers record after
 * the lines are in the file and while they hold the append lock; readers ask under the same lock (shared), so the
 * record and the file always agree. A crash between the file write and the record leaves a duplicate on the next
 * drain, as before; a failed record write is diagnosed and has the same effect.
 *
 * @phpstan-import-type Snapshot from DbFallbackRing
 * @internal
 */
final class DrainRecord
{
    /** Row identities remembered, newest last: a stale view can show a row older than the latest drained one. */
    private const MAX_ROWS = 8;
    private const SUFFIX = '.drained';

    private string $path;

    /** @param string $active The active log file this record sits beside. */
    public function __construct(string $active)
    {
        $this->path = self::pathFor($active);
    }

    /** The sidecar's path for an active log file. */
    public static function pathFor(string $active): string
    {
        return $active . self::SUFFIX;
    }

    /**
     * How many lines at the front of the snapshot are already in the log file.
     *
     * @param Snapshot $snapshot
     */
    public function skipFor(array $snapshot): int
    {
        $count = count($snapshot['lines']);
        if ($count === 0 || $snapshot['id'] === null) {
            return 0;
        }
        $written = $this->read()[$snapshot['id']] ?? null;
        if ($written === null) {
            return 0;
        }
        $first = $snapshot['end'] - $count;
        return min($count, max(0, $written - $first));
    }

    /**
     * Note that every line of the snapshot is now in the log file. Never throws: the lines are already stored.
     *
     * @param Snapshot $snapshot
     */
    public function record(array $snapshot): void
    {
        if ($snapshot['id'] === null || $snapshot['lines'] === []) {
            return;
        }
        $rows = $this->read();
        $end = max($rows[$snapshot['id']] ?? 0, $snapshot['end']);
        unset($rows[$snapshot['id']]);
        $rows[$snapshot['id']] = $end;
        $encoded = json_encode(['rows' => array_slice($rows, -self::MAX_ROWS, null, true)], JSON_FORCE_OBJECT);
        $path = $this->path;
        $written = $encoded === false ? false : LogFilesystem::capture(
            static fn () => file_put_contents($path, $encoded),
            $warning
        );
        if ($written !== strlen((string) $encoded)) {
            self::diagnose('write', $warning);
        }
    }

    /** @return array<string, int> Row identity to the absolute position after its last written line. */
    private function read(): array
    {
        $path = $this->path;
        if (!LogFilesystem::capture(static fn (): bool => is_file($path), $warning)) {
            return [];
        }
        $raw = LogFilesystem::capture(static fn () => file_get_contents($path), $warning);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $rows = is_array($decoded) && is_array($decoded['rows'] ?? null) ? $decoded['rows'] : null;
        if ($rows === null) {
            // Unreadable or damaged: draining everything again is the safe answer, as without a record.
            self::diagnose('read', $warning);
            return [];
        }
        return array_filter($rows, static fn ($end, $id): bool => is_string($id) && is_int($end) && $end >= 0, ARRAY_FILTER_USE_BOTH);
    }

    private static function diagnose(string $operation, ?ErrorException $warning): void
    {
        Diagnostic::write(new PackageError(
            'LOG_OPERATION_FAILED',
            'log.drainRecord.' . $operation,
            'The record of which fallback lines the log file already holds could not be used.',
            'Check the permissions and free space for the log directory.',
            $warning
        ));
    }
}
