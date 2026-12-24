<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../repositories/LegacySuggestionPageRecovery.php';
require_once __DIR__ . '/../repositories/SiteResourceLock.php';
require_once __DIR__ . '/../repositories/SettingsOptionWriter.php';

/**
 * Owns the plugin version upgrade orchestration: detect a version mismatch,
 * acquire the upgrade synchronizer lock, invalidate opcache for files whose
 * APIs may have changed across versions, run DDL upgrades, run versioned
 * data migrations, stamp DB_VERSION, and refresh the permalink cache.
 *
 * Extracted from PluginLogic so the upgrade pipeline can be exercised and
 * reasoned about as a single service rather than tangled into the
 * options/redirect orchestration class. Composed (not inherited).
 */
class ABJ404_Solution_PluginLogicVersionUpgrader {

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var object */
    private $dbCore;

    /** @var string Log-context id for correlating upgrade messages. */
    private $uniqID;

    /** @var self|null */
    private static $instance = null;
    /**
     * Test seam: install or clear the cached singleton instance without
     * private-field reflection. Pass null to reset between tests; pass a
     * configured instance (or double) to install it (M105 singleton-reset seam).
     *
     * @param self|null $instance
     * @return void
     */
    public static function setInstance($instance) {
        self::$instance = $instance;
    }


    /**
     * @param ABJ404_Solution_Functions $f
     * @param ABJ404_Solution_Logging $logger
     * @param object $dbCore
     */
    public function __construct(
        ABJ404_Solution_Functions $f,
        ABJ404_Solution_Logging $logger,
        object $dbCore
    ) {
        $this->f = $f;
        $this->logger = $logger;
        $this->dbCore = $dbCore;
        $this->uniqID = uniqid('', true);
    }

    /** @return self */
    public static function getInstance(): self {
        if (self::$instance !== null) {
            return self::$instance;
        }
        if (class_exists('ABJ404_Solution_ServiceLocator')) {
            $dao = ABJ404_Solution_ServiceLocator::get('data_access');
            self::$instance = new self(
                self::functions(),
                self::logging(),
                self::dbCoreFromService($dao)
            );
            return self::$instance;
        }
        throw new \RuntimeException(
            'PluginLogicVersionUpgrader::getInstance() requires the service container helper '
            . 'ABJ404_Solution_ServiceLocator::get() to be loaded.'
        );
    }

