<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The boot lifecycle diagnostics the full boot arms: the per-request phase timeline and the time-limit reporters.
 *
 * Split out of abj404_full_boot() (FullBoot.php) because they are one responsibility, measuring and reporting how the
 * boot and the request spent their time, and the full boot is the sequence that decides what the plugin registers.
 * Nothing here is required, and nothing here is called, until abj404_full_boot() runs (BootCostLintTest).
 */
// allow-no-test-found: diagnostics armed by the full boot; covered by AjaxDiagnosticLifecycleEvidenceTest and the boot tests that call abj404_full_boot().

if (!function_exists('abj404_register_boot_diagnostics')) {
	/**
	 * Arm the timeline and the time-limit reporters.
	 *
	 * @return void
	 */
	function abj404_register_boot_diagnostics() {
		// Start the per-request phase timeline, so every stamp after this is measurable against it. Missing
		// on a corrupt install degrades to no timeline, never to a fatal. The diagnostics below run only on a
		// request the full boot serves: a request that never reaches our code has nothing of ours to time.
		if (class_exists('ABJ404_Solution_RequestPhaseTimeline')) {
			ABJ404_Solution_RequestPhaseTimeline::markPluginBoot();
			// Stamp each WordPress lifecycle hook as it starts, so a request that dies
			// of max_execution_time says which window (core, other plugins, theme,
			// main query, our 404 work) spent the time (plmcb.fr reports 505/506).
			if (class_exists('ABJ404_Solution_LifecycleHookStamps')) {
				ABJ404_Solution_LifecycleHookStamps::register();
			}
		}
		// Per-plugin and per-callback timing, in memory only, so a request killed by
		// the PHP time limit can name the component that used the time (c305).
		if (class_exists('ABJ404_Solution_RequestTimeRecorder')) {
			ABJ404_Solution_RequestTimeRecorder::register(array('ABJ404_Solution_TimeLimitFatalRecorder', 'onDetailedTiming'));
		}
		// Put that breakdown into core's recovery email and error page when the time
		// limit fires inside our files (and let core email about it on a front-end
		// request too). Three add_filter calls; nothing runs until a fatal.
		if (class_exists('ABJ404_Solution_TimeLimitFatalReporter')) {
			ABJ404_Solution_TimeLimitFatalReporter::register();
		}
		// The quiet notice on the plugin's own screens that links to the Tools card
		// of timed-out requests. One add_action, admin requests only.
		if (class_exists('ABJ404_Solution_TimeLimitAdminReport')) {
			ABJ404_Solution_TimeLimitAdminReport::register();
		}
	}
}
