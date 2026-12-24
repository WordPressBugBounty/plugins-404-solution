<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 stale-lock reclaimer, which the shared locks job replaced (a lease expires on the
 * database clock, so nothing has to break a leaked lock).
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the files; its synchronizer builds this
 * lazily and its legacy-file code reads the stale ceiling constant late. This class lets that one request finish
 * without a "Class not found" fatal; it reclaims and reports nothing. Nothing in the current release uses it. Delete
 * with 4.4.2 update support: delete this file and its classmap entry.
 */
class ABJ404_Solution_LeakedLockReclaimer {

	/** Seconds a lock file may look held before a later request may remove it; the current code reads
	 * ABJ404_Solution_SynchronizationUtils::LOCK_STALE_CEILING_SECONDS. A literal, not a reference to it: a request
	 * that loaded the previous release's SynchronizationUtils has no such constant to answer with.
	 * @var int */
	const LOCK_STALE_CEILING_SECONDS = 300;

	/** @var int */
	const LOCK_STALE_FALLBACK_SECONDS = 60;

	/*
	 * No constructor: the 4.4.2 code builds this with its owner store, and PHP ignores an argument a constructor does
	 * not declare.
	 */

	/**
	 * @param string $internalSynchronizedKey
	 * @return void
	 */
	function breakIfLeaked($internalSynchronizedKey) {
	}

	/**
	 * @param string $internalSynchronizedKey
	 * @param string $uniqueID
	 * @return void
	 */
	function reportReleasedByShutdown($internalSynchronizedKey, $uniqueID) {
	}
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LeakedLockReclaimer::class);
}
