<?php
/** Recover the oldest eligible work within one deadline after a proven stall. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Cron;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks\Locks;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class RecoveryPass
{
    private const PASS_SECONDS = 60;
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
            RecoveryEndpoint::dispatch($action);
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
            } else {
                $this->locks->hold($lock, $run, ['wait' => 0]);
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
        $record = \get_transient($this->config->cooldownName($event['hook']));
        $record = is_array($record) ? $record : [];
        $expiries = $record['expiries'] ?? [];
        $expiries = is_array($expiries) ? $expiries : [];
        // 404 previously stored the one no-argument expiry directly on this key.
        $until = $expiries[$event['key']] ?? ($event['args'] === [] ? ($record['until'] ?? null) : null);
        return is_int($until) && $until > time();
    }

    private function pause(array $event, string $code, ?Throwable $cause = null): void
    {
        $name = $this->config->cooldownName($event['hook']);
        $record = \get_transient($name);
        $record = is_array($record) ? $record : [];
        $now = time();
        $expiries = $record['expiries'] ?? [];
        $expiries = is_array($expiries) ? array_filter($expiries, static fn ($until): bool => is_int($until) && $until > $now) : [];
        if (is_int($record['until'] ?? null) && $record['until'] > $now) {
            $expiries[EventStore::argsKey([])] = $record['until'];
        }
        $expiries[$event['key']] = $now + self::COOLDOWN_SECONDS;
        \set_transient($name, ['version' => 1, 'expiries' => $expiries], self::COOLDOWN_SECONDS);
        $context = ['hook' => $event['hook']];
        if ($cause !== null) {
            $context += ['class' => get_class($cause), 'code' => $cause->getCode(), 'message' => $cause->getMessage()];
        }
        if (!$this->log->write('warning', $code, $context)->durable()) {
            Diagnostic::write(new PackageError($code, $event['hook'], 'The cron recovery occurrence was paused.',
                'Check the cron store or the event slice for details.', $cause));
        }
    }
}