    /**
     * Synchronized entry point: acquire the lock, run the upgrade action, then
     * refresh the permalink cache.
     *
     * Deliberately does NOT touch opcache. Stale post-upgrade bytecode has to
     * be flushed before the autoloader links anything, which is strictly
     * earlier than this method can ever run -- by the time the booted plugin
     * calls it, a mismatched parent/subclass pair has already fataled. That
     * flush now lives in includes/root-boot/OpcacheUpgradeGuard.php, invoked
     * from 404-solution.php ahead of spl_autoload_register().
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function upgradeIfNeeded(array $options) {
        $syncUtils = self::syncUtils();

        $synchronizedKeyFromUser = 'update_db_version';
        $uniqueID = $syncUtils->synchronizerAcquireLockTry($synchronizedKeyFromUser);

        if ($uniqueID == '' || $uniqueID == null) {
            $this->logger->debugMessage('Avoiding infinite loop on database update.');
            return $options;
        }

        $returnValue = $options;

        try {
            ABJ404_Solution_LegacyFileLocations::migrate(ABJ404_Solution_ServiceLocator::clock()->nowFloat() + 2);
            $returnValue = $this->runUpgradeAction($options);
        } catch (Throwable $e) {
            $this->logger->errorMessage('Error updating to new version. ', $e instanceof \Exception ? $e : null);
            throw $e;
        } finally {
            $syncUtils->synchronizerReleaseLock($uniqueID, $synchronizedKeyFromUser);
        }

        // The shared recurring writer takes its own named lock. Schedule only
        // after leaving the initialization lock on engines that hold one name.
        ABJ404_Solution_PluginLogicLifecycle::doRegisterCrons();
        $permalinkCache = self::permalinkCache();
        $permalinkCache->updatePermalinkCache(1);

        return $returnValue;
    }

    /**
     * The unsynchronized upgrade body: schema creation, cron re-registration,
     * versioned migrations, DB_VERSION stamp. Public so integration tests can
     * exercise migration branches without taking the synchronizer lock.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function runUpgradeAction(array $options) {
        return ABJ404_Solution_SiteResourceLockHold::run(new ABJ404_Solution_SiteResourceLock('initialization'), function (ABJ404_Solution_SiteResourceLock $initializationLock) use ($options): array {
            $options = array_merge(ABJ404_Solution_PluginLogicDefaults::defaults(), $options);
            $freshSnapshot = ABJ404_Solution_SettingsOptionWriter::readSnapshot();
            $freshOptions = $this->decodeFreshSettings($freshSnapshot);
            if ($freshOptions === null) {
                $this->logger->warn('Database upgrade deferred because the settings row was not readable after lock acquisition.');
                return $options;
            }
            // The row read inside the lock is authoritative; migrations run on its
            // normalized view, as on a healthy site (the checked writer throws on a raw invalid row).
            $options = ABJ404_Solution_StoredSettingsReconciler::servedForm($freshOptions);

        $currentDBVersion = self::currentDbVersionFromOptions($options);
        $this->logger->infoMessage($this->uniqID . ': Updating database version from ' .
            $currentDBVersion . ' to ' . ABJ404_VERSION . ' (begin).');

        ABJ404_Solution_FileSystemService::deleteDirectoryRecursively(ABJ404_PATH . 'temp/');
        $this->createDatabaseTables();
        $this->refreshUpgradeCrons();

        if (version_compare($currentDBVersion, '1.8.0') < 0) {
            // Refuse to run from cron. Migration is operator-driven (admin upgrade path).
            if (!function_exists('wp_doing_cron') || !wp_doing_cron()) {
                (new ABJ404_Solution_LegacyLogsTableMigration($this->dbCore, $this->logger))->migrate();
            }
        }
        (new ABJ404_Solution_SettingsVersionMigrations($this->f, $this->logger))->apply($options, $currentDBVersion);
        ABJ404_Solution_LegacyEnvelopeAdoption::resume();
        ABJ404_Solution_EmailDigestSendClaim::migrateAcceptedOption();
        $this->repairEscapedExternalDestinations($currentDBVersion);
        $this->removeOrphanedRedirectConditions($currentDBVersion);

        $options = $this->stampDbVersion($options);
        $this->logger->infoMessage($this->uniqID . ': Updating database version to ' .
            ABJ404_VERSION . ' (end).');

            return $options;
        }, function () use ($options): array {
            $this->logger->warn('Database upgrade deferred because the initialization lock was unavailable.');
            return $options;
        });
    }

    /**
     * Stamp DB_VERSION on the options array and persist it. Called both as the
     * tail of runUpgradeAction() and directly from activation paths
     * (PluginLogicLifecycle::activateSingleSite, DatabaseUpgradeMultiSite) so
     * a freshly-activated site records the running version without going
     * through the full upgrade action.
     *
     * The returned array is what the stamp could confirm, which is the stored
     * row as it stands when the stamp write is refused or deferred. It is not
     * resolved settings: PluginLogicOptionsResolver normalizes it before
     * caching, and no other caller uses it.
     *
     * @param array<string, mixed>|null $options
     * @return array<string, mixed>
     */
    public function stampDbVersion($options = null): array {
        return ABJ404_Solution_SiteResourceLockHold::run(new ABJ404_Solution_SiteResourceLock('initialization'), function (ABJ404_Solution_SiteResourceLock $initializationLock) use ($options): array {
            $repository = ABJ404_Solution_ServiceLocator::get('options_repository');
            $snapshot = ABJ404_Solution_SettingsOptionWriter::readSnapshot();
            $fresh = $this->decodeFreshSettings($snapshot);
            if ($fresh === null) {
                $this->logger->warn('Database version stamp deferred because the settings row was not readable.');
                return is_array($options) ? $options : array();
            }
            $currentOptions = $fresh;

            // A request that booted on 4.4.x holds that release's continuation class, which cannot move a child
            // site's wakes: such a site keeps its old stamp so the next request moves them. Delete with 4.4.x support.
            $wakesMoved = method_exists(ABJ404_Solution_NetworkMaintenanceContinuation::class, 'transferChildWakes') // @phpstan-ignore function.alreadyNarrowedType (the released class can be in memory)
                ? ABJ404_Solution_NetworkMaintenanceContinuation::transferChildWakes()
                : !is_multisite() || is_main_site();
            if (!$wakesMoved) {
                $this->logger->warn('Database version stamp deferred because a network wake could not be moved to the main site.');
                return $currentOptions;
            }

            // Recovery reads the current saved destination itself after this
            // lock. The caller's options array is never destination authority.
            (new ABJ404_Solution_LegacySuggestionPageRecovery())->recoverLegacyPages(0);

            $afterRecovery = ABJ404_Solution_SettingsOptionWriter::readSnapshot();
            $after = $this->decodeFreshSettings($afterRecovery);
            if ($after === null) {
                $this->logger->warn('Database version stamp deferred because recovery left settings unreadable.');
                return $currentOptions;
            }
            $options = ABJ404_Solution_SettingsVersionStamp::stamp(ABJ404_Solution_StoredSettingsReconciler::servedForm($after));

            if (!is_callable(array($repository, 'updateOptionsChecked'))
                || !is_callable(array($repository, 'getRawSettingsSnapshot'))) {
                $this->logger->warn('Database version stamp deferred because the checked storage writer is unavailable.');
                return $currentOptions;
            }
            // Bind the data and its compare authority to the same exact raw
            // read. A second snapshot here could belong to a re-entrant save
            // and let this stale stamp overwrite that newer destination.
            if ($repository->updateOptionsChecked($options, $afterRecovery, $initializationLock) !== true) {
                $reason = is_callable(array($repository, 'lastRefusalReason'))
                    ? (string)call_user_func(array($repository, 'lastRefusalReason')) : '';
                $this->logger->warn('Database version stamp refused by the checked settings writer ('
                    . ($reason !== '' ? $reason : 'reason not reported') . ').');
                return $currentOptions;
            }
            $installedTime = ABJ404_Solution_ExactInteger::read(
                ABJ404_Solution_OptionShapeRead::scalar('abj404_installed_time', null),
                1
            );
            if ($installedTime === null) {
                update_option('abj404_installed_time', ABJ404_Solution_ServiceLocator::clock()->now());
            }
            ABJ404_Solution_SchemaHighWaterMark::raiseTo(ABJ404_VERSION);
            return $options;
        }, function () use ($options): array {
            $this->logger->warn('Database version stamp deferred because the initialization lock was unavailable.');
            return is_array($options) ? $options : array();
        });
    }

