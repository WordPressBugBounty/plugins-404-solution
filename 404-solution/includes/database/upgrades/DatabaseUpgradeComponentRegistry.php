<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Owns the set of database-upgrade components.
 *
 * Instantiates each upgrade component with the owning coordinator and the
 * shared dependency map, exposes every component through a typed accessor, and
 * re-pushes a refreshed dependency map to all of them when the coordinator's
 * collaborators change (e.g. after a test swaps in a mock DataAccess).
 *
 * This isolates the 18-component instantiation/refresh lifecycle from
 * {@see ABJ404_Solution_DatabaseUpgradesEtc}, whose remaining job is to be the
 * public upgrade facade. The registry IS the coordinator passed to each
 * component, so components reach their siblings through it. Constructed by the
 * facade only.
 */
class ABJ404_Solution_DatabaseUpgradeComponentRegistry implements ABJ404_Solution_DatabaseUpgradeCoordinator {

	/** @var ABJ404_Solution_DatabaseUpgradeNGram */
	private $nGramUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeEngineNormalization */
	private $engineNormalizationUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeCollationDrift */
	private $collationDriftUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeSelfHeal */
	private $selfHealUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeCanonicalUrlBackfill */
	private $canonicalUrlBackfillUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeRedirectsDenormBackfill */
	private $redirectsDenormBackfillUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeAddedColumnBackfill */
	private $addedColumnBackfillUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeRedirectsSortKeyBackfill */
	private $redirectsSortKeyBackfillUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeRedirectsDenormReconcile */
	private $redirectsDenormReconcileUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeDailyMaintenance */
	private $dailyMaintenanceUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradePluginUpdate */
	private $pluginUpdateUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeTableRepair */
	private $tableRepairUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeDropStagedViewTables */
	private $dropStagedViewTablesUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeIndexes */
	private $indexesUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeOrphanAdoption */
	private $orphanAdoptionUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeMultiSite */
	private $multiSiteUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeSchemaDiff */
	private $schemaDiffUpgrade;

	/** @var ABJ404_Solution_DatabaseUpgradeBootstrap */
	private $bootstrapUpgrade;

	/**
	 * @param array<string, mixed> $deps Shared component dependency map.
	 */
	public function __construct(array $deps) {
		$this->nGramUpgrade = new ABJ404_Solution_DatabaseUpgradeNGram($this, $deps);
		$this->engineNormalizationUpgrade = new ABJ404_Solution_DatabaseUpgradeEngineNormalization($this, $deps);
		$this->collationDriftUpgrade = new ABJ404_Solution_DatabaseUpgradeCollationDrift($this, $deps);
		$this->selfHealUpgrade = new ABJ404_Solution_DatabaseUpgradeSelfHeal($this, $deps);
		$this->canonicalUrlBackfillUpgrade = new ABJ404_Solution_DatabaseUpgradeCanonicalUrlBackfill($this, $deps);
		$this->redirectsDenormBackfillUpgrade = new ABJ404_Solution_DatabaseUpgradeRedirectsDenormBackfill($this, $deps);
		$this->addedColumnBackfillUpgrade = new ABJ404_Solution_DatabaseUpgradeAddedColumnBackfill($this, $deps);
		$this->redirectsSortKeyBackfillUpgrade = new ABJ404_Solution_DatabaseUpgradeRedirectsSortKeyBackfill($this, $deps);
		$this->redirectsDenormReconcileUpgrade = new ABJ404_Solution_DatabaseUpgradeRedirectsDenormReconcile($this, $deps);
		$this->dailyMaintenanceUpgrade = new ABJ404_Solution_DatabaseUpgradeDailyMaintenance($this, $deps);
		$this->pluginUpdateUpgrade = new ABJ404_Solution_DatabaseUpgradePluginUpdate($this, $deps);
		$this->tableRepairUpgrade = new ABJ404_Solution_DatabaseUpgradeTableRepair($this, $deps);
		$this->dropStagedViewTablesUpgrade = new ABJ404_Solution_DatabaseUpgradeDropStagedViewTables($this, $deps);
		$this->indexesUpgrade = new ABJ404_Solution_DatabaseUpgradeIndexes($this, $deps);
		$this->orphanAdoptionUpgrade = new ABJ404_Solution_DatabaseUpgradeOrphanAdoption($this, $deps);
		$this->multiSiteUpgrade = new ABJ404_Solution_DatabaseUpgradeMultiSite($this, $deps);
		$this->schemaDiffUpgrade = new ABJ404_Solution_DatabaseUpgradeSchemaDiff($this, $deps);
		$this->bootstrapUpgrade = new ABJ404_Solution_DatabaseUpgradeBootstrap($this, $deps);
	}

