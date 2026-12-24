<?php

if (!defined('ABSPATH')) { exit; }

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Reads maintenance lifecycle evidence without constructing or running its workflow. */
final class ABJ404_Solution_MaintenanceStatusProbe {
    /** @return array<string,mixed> Versioned, scalar-only support/heartbeat evidence. */
    public function collect(): array {
        $pass = (new ABJ404_Solution_MaintenancePassRepository())->read();
        $cron = ABJ404_Solution_ServiceLocator::cronScheduler();
        $inspector = new ABJ404_Solution_ScheduledEventInspector();
        $cron->refreshStoredEventReads();
        $event = $inspector->nextEventWithArgs(ABJ404_Solution_CronScheduler::HOOK_CLEANUP);
        $due = $event['timestamp'] ?? null;
        $phase = $pass['phase'] ?? null;
        if (!is_string($phase) || preg_match('/^[a-z_]{1,64}$/D', $phase) !== 1) { $phase = null; }
        return [
            'version' => 1,
            'status' => $pass === null ? 'absent' : (($pass['version'] ?? null) !== 1 || $phase === null
                ? 'invalid' : ($phase === 'complete' ? 'complete' : 'active')),
            'last_completed_at' => ABJ404_Solution_ExactInteger::read($pass['last_completed_at'] ?? $pass['deleted_at'] ?? null, 0),
            'phase' => $phase,
            'runs' => ABJ404_Solution_ExactInteger::read($pass['runs'] ?? null, 0),
            'deadline' => ABJ404_Solution_ExactInteger::read($pass['deadline'] ?? null, 0),
            'next_due_at' => $due,
            'overdue_seconds' => $due === null ? null : max(0, $cron->now() - $due),
            'table_rebuilds' => ABJ404_Solution_TableStorageRepository::rebuilds(),
        ];
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_MaintenanceStatusProbe::class);
}
