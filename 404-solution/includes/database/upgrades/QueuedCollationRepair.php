<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The consumers of the queued plugin-table collation repair
 * (abj404_repair_collations).
 *
 * The DAO and foreground upgrade schedule that event because the repair ALTERs
 * every drifted plugin table. Two consumers run the same step,
 * DatabaseUpgradeCollationDrift::correctCollations(), under the same lock:
 *
 *   - the WP-Cron listener, every drifted table in one tick;
 *   - on a site whose WP-Cron is proved stalled, ordinary authorized admin
 *     views through the shared cron recovery pass, each
 *     slice starting no table after its deadline.
 *
 * The event stays queued until every drifted table has converted. A slice
 * that converts nothing pauses recovery for that hook.
 */
final class ABJ404_Solution_QueuedCollationRepair {

    /** Serializes the cron tick and the admin-view slice. */
    public const LOCK_KEY = 'collation_repair';

    /** @var ABJ404_Solution_DatabaseUpgradeCollationDrift */
    private $drift;

    public function __construct(ABJ404_Solution_DatabaseUpgradeCollationDrift $drift) {
        $this->drift = $drift;
    }

    /** Upgrade-only: a 4.4.x admin view calls this after an update swapped the files. The next request recovers the queued event. */
    public function arm(): bool {
        return false;
    }

    /**
     * WP-Cron listener body. A tick that finds the lock held re-queues the
     * event rather than racing the holder's ALTER on the same table.
     */
    public function runScheduled(): void {
        $sync = ABJ404_Solution_ServiceLocator::get('sync_utils');
        $lock = $sync->synchronizerAcquireLockTry(self::LOCK_KEY);
        if ($lock === '') {
            self::enqueueCollationRepair();
            return;
        }
        try {
            $this->drift->correctCollations();
        } finally {
            $sync->synchronizerReleaseLock($lock, self::LOCK_KEY);
        }
    }

    /** Schedule the current site's existing collation repair event. */
    public static function enqueueCollationRepair(): void {
        $context = 'Could not queue collation repair: ';
        try {
            $scheduler = ABJ404_Solution_ServiceLocator::cronScheduler();
            if ($scheduler->scheduleSingleIfMissing(ABJ404_Solution_CronScheduler::HOOK_REPAIR_COLLATIONS, 1)) {
                return;
            }
            $detail = $scheduler->lastFailureDetail();
        } catch (Throwable $error) {
            ABJ404_Solution_ServiceLocator::get('logging')->warn($context . get_class($error) . ' code='
                . (string)$error->getCode() . ' message=' . $error->getMessage());
            return;
        }
        ABJ404_Solution_ServiceLocator::get('logging')->warn($context . $detail);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_QueuedCollationRepair::class);
}