    /**
     * @param array{status:string,value:string} $snapshot
     * @return array<string,mixed>|null
     */
    private function decodeFreshSettings(array $snapshot): ?array {
        if ($snapshot['status'] !== 'found') {
            return null;
        }
        $decoded = @unserialize($snapshot['value'], array('allowed_classes' => false));
        if (!is_array($decoded)) {
            return null;
        }
        $stringKeyed = array();
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                return null;
            }
            $stringKeyed[$key] = $value;
        }
        return $stringKeyed;
    }

    /** @param array<string, mixed> $options */
    private static function currentDbVersionFromOptions(array $options): string {
        if (array_key_exists('DB_VERSION', $options) && is_string($options['DB_VERSION'])) {
            return $options['DB_VERSION'];
        }
        return '(unknown)';
    }

    /** @return void */
    private function createDatabaseTables(): void {
        $upgradesEtc = ABJ404_Solution_ServiceLocator::get('database_upgrades');
        if (!is_object($upgradesEtc)
            || !$this->databaseUpgradeServiceCanInvoke($upgradesEtc, 'runSelfHealPrologue')
            || !$this->databaseUpgradeServiceCanInvoke($upgradesEtc, 'createDatabaseTables')) {
            $this->logger->warn('Service "database_upgrades" does not expose upgrade methods.');
        }
        if (!is_object($upgradesEtc)
            || !$this->databaseUpgradeServiceCanInvoke($upgradesEtc, 'runSelfHealPrologue')
            || !$this->databaseUpgradeServiceCanInvoke($upgradesEtc, 'createDatabaseTables')) {
            throw new \RuntimeException('Service "database_upgrades" does not expose upgrade methods.');
        }
        $upgradesEtc->components()->selfHealUpgrade()->runSelfHealPrologue();
        $upgradesEtc->components()->bootstrapUpgrade()->createDatabaseTables(true);
    }

    /** @return void */
    private function refreshUpgradeCrons(): void {
        // Deactivation clears every hook. An upgrade must retain queued
        // background work, including overdue events and cursor arguments.
        ABJ404_Solution_ServiceLocator::cronScheduler()->clearRegisteredHooks(array(
            ABJ404_Solution_CronScheduler::HOOK_DUPLICATE_LEGACY,
            ABJ404_Solution_CronScheduler::HOOK_REMOVE_DUPLICATES_LEGACY,
            ABJ404_Solution_CronScheduler::HOOK_DELETE_OLD_REDIRECTS_LEGACY,
            ABJ404_Solution_CronScheduler::HOOK_REBUILD_VIEW_DONE_LEGACY,
        ));
    }

    /**
     * @param mixed $service
     */
    private function databaseUpgradeServiceCanInvoke($service, string $method): bool {
        return is_object($service)
            && (method_exists($service, $method) || method_exists($service, '__call'));
    }

    /**
     * Report 753: before 4.4.1 the Add/Edit Redirect forms stored an external
     * destination HTML-escaped ("&" as "&#038;"), which broke every query
     * parameter after the first. Decode the rows that older versions wrote. A
     * fresh install has none, and the fixed save path no longer writes any, so
     * the step runs on the upgrade that crosses 4.4.1, and again on a later
     * upgrade only if a failing database stopped it before it finished. A
     * destination typed on 4.4.1 or later is never rewritten otherwise.
     *
     * @return void
     */
    private function repairEscapedExternalDestinations(string $currentDBVersion): void {
        if ($currentDBVersion === '0.0.0') {
            return;
        }
        if (version_compare($currentDBVersion, '4.4.1') >= 0
                && !ABJ404_Solution_DatabaseUpgradePluginUpdate::escapedExternalDestinationRepairPending()) {
            return;
        }
        ABJ404_Solution_ServiceLocator::get('database_upgrades')->components()->pluginUpdateUpgrade()->decodeEscapedExternalDestinations();
    }

    /**
     * Before 4.4.3 only some of the code paths that delete redirects removed their conditions (user role, referrer
     * and the like), so rows can be left for redirects that no longer exist. Left alone, a redirect later created
     * with a reused id would inherit a stranger's conditions. Every delete path now sweeps after itself
     * (RedirectConditionsRepository::deleteOrphanedConditions), so this runs once, on the upgrade that crosses 4.4.3,
     * to clear what older versions left. The sweep logs a failure itself and its cost is bounded by the conditions
     * table; a failed run is retried by the next delete's sweep. A fresh install has nothing to clear.
     *
     * The upgrade can run inside the request that replaced the plugin files, and that request can hold 4.4.2's
     * repository in its service container, which has no sweep. It then skips the sweep: the request stamps the released
     * version it booted with, so the next request upgrades again with the current repository, and the sweep removes
     * every orphan whatever run it comes from. Delete with 4.4.2 update support.
     *
     * @return void
     */
    private function removeOrphanedRedirectConditions(string $currentDBVersion): void {
        if ($currentDBVersion === '0.0.0' || version_compare($currentDBVersion, '4.4.3') >= 0) {
            return;
        }
        $repository = self::service('redirects_repository', ABJ404_Solution_RedirectsRepository::class);
        // KD-567: the container's repository can be the released one, a class the request declared before the swap.
        if (!method_exists($repository, 'deleteOrphanedConditions')) {
            return;
        }
        $repository->deleteOrphanedConditions();
    }

    /** @return ABJ404_Solution_Functions */
    private static function functions(): ABJ404_Solution_Functions {
        return self::service('functions', ABJ404_Solution_Functions::class);
    }

    /** @return ABJ404_Solution_Logging */
    private static function logging(): ABJ404_Solution_Logging {
        return self::service('logging', ABJ404_Solution_Logging::class);
    }

    /** @return ABJ404_Solution_SynchronizationUtils */
    private static function syncUtils(): ABJ404_Solution_SynchronizationUtils {
        return self::service('sync_utils', ABJ404_Solution_SynchronizationUtils::class);
    }

    /** @return ABJ404_Solution_PermalinkCache */
    private static function permalinkCache(): ABJ404_Solution_PermalinkCache {
        return self::service('permalink_cache', ABJ404_Solution_PermalinkCache::class);
    }

    /**
     * @template T of object
     * @param string $name
     * @param class-string<T> $className
     * @return T
     */
    private static function service(string $name, string $className) {
        $service = ABJ404_Solution_ServiceLocator::get($name);
        if (!$service instanceof $className) {
            $failure = new \RuntimeException('Service "' . $name . '" is not a ' . $className . ' instance.');
            throw $failure;
        }
        return $service;
    }

    /**
     * @param mixed $dao
     * @return object
     */
    private static function dbCoreFromService($dao): object {
        $dbCore = is_object($dao) && method_exists($dao, 'getDbCore') ? $dao->getDbCore() : $dao;
        if (!is_object($dbCore)) {
            throw new \RuntimeException('PluginLogicVersionUpgrader requires a database service object.');
        }
        return $dbCore;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PluginLogicVersionUpgrader::class);
}
