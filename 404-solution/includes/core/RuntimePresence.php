<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Whether this plugin's files are still on disk for shutdown-time work, and the
 * retirement of its WordPress shutdown callbacks once they are not.
 *
 * PHP shutdown registrations cannot be removed. During plugin uninstall or
 * direct CLI deletion, the shared capture job's callback and every observer
 * registered with it may run after the plugin directory is gone, so observers
 * stay inert unless this says the runtime is present, and nothing here
 * constructs a collaborator that would autoload a deleted file.
 */
final class ABJ404_Solution_RuntimePresence {

    /**
     * Register the retirement of this plugin's shutdown callbacks. It runs at
     * PHP_INT_MIN, ahead of every other plugin shutdown action.
     *
     * @return void
     */
    public static function register(): void {
        ABJ404_Solution_GuardedHooks::addAction('shutdown', array(__CLASS__, 'retireShutdownCallbacksWithoutRuntime'), PHP_INT_MIN, 0);
    }

    /**
     * Whether the plugin runtime is still present for shutdown handling.
     *
     * The uninstall marker identifies this plugin's own teardown. Without it,
     * a direct active-plugin deletion is detected by checking this class file
     * before any service or autoloader work can occur.
     *
     * @return bool
     */
    public static function isAvailable(): bool {
        if (defined('WP_UNINSTALL_PLUGIN') && defined('ABJ404_NAME')
            && WP_UNINSTALL_PLUGIN === ABJ404_NAME) {
            return false;
        }
        clearstatcache(true, __FILE__);
        return is_file(__FILE__);
    }

    /**
     * Drop every WordPress shutdown callback defined in this plugin's files
     * once its runtime is gone (its own uninstall, or `wp plugin delete` of
     * the active plugin).
     *
     * The callbacks are registered in memory while the files are deleted by
     * the same request, so each one that reaches a class not yet autoloaded
     * (a repository, the logger in its own catch block) fatals with exit 255
     * after WordPress reported success. Retiring them here, from the one
     * callback that is already loaded and runs first, covers every current
     * and future shutdown action without a guard in each. Priorities above
     * PHP_INT_MIN only: callbacks at this priority are being iterated now.
     * Nothing happens while the runtime is present.
     *
     * @return void
     */
    public static function retireShutdownCallbacksWithoutRuntime(): void {
        if (self::isAvailable()) {
            return;
        }
        $wpFilter = $GLOBALS['wp_filter'] ?? null;
        $hook = is_array($wpFilter) ? ($wpFilter['shutdown'] ?? null) : null;
        if (!is_object($hook) || !isset($hook->callbacks) || !is_array($hook->callbacks)) {
            return;
        }
        $pluginRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
        foreach ($hook->callbacks as $priority => $entries) {
            if ($priority <= PHP_INT_MIN || !is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                // WordPress builds every entry as array('function' => ..., 'accepted_args' => ...);
                // a shape it does not produce is not ours to retire.
                // WordPress keys the entry by the plugin's own callable, so that is what removes it.
                $callback = is_array($entry) ? ABJ404_Solution_GuardedCallback::unwrap($entry['function'] ?? null) : null;
                if (is_callable($callback) && self::isDefinedUnder($callback, $pluginRoot)) {
                    remove_action('shutdown', $callback, $priority);
                }
            }
        }
    }

    /**
     * Whether a callable's code lives in a file under the given directory.
     * A callable with no inspectable source file (a built-in function) is
     * treated as not ours and left alone.
     *
     * @param callable $callback A WordPress hook callback.
     * @param string $directory Directory path ending in a separator.
     * @return bool
     */
    private static function isDefinedUnder(callable $callback, string $directory): bool {
        $file = (new ReflectionFunction(Closure::fromCallable($callback)))->getFileName();
        return is_string($file) && strncmp($file, $directory, strlen($directory)) === 0;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RuntimePresence::class);
}
