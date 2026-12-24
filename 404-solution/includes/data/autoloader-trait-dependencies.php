<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Composition dependency map for the safe autoloader.
 *
 * Maps each "host" facade class to the list of collaborator classes whose
 * files must be present on disk before the host class is loaded. The autoloader
 * (includes/root-boot/Autoloader.php) consults this map so that a corrupt
 * install with a missing collaborator surfaces a degraded admin page instead of
 * an uncatchable compile-time fatal when the host class is required.
 *
 * This is DATA, not logic: it is stored here (outside the entry point) so the
 * entry point stays small and so completeness tests can read the map directly
 * rather than grepping the plugin's main file source.
 *
 * @return array<string, array<int, string>> host class name => collaborator class names
 */
// allow-no-test-found: static data file (returns a class-to-collaborator dependency map, no logic); its completeness against the real classes is asserted directly in AutoloaderTraitDependenciesCompletenessTest.
return array(
    'ABJ404_Solution_View' => array(
        'ABJ404_Solution_ViewComponent',
        'ABJ404_Solution_View_Shared',
        'ABJ404_Solution_View_UI',
        'ABJ404_Solution_View_Stats',
        'ABJ404_Solution_View_Settings',
        'ABJ404_Solution_View_Redirects',
        'ABJ404_Solution_View_RedirectsTable',
        'ABJ404_Solution_View_CapturedURLsTable',
        'ABJ404_Solution_View_RedirectForms',
        'ABJ404_Solution_View_ListTableChrome',
        'ABJ404_Solution_View_RedirectTypeUI',
        'ABJ404_Solution_View_RedirectConditions',
        'ABJ404_Solution_View_Logs',
    ),
    'ABJ404_Solution_DataAccess' => array(
        'ABJ404_Solution_DatabaseCore',
        'ABJ404_Solution_ContentRepository',
        'ABJ404_Solution_RedirectsRepository',
        'ABJ404_Solution_LogsRepository',
        'ABJ404_Solution_StatsRepository',
        'ABJ404_Solution_ViewReadService',
    ),
    'ABJ404_Solution_PluginLogic' => array(
        'ABJ404_Solution_PluginLogicUrlNormalization',
        'ABJ404_Solution_PluginLogicAdminActions',
        'ABJ404_Solution_AdminActionsDependencies',
        'ABJ404_Solution_PluginLogicImportExport',
        'ABJ404_Solution_PluginLogicSettingsUpdate',
        'ABJ404_Solution_PluginLogicPageOrdering',
        'ABJ404_Solution_PluginLogicLifecycle',
    ),
    'ABJ404_Solution_DatabaseUpgradesEtc' => array(
        'ABJ404_Solution_DatabaseUpgradeCoordinator',
        'ABJ404_Solution_DatabaseUpgradeComponent',
        'ABJ404_Solution_DatabaseUpgradeComponentRegistry',
        'ABJ404_Solution_DatabaseUpgradeNGram',
        'ABJ404_Solution_DatabaseUpgradeEngineNormalization',
        'ABJ404_Solution_DatabaseUpgradeCollationDrift',
        'ABJ404_Solution_DatabaseUpgradeSelfHeal',
        'ABJ404_Solution_DatabaseUpgradeCanonicalUrlBackfill',
        'ABJ404_Solution_DatabaseUpgradeDailyMaintenance',
        'ABJ404_Solution_DatabaseUpgradePluginUpdate',
        'ABJ404_Solution_DatabaseUpgradeTableRepair',
        'ABJ404_Solution_DatabaseUpgradeDropStagedViewTables',
        'ABJ404_Solution_DatabaseUpgradeIndexes',
        'ABJ404_Solution_DatabaseUpgradeOrphanAdoption',
        'ABJ404_Solution_DatabaseUpgradeMultiSite',
        'ABJ404_Solution_DatabaseUpgradeSchemaDiff',
    ),
    'ABJ404_Solution_FeedbackPayloadBuilder' => array(
        'ABJ404_Solution_FeedbackEnvironmentExtras',
        'ABJ404_Solution_MysqlServerStateProbe',
        'ABJ404_Solution_PluginSchemaMetadataProbe',
        'ABJ404_Solution_RollupFreshnessProbe',
        'ABJ404_Solution_FeedbackEnvironmentExtras_HostProbes',
        'ABJ404_Solution_FeedbackEnvironmentExtras_PlatformFingerprint',
        'ABJ404_Solution_FeedbackEnvironmentExtras_DebugLogSignatures',
    ),
    'ABJ404_Solution_DatabaseCore' => array(
        'ABJ404_Solution_DatabaseConnectionManager',
        'ABJ404_Solution_DatabaseQueryTimeoutManager',
        'ABJ404_Solution_DatabaseErrorClassifier',
        'ABJ404_Solution_DatabaseSqlErrorReporter',
    ),
);
