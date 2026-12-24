<?php

if (!defined('ABSPATH')) { exit; }

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Dispatches existing network setup jobs through one cron/admin maintenance lock. */
final class ABJ404_Solution_NetworkMaintenanceContinuation {
    /** @return list<string> */
    public static function hooks(): array {
        return array_keys(self::jobs());
    }

    /** A missing wake can be recreated when network state still records work. */
    public static function hasPending(string $hook): bool {
        $state = (self::jobs()[$hook]['state'])();
        return !empty($state['pending']);
    }

    /** Upgrade-only: a 4.4.x admin view calls this after an update swapped the files. The next request recovers the queued event. */
    public function arm(): void {
    }

    /** Run under the network lease supplied by the shared cron declaration.
     * @return array{complete:bool,progressed:bool}
     */
    public static function recover(string $hook, float $deadline): array {
        return self::runJob(self::jobs()[$hook], $deadline);
    }

    /** Preserve old child-site wakes before stamping that site as upgraded. */
    public static function transferChildWakes(): bool {
        if (!is_multisite() || is_main_site()) {
            return true;
        }
        $cron = ABJ404_Solution_ServiceLocator::cronScheduler();
        $cron->refreshStoredEventReads();
        foreach (self::hooks() as $hook) {
            $timestamp = $cron->nextScheduled($hook);
            if ($timestamp === false) {
                continue;
            }
            $verified = ABJ404_Solution_NetworkLockScope::run(ABJ404_Solution_NetworkLockScope::NETWORK_MAINTENANCE_KEY,
                static function () use ($cron, $hook, $timestamp): bool {
                    $cron->refreshStoredEventReads();
                    if ($cron->nextScheduled($hook) === false) {
                        $cron->scheduleSingleAt($hook, $timestamp);
                        $cron->refreshStoredEventReads();
                    }
                    return $cron->nextScheduled($hook) !== false;
                }, false);
            if (!$verified) {
                return false;
            }
            $cron->unscheduleAllOccurrences($hook);
            $cron->refreshStoredEventReads();
            if ($cron->nextScheduled($hook) !== false) {
                return false;
            }
        }
        return true;
    }

    /** Cron uses the same owner and job body as the stalled-cron consumer. */
    public function runScheduled(string $hook): void {
        $job = self::jobs()[$hook] ?? null;
        if ($job === null) {
            $failure = new InvalidArgumentException('Unknown network maintenance hook: ' . $hook);
            throw $failure;
        }
        $sync = ABJ404_Solution_ServiceLocator::get('sync_utils');
        // 4.4.x update window: the released lock and cron classes in memory have neither the lease
        // call nor the guarded wake. The event is consumed, so queue it again for a current request.
        $cron = ABJ404_Solution_ServiceLocator::cronScheduler();
        if (!method_exists($sync, 'withLease') || !method_exists($cron, 'scheduleNetworkMaintenanceWake')) { // @phpstan-ignore function.alreadyNarrowedType (the released class lacks it)
            $cron->scheduleSingleIfMissing($hook, 30);
            return;
        }
        $ran = $sync->withLease(ABJ404_Solution_NetworkLockScope::NETWORK_MAINTENANCE_KEY,
            static function () use ($job): void { self::runJob($job, null); });
        if (!$ran) {
            $cron->scheduleNetworkMaintenanceWake($hook, 30);
        }
    }

    /**
     * One existing batch is bounded by sites; a deadline can shorten that batch.
     * @param array{state:callable():array<string,mixed>,work:callable(?float):void,initialize?:callable():void} $job
     * @return array{complete:bool,progressed:bool}
     */
    private static function runJob(array $job, ?float $deadline): array {
        if (isset($job['initialize'])) { ($job['initialize'])(); }
        $before = ($job['state'])();
        if (empty($before['pending'])) { return ['complete' => true, 'progressed' => true]; }
        $blogId = get_current_blog_id();
        try { ($job['work'])($deadline); }
        finally {
            if (get_current_blog_id() !== $blogId) { restore_current_blog(); }
        }
        $after = ($job['state'])();
        return ['complete' => empty($after['pending']), 'progressed' => $before !== $after];
    }

    /** @return array<string,array{state:callable():array<string,mixed>,work:callable(?float):void,initialize?:callable():void}> */
    private static function jobs(): array {
        $batch = static function (string $prefix): array {
            return ['pending' => (bool)ABJ404_Solution_OptionShapeRead::networkScalar($prefix . '_in_progress', false),
                'processed' => ABJ404_Solution_OptionShapeRead::networkArrayValue($prefix . '_processed_blogs', [])];
        };
        $initialize = static function (string $prefix): void {
            if (!ABJ404_Solution_OptionShapeRead::networkScalar($prefix . '_in_progress', false)) {
                if ($prefix === 'abj404_activation') {
                    update_site_option('abj404_activation_processed_blogs', []);
                    update_site_option('abj404_activation_in_progress', true);
                } else {
                    update_site_option('abj404_upgrade_processed_blogs', []);
                    update_site_option('abj404_upgrade_in_progress', true);
                }
            }
        };
        return [
            ABJ404_Solution_CronScheduler::HOOK_NETWORK_ACTIVATION => [
                'state' => static function (): array {
                    $pending = ABJ404_Solution_OptionShapeRead::networkArrayValue('abj404_pending_network_activation', []);
                    return ['pending' => !empty($pending), 'remaining' => $pending];
                },
                'work' => static function (?float $deadline): void {
                    ABJ404_Solution_PluginLogicLifecycle::networkActivationCronHandler();
                },
            ],
            ABJ404_Solution_CronScheduler::HOOK_NETWORK_ACTIVATION_BACKGROUND => [
                'initialize' => static fn() => $initialize('abj404_activation'),
                'state' => static fn(): array => $batch('abj404_activation'),
                'work' => static function (?float $deadline): void {
                    ABJ404_Solution_ServiceLocator::get('database_upgrades')->components()->multiSiteUpgrade()->processMultisiteActivationBatch($deadline);
                },
            ],
            ABJ404_Solution_CronScheduler::HOOK_NETWORK_UPGRADE_BACKGROUND => [
                'initialize' => static fn() => $initialize('abj404_upgrade'),
                'state' => static fn(): array => $batch('abj404_upgrade'),
                'work' => static function (?float $deadline): void {
                    ABJ404_Solution_ServiceLocator::get('database_upgrades')->components()->multiSiteUpgrade()->processMultisiteUpgradeBatch($deadline);
                },
            ],
        ];
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NetworkMaintenanceContinuation::class);
}
