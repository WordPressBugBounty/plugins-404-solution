<?php
/** Load 404 Solution's request-local shared runtime. */

declare(strict_types=1);

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Runtime;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Resolve the runtime from either the initial boot or an incoming class during an update. */
final class ABJ404_Solution_SharedRuntime {

    /**
     * Whether this request has required the bundle's generated autoloader (see bundleLoaded()).
     *
     * @var bool
     */
    private static $autoloaderLoaded = false;

    /** Return the request's runtime, or null if the bundle could not be loaded. */
    public static function get(): ?Runtime {
        /** @var Runtime|false|null $runtime */
        static $runtime = false;
        if ($runtime !== false) {
            return $runtime;
        }
        if (ABJ404_Solution_ReleaseBoundary::replaced()) {
            return null;
        }
        $runtime = null;

        $includes = dirname(__DIR__);
        $autoload = $includes . '/vendor-prefixed/autoload.php';
        if (!is_file($autoload) || !is_readable($autoload)) {
            abj404_logPhpFallback('early-boot',
                '[SHARED_RUNTIME_AUTOLOAD_MISSING] Restore includes/vendor-prefixed/autoload.php from the release ZIP.');
            return null;
        }

        $code = 'SHARED_RUNTIME_AUTOLOAD_FAILED';
        try {
            $loader = require_once $autoload;
            self::$autoloaderLoaded = true;
            self::stopBundleLoadingAfterAReplacement($loader);
            $code = 'SHARED_RUNTIME_CONFIG_INVALID';
            $config = require $includes . '/runtime-config.php';
            if (!is_array($config)) {
                abj404_logPhpFallback('early-boot', '[' . $code . '] Shared runtime configuration must return an array.');
                return null;
            }
            $code = 'SHARED_RUNTIME_BOOT_FAILED';
            $runtime = Runtime::boot($config);
            ABJ404_Solution_GuardedHooks::containBundle('ABJ404_Solution_Vendor\\');
        } catch (Throwable $cause) {
            abj404_logPhpFallback('early-boot', '[' . $code . '] Shared runtime unavailable ('
                . get_class($cause) . ' code ' . $cause->getCode() . '). Check the installed runtime files.');
        }

        return $runtime;
    }

    /**
     * Put the bundle's generated autoloader behind the same rule as the plugin's own: no class of the incoming release
     * joins a request once the files have been replaced (ABJ404_Solution_ReleaseBoundary).
     *
     * @param mixed $loader What the generated autoload file returned; not a loader when it was required before.
     */
    private static function stopBundleLoadingAfterAReplacement($loader): void {
        if (!is_object($loader) || !method_exists($loader, 'loadClass') || !method_exists($loader, 'unregister')) {
            return;
        }
        $loader->unregister();
        spl_autoload_register(static function (string $class) use ($loader): void {
            // Registered ahead of everyone else's autoloaders: other plugins' classes cost only this comparison.
            if (strncmp($class, 'ABJ404_Solution_Vendor\\', strlen('ABJ404_Solution_Vendor\\')) === 0
                    && !ABJ404_Solution_ReleaseBoundary::replaced()) {
                $loader->loadClass($class);
            }
        }, true, true);
    }

    /**
     * Whether the shared bundle is loaded in this request: its generated
     * autoloader was required, and the runtime class and the request reader
     * (which the lean registrar's gates ask about first) both resolve.
     *
     * The bundle is a required part of the plugin: request input, capture and
     * the phase timeline are built on it. A missing or unloadable bundle keeps
     * the plugin out of the request, so the entry point shows the degraded page
     * that names the file to restore. Whether the runtime class resolves is not
     * enough on its own: includes/classmap.php also lists every bundle class so
     * that a request that booted on the release before the bundle can load one,
     * which makes the class resolvable with no generated autoloader at all. A
     * malformed runtime config is different: the bundle still loads, only the
     * runtime is absent, and the plugin boots.
     */
    public static function bundleLoaded(): bool {
        self::get();
        return self::$autoloaderLoaded && class_exists(Runtime::class) && class_exists(RequestInput::class);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SharedRuntime::class);
}
