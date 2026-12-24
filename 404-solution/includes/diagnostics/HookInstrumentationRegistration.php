<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Stable registry identities for reversible hook instrumentation entries.
 *
 * The instrumenter owns mutation and restoration. This collaborator owns only
 * collision-safe keys for remembering those mutations.
 */
final class ABJ404_Solution_HookInstrumentationRegistration {

    /** @param array-key $priority */
    public static function key(string $hook, $priority, string $id): string {
        return serialize(array($hook, $priority, $id));
    }

    /**
     * @param array-key $priority
     * @param array<array-key, mixed> $existing
     * @param array<array-key, mixed> $result
     */
    public static function markerId(
        string $position,
        string $hook,
        $priority,
        string $id,
        array $existing,
        array $result
    ): string {
        $base = 'abj404-trace-' . $position . '-'
            . substr(hash('sha256', self::key($hook, $priority, $id)), 0, 16);
        $candidate = $base;
        $suffix = 0;
        while (array_key_exists($candidate, $existing) || array_key_exists($candidate, $result)) {
            $suffix++;
            $candidate = $base . '-' . $suffix;
        }
        return $candidate;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_HookInstrumentationRegistration::class);
}
