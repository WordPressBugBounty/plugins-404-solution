<?php
/** Load 404 Solution's request-local shared runtime. */

declare(strict_types=1);

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Runtime;

if (!defined('ABSPATH')) {
    exit;
}

/** Resolve the runtime from either the initial boot or an incoming class during an update. */
final class ABJ_404_Solution_SharedRuntime {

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
            require_once $autoload;
            self::$autoloaderLoaded = true;
            $code = 'SHARED_RUNTIME_CONFIG_INVALID';
            $config = require $includes . '/runtime-config.php';
            if (!is_array($config)) {
                abj404_logPhpFallback('early-boot', '[' . $code . '] Shared runtime configuration must return an array.');
                return null;
            }
            $code = 'SHARED_RUNTIME_BOOT_FAILED';
            $runtime = Runtime::boot($config);
        } catch (Throwable $cause) {
            abj404_logPhpFallback('early-boot', '[' . $code . '] Shared runtime unavailable ('
                . get_class($cause) . ' code ' . $cause->getCode() . '). Check the installed runtime files.');
        }

        return $runtime;
    }

    /**
     * Whether the shared bundle is loaded in this request: its generated
     * autoloader was required and the runtime class resolves.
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
        return self::$autoloaderLoaded && class_exists(Runtime::class);
    }
}
