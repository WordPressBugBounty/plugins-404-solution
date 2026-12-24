<?php
/** Validation of the logical lock name and of the options a hold accepts. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/**
 * Refuses a bad name or option where the caller wrote it, with the same typed error on every path that takes a lock.
 *
 * @internal
 */
final class LockArguments
{
    public static function validateName(string $name): void
    {
        if (preg_match('/^[a-z0-9_.:-]{1,64}$/D', $name) !== 1) {
            throw new PackageError('LOCK_NAME_INVALID', \esc_html($name), 'The logical lock name is invalid.',
                'Use 1 to 64 lowercase letters, digits, underscores, dots, colons or hyphens.');
        }
    }

    /**
     * @return array{int, bool, int, ?string} Wait seconds, whether re-entry borrows, lease lifetime where a lease
     *     excludes, and the SQL expression of a previous release's lock name.
     */
    public static function holdOptions(string $name, array $options): array
    {
        $defaults = ['wait' => 2, 'reentrant' => true, 'ttl' => 120, 'previous' => null];
        if (array_diff_key($options, $defaults) !== []) {
            throw new PackageError('LOCK_OPTION_UNKNOWN', \esc_html($name), 'A named-lock option is unrecognized.',
                'Use only wait, reentrant, ttl and previous.');
        }
        // Passed but unusable is refused: a failed prepare() must not quietly drop the older release's exclusion.
        $given = array_key_exists('previous', $options);
        $options += $defaults;
        // The ttl is checked on every server, so a bad value fails where it is written and not only on a cluster.
        if (!is_int($options['wait']) || $options['wait'] < 0 || $options['wait'] > 10 || !is_bool($options['reentrant'])
            || !is_int($options['ttl']) || $options['ttl'] < 1 || $options['ttl'] > 3600) {
            throw new PackageError('LOCK_OPTION_INVALID', \esc_html($name), 'The wait, reentrant or ttl lock option is invalid.',
                'Use 0 to 10 whole seconds for wait, a boolean for reentrant and 1 to 3600 whole seconds for ttl.');
        }
        $previous = $options['previous'];
        if ($given && (!is_string($previous) || trim($previous) === '')) {
            throw new PackageError('LOCK_OPTION_INVALID', \esc_html($name), 'The previous lock name is not an SQL expression.',
                'Pass the prepared expression that yields the name the published release takes, or omit previous.');
        }
        return [$options['wait'], $options['reentrant'], $options['ttl'], $previous];
    }
}
