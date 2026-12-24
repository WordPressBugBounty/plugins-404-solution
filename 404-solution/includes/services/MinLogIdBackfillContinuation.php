<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Coordinates foreground, cron and post-response slices of one minimum-log pass.
 * SQL and cursor persistence stay with the migration component. The queued
 * no-args event remains queued until completion; on a site whose WP-Cron is
 * proved stalled, the shared recovery pass runs batches
 * until that continuation's deadline rather than stopping at the cron slice's
 * batch cap.
 */
final class ABJ404_Solution_MinLogIdBackfillContinuation {
    private const BUDGET_SECONDS = 1.0;
    private const MAX_BATCHES = 20;
    /** A batch that moved nothing waits this long; an immediate repeat would find the same thing. */
    private const STALLED_RETRY_SECONDS = 300;
    private ABJ404_Solution_SynchronizationUtils $sync;
    private ABJ404_Solution_Clock $clock;
    /** @var callable(?string=):array{complete:bool,progressed:bool} */
    private $batch;
    /** @var callable(int=):void Queue the continuation; no argument means as soon as possible. */
    private $schedule;
    /** @var string */
    private $lockKey;

    /**
     * @param array{table:string,sync:ABJ404_Solution_SynchronizationUtils,
     * clock:ABJ404_Solution_Clock,batch:callable(?string=):array{complete:bool,progressed:bool},
     * schedule:callable(int=):void} $dependencies
     */
    public function __construct(array $dependencies) {
        $this->sync = $dependencies['sync'];
        $this->clock = $dependencies['clock'];
        $this->batch = $dependencies['batch'];
        $this->schedule = $dependencies['schedule'];
        $this->lockKey = 'min_log_id_backfill:' . $dependencies['table'];
    }

    /** Upgrade-only: a 4.4.x admin view calls this after an update swapped the files. The next request recovers the queued event. */
    public function arm(): bool {
        return false;
    }

    /** Preserve the foreground upgrade's single-batch contract. */
    public function runForeground(?string $bundledLogsDdl = null): void {
        if (!$this->withLock(function () use ($bundledLogsDdl): void {
            $outcome = ($this->batch)($bundledLogsDdl);
            if (!$outcome['complete'] && !$outcome['progressed']) {
                ($this->schedule)(self::STALLED_RETRY_SECONDS);
            }
        })) {
            ($this->schedule)();
        }
    }

    /** Cron retains its bounded slice and cannot race a foreground/page worker. */
    public function runScheduled(): void {
        if (!$this->withLock(function (): void { $this->runScheduledLocked(); })) {
            ($this->schedule)();
        }
    }

    /**
     * Admin-view slice: batches until the deadline, at least one.
     *
     * Only the batch reads the pass state. Nothing is stored until a batch
     * succeeds, so a missing state is a pass still owed, and "complete" retires
     * the queued event.
     *
     * @return array{complete:bool,progressed:bool}
     */
    public function runUntil(float $deadline): array {
        $progressed = false;
        do {
            $outcome = ($this->batch)();
            if ($outcome['complete']) {
                return array('complete' => true, 'progressed' => true);
            }
            if (!$outcome['progressed']) {
                return array('complete' => false, 'progressed' => $progressed);
            }
            $progressed = true;
        } while ($this->clock->nowFloat() < $deadline);
        ($this->schedule)();
        return array('complete' => false, 'progressed' => true);
    }

    private function runScheduledLocked(): void {
        $startedAt = $this->clock->nowFloat();
        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            if ($batch > 0 && $this->clock->nowFloat() - $startedAt >= self::BUDGET_SECONDS) {
                break;
            }
            $outcome = ($this->batch)();
            if ($outcome['complete']) { return; }
            if (!$outcome['progressed']) {
                ($this->schedule)(self::STALLED_RETRY_SECONDS);
                return;
            }
        }
        ($this->schedule)();
    }

    /** @param callable():void $work */
    public function withLock(callable $work): bool {
        $sync = $this->sync;
        $lock = $sync->synchronizerAcquireLockTry($this->lockKey);
        if (empty($lock)) { return false; }
        try { $work(); }
        finally { $sync->synchronizerReleaseLock($lock, $this->lockKey); }
        return true;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_MinLogIdBackfillContinuation::class);
}
