<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

// This sink must be available before the generated autoloader runs.
$abj404PhpRuntimeFile = dirname(__DIR__) . '/vendor-prefixed/forethought/wp-plugin-shared/lib/Capability/PhpRuntime.php';
if (is_file($abj404PhpRuntimeFile)) {
    require_once $abj404PhpRuntimeFile;
}
unset($abj404PhpRuntimeFile);

if (!function_exists('abj404_logPhpFallback')) {
/**
 * Emit a last-resort PHP error-log breadcrumb when plugin logging is
 * unavailable or unsafe to call.
 *
 * This is the only application-level PHP-log fallback. Normal code should
 * attempt the plugin logger first, then call this helper only for the final
 * fallback path. The shared runtime owns the raw, capability-checked call.
 * When the bundled shared runtime is itself missing (an interrupted update or
 * a partial upload) this file is the declared package-absent recovery sink
 * (shared-package-absent-fallbacks.json): it calls PHP's own error_log() under
 * a function_exists() guard, so the boot diagnostic is not lost and a host
 * that disables error_log() causes no fatal.
 *
 * @param string $category One of the audit categories for fallback logging.
 * @param string $message Human-readable diagnostic context.
 * @return void
 */
function abj404_logPhpFallback(string $category, string $message): void {
    $allowedCategories = array(
        'early-boot',
        'logger-internal',
        'service-resolution-fallback',
        'fatal-handler-fallback',
        'transport-fallback',
    );

    $normalizedCategory = in_array($category, $allowedCategories, true)
        ? $category
        : 'uncategorized:' . $category;
    $normalizedMessage = str_replace(array("\r", "\n"), ' ', $message);

    $line = '404 Solution: ' . $normalizedMessage . ' [' . $normalizedCategory . ']';

    if (class_exists(PhpRuntime::class, false)) {
        PhpRuntime::writeErrorLog($line);
    } else {
        if (function_exists('error_log')) {
            error_log($line);
        }
    }
}
}
