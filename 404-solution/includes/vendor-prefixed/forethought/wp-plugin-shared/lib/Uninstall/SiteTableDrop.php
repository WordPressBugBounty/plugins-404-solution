<?php
/** The one registration of the plugin's site-table inventory at core's drop pass, reachable without a booted runtime. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use Throwable;

/**
 * Core asks for the tables a deleted site owns in `wpmu_drop_tables`, from `wp_uninitialize_site()` (WordPress 5.1 and
 * later) and `wpmu_delete_blog()` (5.0). A caller can reach that pass without the plugin having booted: a lean request
 * boots nothing until its own hooks fire, and a direct call of `wp_uninitialize_site()` fires none of them. So the
 * filter cannot wait for `Runtime::boot()`.
 *
 * A plugin registers its slug and a callable that returns its runtime configuration, once, when its main file loads. That
 * costs one array write and one `add_filter()`: the configuration is read, and the database touched, only when core
 * drops a site. `Runtime::boot()` registers the inventory it already built under the same slug, so a booted request
 * neither reads the configuration again nor carries a second callback.
 *
 * The filter is `[SiteTableDrop::class, 'dropTables']` at priority 10 with two arguments. A plugin that contains its
 * callbacks (a guard that answers the first argument when its own files are gone) wraps exactly that registration.
 * Registering the hook anywhere else is rule S15.
 */
final class SiteTableDrop
{
    /** @var array<string, Uninstall|callable(): array> The inventory, or the callable that yields the configuration, by slug. */
    private static array $sources = [];

    /**
     * Register the plugin's site-table inventory for core's drop pass without booting anything.
     *
     * @param string $slug The slug the runtime configuration declares.
     * @param callable(): array $config Returns the same raw array `Runtime::boot()` takes. Called at most once per request,
     *     and only when core drops a site and the inventory was not already built by a boot.
     * @return array{string, string} The registered callback, for a plugin that contains its callbacks.
     */
    public static function register(string $slug, callable $config): array
    {
        // A built inventory is never replaced by the callable that would rebuild it.
        if (!(self::$sources[$slug] ?? null) instanceof Uninstall) {
            self::$sources[$slug] = $config;
        }
        return self::hook();
    }

    /** @internal Boot hands over the inventory it built, which replaces any callable registered earlier for the slug. */
    public static function adopt(Uninstall $uninstall): void
    {
        self::$sources[$uninstall->slug()] = $uninstall;
        self::hook();
    }

    /** @internal Test support: forget what a slug registered, as `Runtime::forgetForTests()` forgets its runtime. */
    public static function forget(string $slug): void
    {
        unset(self::$sources[$slug]);
    }

    /** @internal Test support: the registrations live exactly as long as the hook table they feed, so its reset forgets them. */
    public static function forgetAll(): void
    {
        self::$sources = [];
    }

    /**
     * The `wpmu_drop_tables` callback: core's list plus the tables the deleted site owns, exact names and discovered ones.
     * Site deletion never breaks because of it: anything it cannot resolve leaves core's list as it was.
     *
     * @internal Called by WordPress only.
     * @param mixed $tables The list so far, which an earlier filter may have replaced with anything.
     * @param mixed $siteId The site being dropped.
     * @return mixed
     */
    public static function dropTables($tables, $siteId)
    {
        if (!is_array($tables) || !is_numeric($siteId)) {
            return $tables;
        }
        foreach (array_keys(self::$sources) as $slug) {
            $uninstall = self::resolve($slug, (int) $siteId);
            if ($uninstall !== null) {
                $tables = $uninstall->dropSiteTables($tables, (int) $siteId);
            }
        }
        return $tables;
    }

    /** @return array{string, string} */
    private static function hook(): array
    {
        $callback = [self::class, 'dropTables'];
        // WordPress keys a static callback by its class and method, so a second add_filter() is a no-op there. The
        // lookup keeps the registration once on every runtime that does not.
        if (\has_filter('wpmu_drop_tables', $callback) === false) {
            \add_filter('wpmu_drop_tables', $callback, 10, 2);
        }
        return $callback;
    }

    private static function resolve(string $slug, int $siteId): ?Uninstall
    {
        $source = self::$sources[$slug];
        if ($source instanceof Uninstall) {
            return $source;
        }
        try {
            $config = $source();
            if (!is_array($config) || ($config['slug'] ?? null) !== $slug) {
                throw InventoryRules::invalid('uninstall', 'Return the runtime configuration the plugin registered its slug for.');
            }
            return self::$sources[$slug] = new Uninstall(new UninstallSection(RuntimeConfig::fromArray($config)));
        } catch (Throwable $cause) {
            self::report($cause, $siteId);
            return null;
        }
    }

    private static function report(Throwable $cause, int $siteId): void
    {
        // The failure can be that the package's own classes cannot load (its autoloader or files are missing), and then they
        // cannot report it either. Site deletion still goes on, and the log names the site and the failure's class.
        if (class_exists(Diagnostic::class) && class_exists(UninstallFailure::class)) {
            Diagnostic::write(UninstallFailure::of('UNINSTALL_DELETE_FAILED', 'site.' . $siteId . '.drop_tables', $cause));
            return;
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- the package's classes are unavailable, so the PHP log is the only sink left
        trigger_error(\esc_html('[wp-plugin-shared] UNINSTALL_DELETE_FAILED site.' . $siteId . '.drop_tables ' . get_class($cause)), E_USER_WARNING);
    }
}
