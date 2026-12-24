<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Process identity for 404 Solution lock values, filenames, and diagnostics. */
final class ABJ404_Solution_ProcessIdentity {

    /** @var string|null Process-stable fallback when the host withholds its PID. */
    private static $syntheticProcessToken = null;

    /**
     * Stable identity for lock values and filenames within this interpreter.
     *
     * The healthy path preserves the previous decimal PID shape. The fallback
     * is generated once per interpreter and is deliberately labelled synthetic
     * so it can never be mistaken for a PID. Every uniqueness-sensitive caller
     * also retains its request id, timestamp, or per-claim uniqid suffix, so the
     * fallback replaces process correlation without becoming the sole entropy.
     */
    public static function processToken(): string {
        $pid = PhpRuntime::processId();
        if ($pid !== null) {
            return (string)$pid;
        }
        if (self::$syntheticProcessToken === null) {
            self::$syntheticProcessToken = 'synthetic-'
                . substr(hash('sha256', uniqid('', true)), 0, 20);
        }
        return self::$syntheticProcessToken;
    }

    /**
     * Positive integer for compact internal IDs that historically embedded a
     * PID. A real PID is preserved; the synthetic token is deterministically
     * folded only when the host withholds it.
     */
    public static function processNumericToken(): int {
        $pid = PhpRuntime::processId();
        if ($pid !== null) {
            return $pid;
        }
        return (int)hexdec(substr(hash('sha256', self::processToken()), 0, 7));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ProcessIdentity::class);
}
