<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * KD-565: released-caller stub for the retired boot-failure shutdown handler.
 *
 * Release 4.4.2 required this file from 404-solution.php (line 229) and registered the function it defined,
 * abj404_boot_shutdown_handler(), as a shutdown function (line 307). The current entry point arms the shared package's
 * boot guard instead (ABJ_404_Solution_BootCapture), which writes the crash beacon a boot fatal leaves. A request that
 * booted on 4.4.2 and reaches line 229 after the plugin files were swapped would end on the missing file, so the file
 * and the function stay, and the function hands the fatal to the current boot capture: it arms the guard at shutdown,
 * and the guard (registered during shutdown, so it runs after this function) writes the same version-1 beacon the
 * current entry point's guard writes. It keeps the released gate: a fatal after a finished boot belongs to the
 * runtime capture job, and a fatal outside the plugin directory is not this plugin's (the guard's own scope check).
 * It writes no state of its own: the abj404_boot_fatal transient the released handler wrote is retired.
 *
 * The register_shutdown_function() call stays in 404-solution.php of the release that registers it; this file only
 * defines the function. Delete with 4.4.2 update support.
 */
// allow-no-test-found: released-caller stub, covered by tests/PluginUpdateReleasedBootGuardTest.php through a child process that runs the released entry point's three statements (it needs a real shutdown phase).
if (!function_exists('abj404_boot_shutdown_handler')) {
	/** @return void */
	function abj404_boot_shutdown_handler() {
		if (!empty($GLOBALS['abj404_boot_ok'])) {
			return;
		}
		require_once dirname(__DIR__) . '/core/BootCapture.php';
		ABJ_404_Solution_BootCapture::arm();
	}
}
