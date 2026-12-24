<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 owner-record store, which the shared locks job replaced.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the files, and its synchronizer builds
 * this store lazily and reads its network-maintenance key constant late. This class lets that one request finish
 * without a "Class not found" fatal: it answers every claim with "someone else holds it" and every read with "no
 * owner", so the old code defers its work to a later request, which runs entirely on the new code. Nothing in the
 * current release uses it. Delete with 4.4.2 update support: delete this file and its classmap entry.
 */
class ABJ404_Solution_LockOwnerStore {

	/** The key of the network maintenance batch; the current code reads it from ABJ404_Solution_NetworkLockScope.
	 * @var string */
	const NETWORK_MAINTENANCE_KEY = ABJ404_Solution_NetworkLockScope::NETWORK_MAINTENANCE_KEY;

	/**
	 * @return void
	 */
	public static function resetForTests() {
	}

	/**
	 * @param string $keyFromUser
	 * @return string
	 */
	function createInternalKey($keyFromUser) {
		return ABJ404_PP . '_SYNC_' . $keyFromUser;
	}

	/**
	 * @return bool Never in file mode: the file records are gone.
	 */
	function isFileMode() {
		return false;
	}

	/**
	 * @param array<string, string> $claim
	 * @return bool Always refused, so the caller defers its work.
	 */
	function claimOwner($claim) {
		return false;
	}

	/**
	 * @param string $key
	 * @return string No owner is ever recorded.
	 */
	function readOwner($key) {
		return '';
	}

	/**
	 * @param array<string, string> $release
	 * @return bool Nothing was removed.
	 */
	function deleteOwner($release) {
		return false;
	}

	/**
	 * The 4.4.3 reclaimer calls this when the options table would not delete a stale record. There is no file mode to
	 * switch to any more, so the request just carries on and the next one runs on the new locks.
	 *
	 * @param string $reason what proved the storage unusable. Ignored.
	 * @return void */
	function switchToFileSyncMode($reason = '') {
	}
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LockOwnerStore::class);
}
