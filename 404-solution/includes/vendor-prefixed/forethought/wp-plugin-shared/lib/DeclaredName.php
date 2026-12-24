<?php
/** Confirm that a plugin callback wrote the WordPress name its configuration declares. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared;

/**
 * The plugin writes every name it claims in WordPress, as a literal that its own release check can read, and the runtime
 * decides when. Cron writes are confirmed by their readback in Cron\EventStore; these confirm the other two shapes.
 *
 * @internal
 */
final class DeclaredName
{
    /** Hand the handler to the plugin's subscription, then confirm WordPress holds it under every declared hook. */
    public static function subscribe(callable $subscribe, array $hooks, callable $handler, string $key): void
    {
        $subscribe($handler);
        foreach ($hooks as $hook) {
            if (\has_action($hook, $handler) === false) {
                self::report($key);
                return;
            }
        }
    }

    /**
     * Confirm the declared option or transient holds what the plugin callback was just given.
     *
     * @param mixed $stored
     * @param mixed $written
     */
    public static function stored($stored, $written, string $key): void
    {
        if ($stored !== $written) {
            self::report($key);
        }
    }

    private static function report(string $key): void
    {
        Diagnostic::write(new PackageError('DECLARED_NAME_NOT_WRITTEN', $key, 'The declared name does not hold what was just written.',
            'Check that the callback writes the declared name and that WordPress can store it.'));
    }
}
