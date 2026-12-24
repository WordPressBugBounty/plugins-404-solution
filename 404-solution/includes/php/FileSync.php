<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 file-based lock records, which the shared locks job replaced.
 *
 * A request that booted on 4.4.2 on a site latched to file mode keeps its loaded classes while an update swaps the
 * files, and reaches this class late. This class lets that one request finish without a "Class not found" fatal: it
 * answers every claim with "someone else holds it" and every read with "no owner", so the old code defers its work to a
 * later request. Nothing in the current release uses it (lock files left in the uploads folder are removed by
 * ABJ404_Solution_LegacyFileLocations). Delete with 4.4.2 update support: delete this file and its classmap entry.
 */
class ABJ404_Solution_FileSync {

	/** @var self|null */
	private static $instance = null;

	/**
	 * @param self|null $instance
	 * @return void
	 */
	public static function setInstance($instance) {
		self::$instance = $instance;
	}

	/** @return self */
	public static function getInstance(): self {
		if (self::$instance === null) {
			self::$instance = new ABJ404_Solution_FileSync();
		}
		return self::$instance;
	}

	/** @param string $key @return string No owner is ever recorded. */
	function getOwnerFromFile(string $key): string {
		return '';
	}

	/** @param array<string, string> $claim @return bool Always refused, so the caller defers its work. */
	function claimOwnerFile(array $claim): bool {
		return false;
	}

	/** @param string $key @return bool */
	public function hasFreshLegacyOwnerForKey(string $key): bool {
		return false;
	}

	/** @param array<string, string> $release @return bool Nothing was removed. */
	function releaseLock(array $release): bool {
		return false;
	}
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FileSync::class);
}
