<?php

if (!defined('ABSPATH')) { exit; }

/** Dispatches existing network setup jobs through one cron/admin maintenance lock. */
final class ABJ_404_Solution_NetworkMaintenanceContinuation {
    /** @var array<string,ABJ_404_Solution_QueuedCronEventAdminContinuation> */
    private array $continuations = [];

    /** Ordinary site administrators cannot authorize work on the rest of a network. */
    public function arm(): void {
        if (!is_multisite() || !is_super_admin() || !ABJ_404_Solution_RequestKind::isAdminPageRender()
            || !ABJ_404_Solution_PluginAdminAuthorization::currentUserCanAccessPluginAdmin()) { return; }
        foreach ($this->jobs() as $hook => $job) {
            if (isset($this->continuations[$hook])) { continue; }
            $consumer = new ABJ_404_Solution_QueuedCronEventAdminContinuation([
                'hook' => $hook, 'lockKey' => ABJ_404_Solution_LockOwnerStore::NETWORK_MAINTENANCE_KEY, 'label' => 'network maintenance',
                'sync' => ABJ_404_Solution_ServiceLocator::get('sync_utils'), 'clock' => ABJ_404_Solution_ServiceLocator::clock(),
                'cron' => ABJ_404_Solution_ServiceLocator::cronScheduler(), 'logger' => ABJ_404_Solution_ServiceLocator::get('logging'),
                'pending' => static fn(): bool => true,
                'slice' => fn(float $deadline): array => $this->runJob($job, $deadline),
                'describe' => $job['state'],
            ]);
            $this->continuations[$hook] = $consumer;
            $consumer->arm();
        }
    }

    /** Cron uses the same owner and job body as the stalled-cron consumer. */
    public function runScheduled(string $hook): void {
        $job = $this->jobs()[$hook] ?? null;
        if ($job === null) {
            $failure = new InvalidArgumentException('Unknown network maintenance hook: ' . $hook);
            throw $failure;
        }
        $sync = ABJ_404_Solution_ServiceLocator::get('sync_utils');
        $lock = $sync->synchronizerAcquireLockTry(ABJ_404_Solution_LockOwnerStore::NETWORK_MAINTENANCE_KEY);
        if (empty($lock)) {
            ABJ_404_Solution_ServiceLocator::cronScheduler()->scheduleSingleIfMissing($hook, 30);
            return;
        }
        try { $this->runJob($job, null); }
        finally { $sync->synchronizerReleaseLock($lock, ABJ_404_Solution_LockOwnerStore::NETWORK_MAINTENANCE_KEY); }
    }

    /**
     * One existing batch is bounded by sites; a deadline can shorten that batch.
     * @param array{state:callable():array<string,mixed>,work:callable(?float):void,initialize?:callable():void} $job
     * @return array{complete:bool,progressed:bool}
     */
    private function runJob(array $job, ?float $deadline): array {
        if (isset($job['initialize'])) { ($job['initialize'])(); }
        $before = ($job['state'])();
        if (empty($before['pending'])) { return ['complete' => true, 'progressed' => false]; }
        $blogId = get_current_blog_id();
        try { ($job['work'])($deadline); }
        finally {
            if (get_current_blog_id() !== $blogId) { restore_current_blog(); }
        }
        $after = ($job['state'])();
        return ['complete' => empty($after['pending']), 'progressed' => $before !== $after];
    }

    /** @return array<string,array{state:callable():array<string,mixed>,work:callable(?float):void,initialize?:callable():void}> */
    private function jobs(): array {
        $batch = static function (string $prefix): array {
            return ['pending' => (bool)ABJ_404_Solution_OptionShapeRead::networkScalar($prefix . '_in_progress', false),
                'processed' => ABJ_404_Solution_OptionShapeRead::networkArrayValue($prefix . '_processed_blogs', [])];
        };
        $initialize = static function (string $prefix): void {
            if (!ABJ_404_Solution_OptionShapeRead::networkScalar($prefix . '_in_progress', false)) {
                update_site_option($prefix . '_processed_blogs', []);
                update_site_option($prefix . '_in_progress', true);
            }
        };
        return [
            ABJ_404_Solution_CronScheduler::HOOK_NETWORK_ACTIVATION => [
                'state' => static function (): array {
                    $pending = ABJ_404_Solution_OptionShapeRead::networkArrayValue('abj404_pending_network_activation', []);
                    return ['pending' => !empty($pending), 'remaining' => $pending];
                },
                'work' => static function (?float $deadline): void {
                    ABJ_404_Solution_PluginLogicLifecycle::networkActivationCronHandler();
                },
            ],
            ABJ_404_Solution_CronScheduler::HOOK_NETWORK_ACTIVATION_BACKGROUND => [
                'initialize' => static fn() => $initialize('abj404_activation'),
                'state' => static fn(): array => $batch('abj404_activation'),
                'work' => static function (?float $deadline): void {
                    ABJ_404_Solution_ServiceLocator::get('database_upgrades')->components()->multiSiteUpgrade()->processMultisiteActivationBatch($deadline);
                },
            ],
            ABJ_404_Solution_CronScheduler::HOOK_NETWORK_UPGRADE_BACKGROUND => [
                'initialize' => static fn() => $initialize('abj404_upgrade'),
                'state' => static fn(): array => $batch('abj404_upgrade'),
                'work' => static function (?float $deadline): void {
                    ABJ_404_Solution_ServiceLocator::get('database_upgrades')->components()->multiSiteUpgrade()->processMultisiteUpgradeBatch($deadline);
                },
            ],
        ];
    }
}
