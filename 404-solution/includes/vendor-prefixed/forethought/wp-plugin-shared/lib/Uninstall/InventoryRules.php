<?php
/** The shape rules every declared uninstall inventory entry is checked against. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;

/** @internal */
final class InventoryRules
{
    public const SWEEP_PREFIX_PATTERN = '~\A[A-Za-z0-9_]{5,}_\z~';

    /** Refuse any key outside the allowed list. */
    public static function keys(array $config, array $allowed, string $path): void
    {
        if (array_diff_key($config, array_fill_keys($allowed, true)) !== []) {
            throw self::invalid(\esc_html($path), 'Remove unrecognized configuration keys.');
        }
    }

    /** One named section with its defaults filled in, refusing keys it does not declare. */
    public static function section(array $config, string $name, array $defaults): array
    {
        $value = self::optional($config, $name, []);
        if (!is_array($value)) {
            throw self::invalid(\esc_html('uninstall.' . $name), 'Supply a configuration array.');
        }
        self::keys($value, array_keys($defaults), 'uninstall.' . $name);
        return $value + $defaults;
    }

    /** @param mixed $default @return mixed */
    public static function optional(array $config, string $key, $default)
    {
        return array_key_exists($key, $config) ? $config[$key] : $default;
    }

    /** @param mixed $value @return list<string> */
    public static function nameList($value, string $path, ?string $pattern = null): array
    {
        if (!is_array($value) || array_values($value) !== $value) {
            throw self::invalid(\esc_html($path), 'Supply a list of names.');
        }
        foreach ($value as $name) {
            if (!self::validName($name, $pattern)) {
                throw self::invalid(\esc_html($path), 'Use valid nonempty names. Sweep prefixes need at least six characters and a trailing underscore.');
            }
        }
        return array_values(array_unique($value));
    }

    /** @param mixed $value @return list<string> */
    public static function namespacePrefixes($value, string $path): array
    {
        $prefixes = self::nameList($value, $path);
        $roots = [];
        foreach ($prefixes as $prefix) {
            if (self::validName($prefix, self::SWEEP_PREFIX_PATTERN)) {
                $roots[$prefix] = substr($prefix, 0, -1);
            }
        }
        foreach ($prefixes as $prefix) {
            if (isset($roots[$prefix])) {
                continue;
            }
            if (self::validName($prefix, '~\A[A-Za-z0-9]+\z~')) {
                foreach ($roots as $root) {
                    if (strlen($prefix) > strlen($root) && strpos($prefix, $root) === 0) {
                        continue 2;
                    }
                }
            }
            throw self::invalid(\esc_html($path), 'Use a prefix ending in an underscore or an alphanumeric stem extending a declared root.');
        }
        return $prefixes;
    }

    /** @param mixed $value */
    public static function identity($value): array
    {
        if (!is_array($value)) {
            throw self::invalid('uninstall.identity', 'Supply the current and retired plugin identities.');
        }
        self::keys($value, ['mainFiles', 'textDomains', 'match'], 'uninstall.identity');
        foreach (['mainFiles' => '~\A[A-Za-z0-9_.-]+\.php\z~', 'textDomains' => '~\A[A-Za-z0-9_-]+\z~'] as $key => $pattern) {
            $names = self::nameList($value[$key] ?? null, 'uninstall.identity.' . $key, $pattern);
            if ($names === []) {
                throw self::invalid(\esc_html('uninstall.identity.' . $key), 'Supply at least one identity.');
            }
            $value[$key] = $names;
        }
        $value += ['match' => 'both'];
        if (!in_array($value['match'], ['both', 'either'], true)) {
            throw self::invalid('uninstall.identity.match', 'Use both or either.');
        }
        return $value;
    }

    public static function steps(array $config): array
    {
        $section = self::section($config, 'steps', ['beforeSite' => [], 'network' => []]);
        foreach ($section as $name => $steps) {
            if (!is_array($steps) || array_values($steps) !== $steps) {
                throw self::invalid(\esc_html('uninstall.steps.' . $name), 'Supply a list of callables.');
            }
            foreach ($steps as $step) {
                if (!is_callable($step)) {
                    throw self::invalid(\esc_html('uninstall.steps.' . $name), 'Supply a list of callables.');
                }
            }
        }
        return $section;
    }

    /** @param mixed $value */
    public static function validName($value, ?string $pattern = null): bool
    {
        return is_string($value) && $value !== '' && trim($value) === $value && strpos($value, "\0") === false
            && ($pattern === null || preg_match($pattern, $value) === 1);
    }

    public static function invalid(string $path, string $hint): ConfigError
    {
        return new ConfigError('UNINSTALL_CONFIG_INVALID', \esc_html($path), 'Uninstall configuration is invalid.', \esc_html($hint));
    }
}
