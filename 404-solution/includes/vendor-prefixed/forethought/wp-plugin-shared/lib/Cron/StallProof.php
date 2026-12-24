<?php
/** Site-wide evidence that WordPress is no longer dispatching its queue. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\DeclaredName;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class StallProof
{
    private const OVERDUE_SECONDS = 900;

    private string $option;
    /** @var callable(array): mixed */
    private $write;

    public function __construct(string $option, callable $write)
    {
        $this->option = $option;
        $this->write = $write;
    }

    /** Keep evidence after the consumer removes the event that originally proved the stall. */
    public function proven(array $snapshot, int $now): bool
    {
        $record = \get_option($this->option);
        if (is_array($record) && ($record['version'] ?? null) === 1) {
            return true;
        }
        $oldest = self::oldestStoredEventTimestamp($snapshot);
        if ($oldest === null || $now - $oldest <= self::OVERDUE_SECONDS) {
            return false;
        }
        $record = ['version' => 1, 'observed_at' => $now, 'event_timestamp' => $oldest];
        ($this->write)($record);
        DeclaredName::stored(\get_option($this->option), $record, 'cron.writeStall');
        return true;
    }

    /** A real cron init retires earlier proof, even when no package event is due. */
    public function observeRequest(): void
    {
        try {
            if (\wp_doing_cron() && \get_option($this->option) !== false) {
                \delete_option($this->option);
            }
        } catch (Throwable $cause) {
            Diagnostic::write(new PackageError('CRON_PROOF_RETIRE_FAILED', $this->option,
                'Could not retire the cron stall proof.', 'Check access to the WordPress options store.', $cause));
        }
    }

    private static function oldestStoredEventTimestamp(array $snapshot): ?int
    {
        $oldest = null;
        foreach ($snapshot as $timestamp => $hooks) {
            if (is_int($timestamp) && $timestamp > 0 && is_array($hooks) && $hooks !== []) {
                $oldest = min($oldest ?? $timestamp, $timestamp);
            }
        }
        return $oldest;
    }
}
