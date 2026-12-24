<?php

if (!defined('ABSPATH')) {
    exit;
}

// Asked before every class load, so it cannot be left to the autoloader below. A no-op in a WordPress request, where
// the main plugin file already loaded it; standalone callers get it here.
require_once dirname(__DIR__) . '/core/LeanBootRegistrar.php';

/**
 * Plugin class autoloader.
 *
 * Resolves ABJ404_Solution_* classes via a deterministic classmap
 * (includes/classmap.php) to avoid runtime glob() scans on real sites. Before
 * loading a "host" facade class it verifies that the collaborator files it
 * depends on are present, using the composition-dependency map stored in
 * includes/data/autoloader-trait-dependencies.php; a missing collaborator is
 * recorded in $GLOBALS['abj404_missing_files'] and the host class load is
 * skipped so a corrupt install surfaces a degraded admin page instead of an
 * uncatchable compile-time fatal.
 *
 * Once the plugin files have been replaced under a running request (a plugin
 * update), nothing more is loaded: the classes already in memory belong to the
 * previous release, and a class of the incoming one cannot safely join them
 * (ABJ404_Solution_ReleaseBoundary; docs/adr/mixed-generation-update-boundary.md).
 * The classmap is therefore read once and never refreshed.
 *
 * 404-solution.php registers the initial callback. The first request for a
 * plugin class opens this file before consulting the classmap.
 */
// allow-no-test-found: boot-time global function (abj404_autoloader) wired via spl_autoload_register in 404-solution.php; no isolated unit-file seam. The classmap+missing-collaborator resolution behavior is exercised in BootResilienceTest (which references abj404_autoloader directly); the mid-request replacement is exercised in AutoloaderReplacedFilesBoundaryTest and PluginUpdateStraddlingRequestTest.

if (!function_exists('abj404_autoloader_read_classmap')) {
/**
 * Read and normalize includes/classmap.php.
 *
 * @param string $mapFile Absolute path to includes/classmap.php.
 * @return array<string, string> Class name => absolute file path. Empty when
 *                               the file is absent, unreadable, half-written,
 *                               or does not return an array. The caller does
 *                               not keep an empty map, so the next lookup
 *                               reads the file again.
 */
function abj404_autoloader_read_classmap($mapFile) {
	if (!is_file($mapFile)) {
		return array();
	}
	try {
		$loadedMap = require $mapFile;
	} catch (\Throwable $readFailure) {
		// Another process can be rewriting the file at this moment, so `require`
		// compiles a truncated copy and raises a ParseError.
		if (function_exists('abj404_logRuntimeWarning')) {
			abj404_logRuntimeWarning('abj404_autoloader: could not read ' . $mapFile, $readFailure);
		}
		return array();
	}
	$normalizedMap = array();
	if (is_array($loadedMap)) {
		foreach ($loadedMap as $mappedClass => $mappedFile) {
			if (is_string($mappedClass) && is_string($mappedFile)) {
				$normalizedMap[$mappedClass] = $mappedFile;
			}
		}
	}
	return $normalizedMap;
}
}

if (!function_exists('abj404_record_missing_file')) {
/**
 * Append a missing/corrupt plugin file path to the boot-state missing-files
 * list. Centralizes the typed write to $GLOBALS['abj404_missing_files'] so
 * callers (the autoloader, the boot sequence) don't each have to re-assert the
 * global's array shape.
 *
 * Lives here, not in RuntimeHelpers.php, because the autoloader calls it from
 * its missing-file branch and that branch must never depend on a file that
 * 404-solution.php loads later: the plugin autoloads classes from the first
 * boot waypoint on, so on a damaged install (the one case this branch exists
 * for) the call would otherwise be an undefined-function fatal instead of the
 * degraded admin page.
 *
 * @param string $path
 * @return void
 */
function abj404_record_missing_file(string $path): void {
	if (!isset($GLOBALS['abj404_missing_files']) || !is_array($GLOBALS['abj404_missing_files'])) {
		$GLOBALS['abj404_missing_files'] = array();
	}
	$GLOBALS['abj404_missing_files'][] = $path;
}
}

if (!function_exists('abj404_autoloader')) {
/**
 * @param string $class
 * @return void
 */
function abj404_autoloader($class) {
    if (strncasecmp($class, 'ABJ404_Solution', strlen('ABJ404_Solution')) !== 0
            && strncasecmp($class, 'ABJ_404_Solution', strlen('ABJ_404_Solution')) !== 0) {
        return;
    }
    if (ABJ404_Solution_ReleaseBoundary::replaced()) {
        return;
    }
    $file = __DIR__ . '/PluginClassLoader.php';
    if (!class_exists(ABJ404_Solution_PluginClassLoader::class, false) && is_file($file)) {
        include_once $file;
    }
    if (!class_exists(ABJ404_Solution_PluginClassLoader::class, false)) {
        abj404_record_missing_file($file);
        return;
    }
    ABJ404_Solution_PluginClassLoader::load($class);
}
}
