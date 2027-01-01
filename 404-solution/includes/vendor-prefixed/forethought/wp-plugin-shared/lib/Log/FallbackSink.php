<?php
/** The database fallback ring as the file log uses it: read the pending lines, acknowledge them, store a refused line. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\DroppedHandle;
use Throwable;

/**
 * Wraps the configured DbFallbackRing, if any, so a ring failure is diagnosed and never reaches the writer or reader.
 *
 * Without a configured ring every method answers as an empty ring would. The same holds while WordPress has lost its
 * database: a statement would then end the request before the line reaches the file, and the ring's lines keep until a
 * later write drains them.
 *
 * @phpstan-import-type Snapshot from DbFallbackRing
 */
final class FallbackSink
{
    private ?DbFallbackRing $ring;

    /** Use the section's fallback option, if it declares one. No database call runs here. */
    public function __construct(LogSection $section)
    {
        $option = $section->fallbackOption();
        $this->ring = $option === null ? null : new DbFallbackRing($option['name'], $option['versionKey']);
    }

    /** Whether the plugin configured a database ring. */
    public function isConfigured(): bool
    {
        return $this->ring !== null;
    }

    /**
     * The ring's current row, marked with how many of its front lines the log file at $path already holds.
     *
     * @return Snapshot|null Null when there is no ring or it cannot be read.
     */
    public function pending(?string $path): ?array
    {
        if ($this->ring !== null && DroppedHandle::nextStatementMayEndRequest()) {
            return null;
        }
        try {
            $snapshot = $this->ring === null ? null : $this->ring->snapshot();
            if ($snapshot !== null && $path !== null) {
                $snapshot['skip'] = (new DrainRecord($path))->skipFor($snapshot);
            }
            return $snapshot;
        } catch (Throwable $cause) {
            LogFailure::diagnose('fallback_read', $cause);
            return null;
        }
    }

    /**
     * @param Snapshot|null $pending
     * @return list<string> Pending records, less those already in the file, as they will appear in the active file.
     */
    public static function records(?array $pending): array
    {
        $lines = array_slice($pending['lines'] ?? [], $pending['skip'] ?? 0);
        if ($lines === [] || $pending['versionKey'] !== 'v') {
            return $lines;
        }

        // An existing 404 sent cursor already counts this summary as a physical line.
        $summary = '[' . count($lines)
            . ' line(s) kept in the database while the log file was unwritable; '
            . $pending['dropped'] . ' older dropped]';
        return array_merge([$summary], $lines);
    }

    /** Remove the lines a writer has put in the file from the ring. A failure is diagnosed and the lines drain again. */
    public function acknowledge(array $pending): void
    {
        try {
            $this->ring->acknowledge($pending);
        } catch (Throwable $cause) {
            LogFailure::diagnose('fallback_acknowledge', $cause);
        }
    }

    /** Put a line the file refused behind the ring's pending lines; false when there is no ring or it refuses. */
    public function store(string $line): bool
    {
        if ($this->ring === null || DroppedHandle::nextStatementMayEndRequest()) {
            return false;
        }
        try {
            $this->ring->append($line);
            return true;
        } catch (Throwable $cause) {
            LogFailure::diagnose('fallback_write', $cause);
            return false;
        }
    }
}
