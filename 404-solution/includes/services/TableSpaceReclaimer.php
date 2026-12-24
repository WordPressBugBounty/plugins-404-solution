<?php

if (!defined('ABSPATH')) { exit; }

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Reclaims materially wasted allocation, at most once per table per day. */
final class ABJ404_Solution_TableSpaceReclaimer {
    private ABJ404_Solution_TableStorageRepository $storage;
    private ABJ404_Solution_Logging $logger;
    private ABJ404_Solution_Clock $clock;

    public function __construct(ABJ404_Solution_TableStorageRepository $storage,
        ABJ404_Solution_Logging $logger, ABJ404_Solution_Clock $clock) {
        $this->storage = $storage;
        $this->logger = $logger;
        $this->clock = $clock;
    }

    /**
     * Run under the existing maintenance_pass lock (also used by empty-trash).
     * Failed, interrupted and unsupported attempts retain their daily cooldown.
     * No optional maintenance failure may hold the remaining drain phases.
     * @param array{cap_bytes?:int,trimmed?:bool} $context Logs require fresh or retained deletion evidence.
     * @return array{complete:true}
     */
    public function run(string $table, array $context = []): array {
        $record = null;
        try {
            $previous = $this->storage::rebuilds(true)[$table] ?? null;
            // Purge can lower used-page statistics below the cap while free
            // extents still occupy the file. An unfinished prior rebuild is
            // deletion evidence even after the saved size plan is discarded.
            $retry = $previous !== null && in_array($previous['outcome'], ['started', 'failed', 'unchanged'], true);
            if ($table === 'logsv2' && empty($context['trimmed']) && !$retry) { return ['complete' => true]; }
            $metadata = $this->storage->metadata($table);
            if ($metadata === null) {
                $this->logger->warn('Table rebuild skipped for ' . $table . ': table is absent.');
                return ['complete' => true];
            }
            if (!$this->hasMaterialWaste($metadata, $context)) { return ['complete' => true]; }
            $now = $this->clock->now();
            if ($previous !== null && $now - $previous['attempted_at'] < 86400) { return ['complete' => true]; }
            // Record before any rebuild: a killed worker cannot repeat it.
            $record = ['attempted_at' => $now, 'outcome' => 'started'];
            $this->storage->saveRebuild($table, $record);
            $this->rebuild($table, $metadata, $record);
        } catch (Throwable $failure) {
            $this->logger->warn('Table rebuild skipped for ' . $table . ': ' . get_class($failure)
                . ' code=' . $failure->getCode() . ' message=' . $failure->getMessage());
            if ($record !== null) { $this->saveOutcome($table, ['attempted_at' => $record['attempted_at'], 'outcome' => 'failed']); }
        }
        return ['complete' => true];
    }

    /**
     * A capped table needs 25% or one InnoDB extent of excess to exclude
     * allocator noise (1 MiB on ordinary 16 KiB pages, larger on 32/64 KiB).
     * Uncapped siblings require at least 8 MB allocated and 25% (at least 1 MB)
     * of free extents: positive evidence of material reclaimable storage.
     * @param array{engine:string,allocated_bytes:int,free_bytes:int,extent_bytes:int} $metadata
     * @param array{cap_bytes?:int,trimmed?:bool} $context
     */
    private function hasMaterialWaste(array $metadata, array $context): bool {
        $total = $metadata['allocated_bytes'] + $metadata['free_bytes'];
        if (isset($context['cap_bytes'])) {
            $cap = $context['cap_bytes'];
            return $cap > 0 && $total > $cap + max($metadata['extent_bytes'], $cap * 0.25);
        }
        return $total >= 8 * 1024 * 1000
            && $metadata['free_bytes'] >= max(1024 * 1000, $total * 0.25);
    }

    /** @param array{engine:string,allocated_bytes:int,free_bytes:int,extent_bytes:int} $before
     * @param array{attempted_at:int,outcome:string} $record */
    private function rebuild(string $table, array $before, array $record): void {
        $space = $this->storage->tablespace($table, $before);
        if ($space !== 'single') {
            $record['outcome'] = 'unsupported';
            $this->logger->warn('Table rebuild skipped for ' . $table . ': storage=' . $space . ' cannot return private file space.');
        } else {
            $this->storage->optimize($table);
            $after = $this->storage->metadata($table);
            $shrunk = $after !== null && $after['allocated_bytes'] + $after['free_bytes']
                < $before['allocated_bytes'] + $before['free_bytes'];
            $record['outcome'] = $shrunk ? 'ok' : 'unchanged';
            if (!$shrunk) { $this->logger->warn('Table rebuild for ' . $table . ' completed but allocation did not decrease.'); }
        }
        $this->saveOutcome($table, $record);
    }

    /** @param array{attempted_at:int,outcome:string} $record Retain started if an outcome write fails. */
    private function saveOutcome(string $table, array $record): void {
        try {
            $this->storage->saveRebuild($table, $record);
        } catch (Throwable $failure) {
            $this->logger->warn('Table rebuild outcome checkpoint failed for ' . $table . ': '
                . get_class($failure) . ' code=' . $failure->getCode() . ' message=' . $failure->getMessage());
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_TableSpaceReclaimer::class);
}
