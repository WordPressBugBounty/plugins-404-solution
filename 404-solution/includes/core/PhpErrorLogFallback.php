<?php

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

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
 *
 * @param string $category One of the audit categories for fallback logging.
 * @param string $message Human-readable diagnostic context.
 * @return void
 */
function abj404_logPhpFallback(string $category, string $message): void {
    if (!class_exists(PhpRuntime::class, false)) {
        return;
    }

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

    PhpRuntime::writeErrorLog(
        '404 Solution: ' . $normalizedMessage . ' [' . $normalizedCategory . ']'
    );
}
}
