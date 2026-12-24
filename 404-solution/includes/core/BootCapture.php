<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture\Boot\BootGuard;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledCapture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Runtime;

/**
 * Own-error capture during the boot window, before the runtime capture job exists.
 *
 * The shared package's BootGuard is one standalone file with no dependency on
 * the autoloader, the prefixed bundle or any plugin class, so it can be armed
 * as the first thing 404-solution.php does after the opcache guard. A fatal
 * while the autoloader, the bundle or runtime-config.php loads then still
 * leaves the crash beacon the degraded admin page and the reporter read. Once
 * Runtime::boot() has registered the capture job, that job owns every later
 * fatal and this guard stands down (complete()).
 *
 * This file is required by hand from 404-solution.php: nothing it needs is
 * autoloadable at the point arm() runs.
 */
final class ABJ404_Solution_BootCapture {

    /** @var (callable(): void)|null Disarms the boot guard; null when it was not armed. */
    private static $disarm = null;

    /**
     * Arm the package boot guard for this request.
     *
     * Never throws: a request whose guard cannot be armed boots as it would
     * without one, and the reason reaches the PHP error log.
     *
     * @return void
     */
    public static function arm(): void {
        $guardFile = dirname(__DIR__) . '/vendor-prefixed/forethought/wp-plugin-shared/lib/Capture/Boot/BootGuard.php';
        try {
            if (!is_file($guardFile)) {
                abj404_logPhpFallback('early-boot',
                    '[BOOT_CAPTURE_GUARD_MISSING] Restore includes/vendor-prefixed from the release ZIP.');
                return;
            }
            require_once $guardFile;
            // The beacon path is the same file the read side drains. Both
            // classes are plain files, so they load before the autoloader.
            require_once __DIR__ . '/UploadsDirectory.php';
            require_once dirname(__DIR__) . '/diagnostics/CrashBeaconStore.php';
            self::$disarm = BootGuard::arm(array(
                'scopePaths' => array(dirname(__DIR__, 2)),
                'version' => ABJ404_VERSION,
                'beaconFile' => ABJ404_Solution_UploadsDirectory::path() . ABJ404_Solution_CrashBeaconStore::FILE_NAME,
            ));
        } catch (\Throwable $cause) {
            abj404_logPhpFallback('early-boot', '[BOOT_CAPTURE_ARM_FAILED] Boot capture is off for this request ('
                . get_class($cause) . ' code ' . $cause->getCode() . ').');
        }
    }

    /**
     * Hand fatal capture to the runtime capture job once it is active.
     *
     * A runtime that failed to boot leaves a disabled capture job that writes
     * no beacon, so the boot guard stays armed for the rest of the request.
     *
     * @param Runtime|null $runtime The shared runtime, or null when its bundle did not load.
     * @return void
     */
    public static function complete(?Runtime $runtime): void {
        if (self::$disarm === null || $runtime === null || $runtime->capture() instanceof DisabledCapture) {
            return;
        }
        $disarm = self::$disarm;
        self::$disarm = null;
        $disarm();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_BootCapture::class);
}
