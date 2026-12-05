<?php
/** Validate lock and lease naming configuration. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;

/** @internal */
final class LocksSection
{
    public string $namespace;
    public ?string $leasePrefix;

    /** Validate the optional locks section when it is present. */
    public function __construct(array $config)
    {
        foreach (array_diff_key($config, ['namespace' => true, 'leasePrefix' => true]) as $key => $value) {
            throw new ConfigError('CONFIG_UNKNOWN_KEY', \esc_html('locks.' . $key), 'Locks configuration key is unrecognized.',
                'Remove the key.');
        }
        if (!array_key_exists('namespace', $config)) {
            throw new ConfigError('CONFIG_MISSING_KEY', 'locks.namespace', 'The lock namespace is missing.',
                'Supply this required key.');
        }
        $namespace = $config['namespace'];
        if (!is_string($namespace) || preg_match('/^[a-z0-9_]{1,15}$/D', $namespace) !== 1) {
            throw new ConfigError('CONFIG_INVALID_VALUE', 'locks.namespace', 'The lock namespace is invalid.',
                'Use 1 to 15 lowercase letters, digits or underscores.');
        }
        $prefix = $config['leasePrefix'] ?? null;
        if (array_key_exists('leasePrefix', $config) && (!is_string($prefix) || preg_match('/^[a-z0-9_]{1,64}$/D', $prefix) !== 1)) {
            throw new ConfigError('CONFIG_INVALID_VALUE', 'locks.leasePrefix', 'The lease prefix is invalid.',
                'Use 1 to 64 lowercase letters, digits or underscores.');
        }
        $this->namespace = $namespace;
        $this->leasePrefix = $prefix;
    }
}