	/**
	 * Re-push a refreshed dependency map to every component.
	 *
	 * @param array<string, mixed> $deps
	 * @return void
	 */
	public function refreshDependencies(array $deps): void {
		foreach ($this->all() as $component) {
			$component->replaceDatabaseUpgradeDependencies($deps);
		}
	}

	/** @return ABJ404_Solution_DatabaseUpgradeComponent[] */
	private function all(): array {
		return [
			$this->nGramUpgrade,
			$this->engineNormalizationUpgrade,
			$this->collationDriftUpgrade,
			$this->selfHealUpgrade,
			$this->canonicalUrlBackfillUpgrade,
			$this->redirectsDenormBackfillUpgrade,
			$this->addedColumnBackfillUpgrade,
			$this->redirectsSortKeyBackfillUpgrade,
			$this->redirectsDenormReconcileUpgrade,
			$this->dailyMaintenanceUpgrade,
			$this->pluginUpdateUpgrade,
			$this->tableRepairUpgrade,
			$this->dropStagedViewTablesUpgrade,
			$this->indexesUpgrade,
			$this->orphanAdoptionUpgrade,
			$this->multiSiteUpgrade,
			$this->schemaDiffUpgrade,
			$this->bootstrapUpgrade,
		];
	}

	public function nGramUpgrade(): ABJ404_Solution_DatabaseUpgradeNGram { return $this->nGramUpgrade; }

	public function engineNormalizationUpgrade(): ABJ404_Solution_DatabaseUpgradeEngineNormalization { return $this->engineNormalizationUpgrade; }

	public function collationDriftUpgrade(): ABJ404_Solution_DatabaseUpgradeCollationDrift { return $this->collationDriftUpgrade; }

	public function selfHealUpgrade(): ABJ404_Solution_DatabaseUpgradeSelfHeal { return $this->selfHealUpgrade; }

	public function canonicalUrlBackfillUpgrade(): ABJ404_Solution_DatabaseUpgradeCanonicalUrlBackfill { return $this->canonicalUrlBackfillUpgrade; }

	public function redirectsDenormBackfillUpgrade(): ABJ404_Solution_DatabaseUpgradeRedirectsDenormBackfill { return $this->redirectsDenormBackfillUpgrade; }

	public function addedColumnBackfillUpgrade(): ABJ404_Solution_DatabaseUpgradeAddedColumnBackfill { return $this->addedColumnBackfillUpgrade; }

	public function redirectsSortKeyBackfillUpgrade(): ABJ404_Solution_DatabaseUpgradeRedirectsSortKeyBackfill { return $this->redirectsSortKeyBackfillUpgrade; }

	public function redirectsDenormReconcileUpgrade(): ABJ404_Solution_DatabaseUpgradeRedirectsDenormReconcile { return $this->redirectsDenormReconcileUpgrade; }

	public function dailyMaintenanceUpgrade(): ABJ404_Solution_DatabaseUpgradeDailyMaintenance { return $this->dailyMaintenanceUpgrade; }

	public function pluginUpdateUpgrade(): ABJ404_Solution_DatabaseUpgradePluginUpdate { return $this->pluginUpdateUpgrade; }

	public function tableRepairUpgrade(): ABJ404_Solution_DatabaseUpgradeTableRepair { return $this->tableRepairUpgrade; }

	public function dropStagedViewTablesUpgrade(): ABJ404_Solution_DatabaseUpgradeDropStagedViewTables { return $this->dropStagedViewTablesUpgrade; }

	public function indexesUpgrade(): ABJ404_Solution_DatabaseUpgradeIndexes { return $this->indexesUpgrade; }

	public function orphanAdoptionUpgrade(): ABJ404_Solution_DatabaseUpgradeOrphanAdoption { return $this->orphanAdoptionUpgrade; }

	public function multiSiteUpgrade(): ABJ404_Solution_DatabaseUpgradeMultiSite { return $this->multiSiteUpgrade; }

	public function schemaDiffUpgrade(): ABJ404_Solution_DatabaseUpgradeSchemaDiff { return $this->schemaDiffUpgrade; }

	public function bootstrapUpgrade(): ABJ404_Solution_DatabaseUpgradeBootstrap { return $this->bootstrapUpgrade; }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseUpgradeComponentRegistry::class);
}
