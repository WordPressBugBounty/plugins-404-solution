<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The platform services an n-gram rebuild tick runs against.
 *
 * A rebuild tick needs three things from outside its own subsystem: somewhere
 * to run queries, somewhere to log, and something that can put the next tick on
 * the schedule. They travel together because they are all "the platform", not
 * because grouping them made a parameter list shorter: every class in the
 * rebuild chain that needs one needs all three, and each was separately
 * re-deriving the same cron-scheduler default.
 *
 * That default lives here now. Callers used to write
 * `$x instanceof ABJ404_Solution_CronScheduler ? $x : null` on the way in and
 * the receiving constructor wrote the mirror-image check on the way out, so the
 * same decision was spelled twice per call site and could drift. Passing a null
 * scheduler here means "use the shipped one"; tests pass their own.
 *
 * @see ABJ404_Solution_NGramCacheRebuildBatchRunner
 * @see ABJ404_Solution_NGramRescheduleFailureReport
 */
class ABJ404_Solution_NGramRebuildRuntime {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_CronScheduler */
    private $cronScheduler;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_CronScheduler|null $cronScheduler Null resolves to
     *        the shipped scheduler; tests pass one to pin scheduling.
     */
    public function __construct(
        ABJ404_Solution_DatabaseCore $dbCore,
        ABJ404_Solution_Logging $logger,
        ?ABJ404_Solution_CronScheduler $cronScheduler = null
    ) {
        $this->dbCore = $dbCore;
        $this->logger = $logger;
        $this->cronScheduler = $cronScheduler instanceof ABJ404_Solution_CronScheduler
            ? $cronScheduler
            : ABJ404_Solution_ServiceLocator::cronScheduler();
    }

    /**
     * Accessors rather than public fields, and non-nullable rather than
     * nullable: the constructor resolves every one of these, so a consumer
     * never has to ask whether it got a real collaborator. The older bundles in
     * this codebase expose nullable public fields and make each consumer repeat
     * a `?? ABJ404_Solution_ServiceLocator::get(...)` fallback, which is the duplication this exists to
     * remove.
     *
     * @return ABJ404_Solution_DatabaseCore
     */
    public function dbCore(): ABJ404_Solution_DatabaseCore {
        return $this->dbCore;
    }

    /** @return ABJ404_Solution_Logging */
    public function logger(): ABJ404_Solution_Logging {
        return $this->logger;
    }

    /** @return ABJ404_Solution_CronScheduler */
    public function cronScheduler(): ABJ404_Solution_CronScheduler {
        return $this->cronScheduler;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramRebuildRuntime::class);
}
