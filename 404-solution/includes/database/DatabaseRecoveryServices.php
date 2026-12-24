<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/DatabaseErrorClassifier.php';
require_once __DIR__ . '/DatabaseRepairPolicy.php';
require_once __DIR__ . '/DatabaseNoticeRecoveryPolicy.php';
require_once __DIR__ . '/DatabaseSqlErrorReporter.php';
require_once __DIR__ . '/DatabaseCollationHelper.php';
require_once __DIR__ . '/DatabaseTableRepairer.php';

/**
 * Sub-composition-root for the cohesive "recover and repair from DB failures"
 * cluster: classify a query error, decide whether to repair, run the repair,
 * recover from collation mismatches, and report SQL errors to the debug log.
 *
 * Owns five collaborators that previously lived as separate fields on
 * DatabaseCore. They are grouped here because they share one cohesive
 * concern (what to do when a query fails) and because each one's wiring
 * needs the same back-references (queryAndGetResults, harvest result,
 * runtime flags, plugin notices). Concentrating that wiring in one place
 * shrinks DatabaseCore's field count and centralizes recovery wiring.
 *
 * DatabaseCore exposes each of the five components via its existing
 * per-component accessor methods (errorClassifier(), repairPolicy(),
 * sqlErrorReporter(), collationHelper(), tableRepairer()); those
 * accessors now delegate here. The public contract from
 * DatabaseCoreInterface is unchanged.
 */
class ABJ404_Solution_DatabaseRecoveryServices {

    /** @var ABJ404_Solution_DatabaseErrorClassifier */
    private $errorClassifier;

    /** @var ABJ404_Solution_DatabaseRepairPolicy */
    private $repairPolicy;

    /** @var ABJ404_Solution_DatabaseNoticeRecoveryPolicy */
    private $noticeRecoveryPolicy;

    /** @var ABJ404_Solution_DatabaseSqlErrorReporter */
    private $sqlErrorReporter;

    /** @var ABJ404_Solution_DatabaseCollationHelper */
    private $collationHelper;

    /** @var ABJ404_Solution_DatabaseTableRepairer */
    private $tableRepairer;

    /**
     * @param ABJ404_Solution_DatabaseCore $core
     * @param ABJ404_Solution_Functions $functions
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_DatabaseWpdbResultHarvester $resultHarvester
     * @param ABJ404_Solution_DatabaseNoticeStateHolder $noticeState
     * @param ABJ404_Solution_DatabaseQueryExecutor $queryExecutor
     */
    public function __construct(
        ABJ404_Solution_DatabaseCore $core,
        $functions,
        $logger,
        ABJ404_Solution_DatabaseWpdbResultHarvester $resultHarvester,
        ABJ404_Solution_DatabaseNoticeStateHolder $noticeState,
        ABJ404_Solution_DatabaseQueryExecutor $queryExecutor
    ) {
        $this->errorClassifier = new ABJ404_Solution_DatabaseErrorClassifier($core, $functions, $logger);
        $this->noticeRecoveryPolicy = new ABJ404_Solution_DatabaseNoticeRecoveryPolicy(
            $noticeState,
            $core->queryTimeoutManager(),
            function (): bool {
                return $this->errorClassifier->isQuotaCooldownActive();
            }
        );
        $this->repairPolicy = new ABJ404_Solution_DatabaseRepairPolicy($core, $this->errorClassifier, $functions, $logger);
        $this->sqlErrorReporter = new ABJ404_Solution_DatabaseSqlErrorReporter(
            $core,
            $logger,
            $this->noticeRecoveryPolicy
        );
        $this->collationHelper = new ABJ404_Solution_DatabaseCollationHelper(
            function (string $query, array $options) use ($core): array {
                return $core->queryAndGetResults($query, $options);
            },
            function (string $tableName, ?callable $queryOptionsFactory = null) use ($core): string {
                // Call through $core so test-stub subclass overrides of
                // getCreateTableDDL are honored, matching pre-extraction behavior.
                return $queryOptionsFactory === null
                    ? $core->tableNameResolver()->getCreateTableDDL($tableName)
                    : $core->tableNameResolver()->getCreateTableDDL($tableName, $queryOptionsFactory);
            },
            function (string $key) use ($noticeState) {
                return $noticeState->getRuntimeFlag($key);
            },
            function (string $key, $value, int $ttl) use ($noticeState): void {
                $noticeState->setRuntimeFlag($key, $value, $ttl);
            },
            $logger
        );
        $this->tableRepairer = new ABJ404_Solution_DatabaseTableRepairer(
            function (string $query, array $options) use ($core): array {
                return $core->queryAndGetResults($query, $options);
            },
            function (array &$result) use ($resultHarvester): void {
                $resultHarvester->harvestWpdbResult($result);
            },
            function () use ($queryExecutor): string {
                return $queryExecutor->getCurrentResultType();
            },
            function (string $type, string $message, string $guidance, string $errorString) use ($noticeState): void {
                $noticeState->setPluginDbNotice($type, $message, $guidance, $errorString);
            },
            function (string $errorText) use ($core): bool {
                return $core->connectionManager()->resetForRetry($errorText);
            },
            $functions,
            $logger
        );
    }

    /** @return ABJ404_Solution_DatabaseErrorClassifier */
    public function errorClassifier(): ABJ404_Solution_DatabaseErrorClassifier {
        return $this->errorClassifier;
    }

    /** @return ABJ404_Solution_DatabaseRepairPolicy */
    public function repairPolicy(): ABJ404_Solution_DatabaseRepairPolicy {
        return $this->repairPolicy;
    }

    /** @return ABJ404_Solution_DatabaseNoticeRecoveryPolicy */
    public function noticeRecoveryPolicy(): ABJ404_Solution_DatabaseNoticeRecoveryPolicy {
        return $this->noticeRecoveryPolicy;
    }

    /** @return ABJ404_Solution_DatabaseSqlErrorReporter */
    public function sqlErrorReporter(): ABJ404_Solution_DatabaseSqlErrorReporter {
        return $this->sqlErrorReporter;
    }

    /** @return ABJ404_Solution_DatabaseCollationHelper */
    public function collationHelper(): ABJ404_Solution_DatabaseCollationHelper {
        return $this->collationHelper;
    }

    /** @return ABJ404_Solution_DatabaseTableRepairer */
    public function tableRepairer(): ABJ404_Solution_DatabaseTableRepairer {
        return $this->tableRepairer;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseRecoveryServices::class);
}
