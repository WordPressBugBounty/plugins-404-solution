<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Provides typed access to the 18 database-upgrade components.
 *
 * Implemented by {@see ABJ404_Solution_DatabaseUpgradeComponentRegistry}, which
 * owns the component instances. Each upgrade component receives the coordinator
 * so it can reach its sibling components (e.g. the bootstrap upgrade asking the
 * schema-diff upgrade to run). This interface is intentionally limited to the
 * component accessors; runtime-state values live on
 * {@see ABJ404_Solution_DatabaseUpgradeRuntimeState} and the public operation
 * surface lives on the components themselves, reached via
 * {@see ABJ404_Solution_DatabaseUpgradesEtc::components()}.
 */
interface ABJ404_Solution_DatabaseUpgradeCoordinator {

    public function nGramUpgrade(): ABJ404_Solution_DatabaseUpgradeNGram;

    public function engineNormalizationUpgrade(): ABJ404_Solution_DatabaseUpgradeEngineNormalization;

    public function collationDriftUpgrade(): ABJ404_Solution_DatabaseUpgradeCollationDrift;

    public function selfHealUpgrade(): ABJ404_Solution_DatabaseUpgradeSelfHeal;

    public function canonicalUrlBackfillUpgrade(): ABJ404_Solution_DatabaseUpgradeCanonicalUrlBackfill;

    public function redirectsDenormBackfillUpgrade(): ABJ404_Solution_DatabaseUpgradeRedirectsDenormBackfill;

    public function addedColumnBackfillUpgrade(): ABJ404_Solution_DatabaseUpgradeAddedColumnBackfill;

    public function redirectsSortKeyBackfillUpgrade(): ABJ404_Solution_DatabaseUpgradeRedirectsSortKeyBackfill;

    public function redirectsDenormReconcileUpgrade(): ABJ404_Solution_DatabaseUpgradeRedirectsDenormReconcile;

    public function dailyMaintenanceUpgrade(): ABJ404_Solution_DatabaseUpgradeDailyMaintenance;

    public function pluginUpdateUpgrade(): ABJ404_Solution_DatabaseUpgradePluginUpdate;

    public function tableRepairUpgrade(): ABJ404_Solution_DatabaseUpgradeTableRepair;

    public function dropStagedViewTablesUpgrade(): ABJ404_Solution_DatabaseUpgradeDropStagedViewTables;

    public function indexesUpgrade(): ABJ404_Solution_DatabaseUpgradeIndexes;

    public function orphanAdoptionUpgrade(): ABJ404_Solution_DatabaseUpgradeOrphanAdoption;

    public function multiSiteUpgrade(): ABJ404_Solution_DatabaseUpgradeMultiSite;

    public function schemaDiffUpgrade(): ABJ404_Solution_DatabaseUpgradeSchemaDiff;

    public function bootstrapUpgrade(): ABJ404_Solution_DatabaseUpgradeBootstrap;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseUpgradeCoordinator::class);
}
