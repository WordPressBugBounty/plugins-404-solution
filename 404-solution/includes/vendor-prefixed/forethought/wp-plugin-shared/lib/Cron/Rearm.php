<?php
/** Restore missing and stale recurring events and pending single wakes. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class Rearm
{
    private const REARM_SECONDS = 600;

    private Locks $locks;
    private string $lease;

    public function __construct(Locks $locks, string $lease)
    {
        $this->locks = $locks;
        $this->lease = $lease;
    }

    /** Inspect the in-request store first and take the shared lease only for a potential repair. */
    public function check(array $events, bool $admin): void
    {
        $snapshot = EventStore::snapshot();
        $needed = [];
        foreach ($events as $event) {
            if (!$admin && ($event['kind'] === 'single' || $event['wanted'] !== null)) {
                continue;
            }
            if ($this->repairs($snapshot, $event) !== []) {
                $needed[] = $event;
            }
        }
        if ($needed !== [] && $this->locks->lease($this->lease, self::REARM_SECONDS) !== null) {
            $this->arm($needed, false);
        }
    }

    /** Re-read and repair under the same nonblocking lock used by explicit ensure(). */
    public function arm(array $events, bool $explicit): void
    {
        if ($events === []) {
            return;
        }
        $this->locks->hold('cron_arm', function () use ($events, $explicit): void {
            $snapshot = EventStore::snapshot(true);
            foreach ($events as $event) {
                try {
                    if ($this->restore($event, $snapshot, $explicit)) {
                        $snapshot = EventStore::snapshot();
                    }
                } catch (Throwable $cause) {
                    self::report($event, $cause);
                }
            }
        }, ['wait' => 0]);
    }

    private function restore(array $event, array $snapshot, bool $explicit): bool
    {
        $repairs = $this->repairs($snapshot, $event);
        if ($repairs === [] || (!$explicit && $event['wanted'] !== null && !($event['wanted'])())
            || ($event['kind'] === 'single' && !($event['pending'])())) {
            return false;
        }
        if ($event['kind'] === 'single') {
            if (!EventStore::scheduleSingle(self::first($event, 1), $event['hook'], $event['args'], $event['write'])) {
                self::report($event);
            }
            return true;
        }
        foreach ($repairs as $repair) {
            $this->restoreRecurring($event, $repair);
        }
        return true;
    }

    private function restoreRecurring(array $event, array $repair): void
    {
        $interval = EventStore::intervalSeconds(\wp_get_schedules()[$event['schedule']]['interval'] ?? null);
        if ($interval === null) {
            self::report($event);
            return;
        }
        $first = $repair['missing'] ? self::first($event, $interval) : null;
        if ($first !== null && !EventStore::scheduleRecurring($first, $event['schedule'], $event['hook'], $repair['args'], $event['write'])) {
            self::report($event);
            return;
        }
        foreach ($repair['stale'] as $stored) {
            // A write at the same timestamp overwrites this tuple's stale entry.
            if ($stored['timestamp'] === $first) {
                continue;
            }
            if (!EventStore::unschedule($stored)) {
                self::report($event);
                return;
            }
        }
    }

    /** List only argument tuples that need scheduling or stale occurrences removed. */
    private function repairs(array $snapshot, array $event): array
    {
        if ($event['kind'] === 'single' && ($event['args'] === null || $event['pending'] === null)) {
            return [];
        }
        $tuples = [];
        foreach (EventStore::occurrences($snapshot, $event['hook'], $event['args']) as $stored) {
            if ($event['kind'] === 'single') {
                return [];
            }
            $key = $stored['key'];
            $tuples[$key] = ($tuples[$key] ?? []) + ['args' => $stored['args'], 'missing' => true, 'stale' => []];
            if ($stored['schedule'] === ($event['schedule'] ?? false)) {
                $tuples[$key]['missing'] = false;
            } else {
                $tuples[$key]['stale'][] = $stored;
            }
        }
        if ($tuples === []) {
            return [['args' => $event['args'] ?? [], 'missing' => true, 'stale' => []]];
        }
        return array_filter($tuples, static fn (array $tuple): bool => $tuple['missing'] || $tuple['stale'] !== []);
    }

    private static function first(array $event, int $delay): int
    {
        $first = $event['first'] === null ? time() + $delay : ($event['first'])();
        if (!is_int($first) || $first < 1) {
            throw new PackageError('CRON_FIRST_INVALID', \esc_html($event['hook']), 'The first run time is invalid.',
                'Return a positive Unix timestamp from cron.events.first.');
        }
        return $first;
    }

    private static function report(array $event, ?Throwable $cause = null): void
    {
        $key = $event['hook'] . '.' . ($event['schedule'] ?? 'single');
        Diagnostic::write(new PackageError('CRON_NOT_SCHEDULED', $key, 'The declared schedule could not be restored.',
            'Check the registered interval and the WordPress cron option.', $cause));
    }
}
