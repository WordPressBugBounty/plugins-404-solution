<?php
/** Recover the oldest eligible work within one deadline after a proven stall. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\DeclaredName;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class RecoveryPass
{
    private const PASS_SECONDS = 60;
    // Outlasts the pass lease by five seconds, so a worker that boots faster than the last one still finds the pass free.
    private const LOOPBACK_SECONDS = self::PASS_SECONDS + 5;
    private const BUDGET_SECONDS = 5.0;
    private const COOLDOWN_SECONDS = 3600;

    private CronSection $config;
    private StallProof $proof;
    private Locks $locks;
    private Log $log;

    public function __construct(CronSection $config, StallProof $proof, Locks $locks, Log $log)
    {
        $this->config = $config;
        $this->proof = $proof;
        $this->locks = $locks;
        $this->log = $log;
    }

    /** Run one admitted pass or hand off a public request when the host cannot detach. */
    public function run(array $declarations, string $kind, string $action): void
    {
        $snapshot = EventStore::snapshot();
        $now = time();
        $due = self::due($declarations, $snapshot, $kind, $now);
        if ($due === [] || !$this->proof->proven($snapshot, $now)) {
            return;
        }
        $eligible = array_filter($due, fn (array $item): bool => !$this->coolingDown($item['event']));
        if ($eligible === []) {
            return;
        }
        // The signed worker is the process that takes the lease when a front request cannot detach.
        if ($kind === 'front' && AfterResponse::detach() === 'none') {
            $this->handOff($action);
            return;
        }
        if ($this->locks->lease($this->config->leasePass, self::PASS_SECONDS) === null) {
            return;
        }
        if ($kind !== 'front') {
            AfterResponse::detach();
        }
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        foreach ($eligible as $item) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $this->runCandidate($item['event'], $item['declaration'], $deadline);
        }
    }

    /**
     * Send one loopback per window, claimed before it goes, as WordPress's `spawn_cron` claims `doing_cron`.
     *
     * The sender waits on its loopback for up to a second, and events can stay due for a long time: a slice with more to
     * do, or a loopback that never reaches the site. Unclaimed, every visitor in that time would send and wait.
     */
    private function handOff(string $action): void
    {
        if ($this->locks->lease(CronSection::LEASE_LOOPBACK, self::LOOPBACK_SECONDS) === null) {
            return;
        }
        // This request cannot finish its response, so push out what it holds before it waits.
        \flush();
        RecoveryEndpoint::dispatch($action);
    }

    private static function due(array $declarations, array $snapshot, string $kind, int $now): array
    {
        $due = [];
        foreach ($declarations as $declaration) {
            if ($declaration['slice'] === null || ($kind !== 'admin' && $declaration['on'] !== 'any')) {
                continue;
            }
            foreach (EventStore::occurrences($snapshot, $declaration['hook'], $declaration['args']) as $event) {
                $key = $event['timestamp'] . ':' . $event['hook'] . ':' . $event['key'];
                if ($event['timestamp'] <= $now && !isset($due[$key])) {
                    $due[$key] = ['event' => $event, 'declaration' => $declaration];
                }
            }
        }
        usort($due, static fn (array $left, array $right): int => $left['event']['timestamp'] <=> $right['event']['timestamp']);
        return $due;
    }

    private function runCandidate(array $event, array $declaration, float $deadline): void
    {
        try {
            $run = fn () => $this->runLocked($event, $declaration, $deadline);
            $lock = $declaration['lock'];
            if ($lock === null) {
                $run();
            } elseif (is_string($lock)) {
                $this->locks->hold($lock, $run, ['wait' => 0]);
            } else {
                $lock($run);
            }
        } catch (Throwable $cause) {
            $this->pause($event, 'CRON_SLICE_FAILED', $cause);
        }
    }

    private function runLocked(array $admitted, array $declaration, float $deadline): void
    {
        $event = EventStore::exact($admitted);
        if ($event === null || $event['schedule'] !== $admitted['schedule'] || $this->coolingDown($event) || microtime(true) >= $deadline) {
            return;
        }
        if ($declaration['pending'] !== null && !($declaration['pending'])()) {
            $this->consume($event);
            return;
        }
        if (microtime(true) >= $deadline || ($declaration['consume'] === 'before' && !$this->consume($event))) {
            return;
        }
        $result = ($declaration['slice'])($deadline, $event['args']);
        if (!is_bool($result['complete'] ?? null) || !is_bool($result['progressed'] ?? null)) {
            throw new PackageError('CRON_SLICE_RESULT_INVALID', \esc_html($event['hook']), 'The slice result is invalid.',
                'Return booleans for complete and progressed.');
        }
        if ($declaration['consume'] === 'onComplete' && $result['complete'] && !$this->consume($event)) {
            return;
        }
        if (!$result['progressed']) {
            $this->pause($event, 'CRON_NO_PROGRESS');
        }
    }

    private function consume(array $event): bool
    {
        if (EventStore::consume($event, time())) {
            return true;
        }
        $this->pause($event, 'CRON_CONSUME_FAILED');
        return false;
    }

    private function coolingDown(array $event): bool
    {
        return isset($this->cooldowns()[$event['hook']][$event['key']]);
    }

    /** The unexpired cooldowns in the one declared transient, as expiry times by hook and argument tuple. */
    private function cooldowns(): array
    {
        $record = \get_transient($this->config->cooldownTransient);
        $expiries = is_array($record) && is_array($record['expiries'] ?? null) ? $record['expiries'] : [];
        $now = time();
        $live = [];
        foreach ($expiries as $hook => $tuples) {
            foreach (is_array($tuples) ? $tuples : [] as $key => $until) {
                if (is_int($until) && $until > $now) {
                    $live[$hook][$key] = $until;
                }
            }
        }
        return $live;
    }

    private function pause(array $event, string $code, ?Throwable $cause = null): void
    {
        $expiries = $this->cooldowns();
        $expiries[$event['hook']][$event['key']] = time() + self::COOLDOWN_SECONDS;
        $record = ['version' => 1, 'expiries' => $expiries];
        ($this->config->writeCooldown)($record, self::COOLDOWN_SECONDS);
        DeclaredName::stored(\get_transient($this->config->cooldownTransient), $record, 'cron.writeCooldown');
        $context = ['hook' => $event['hook']];
        if ($cause !== null) {
            $context += [
                'class' => get_class($cause), 'code' => $cause->getCode(),
                'message' => htmlspecialchars_decode($cause->getMessage(), ENT_QUOTES | ENT_HTML401),
            ];
        }
        if (!$this->log->write('warning', $code, $context)->durable()) {
            Diagnostic::write(new PackageError($code, $event['hook'], 'The cron recovery occurrence was paused.',
                'Check the cron store or the event slice for details.', $cause));
        }
    }
}
