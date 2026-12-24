<?php
/** Decide whether a stored name belongs to a declared inventory of names and prefixes. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

/** @internal */
final class OwnedNames
{
    /** An exact name, or a name under an owned prefix and outside every exclusion. */
    public static function owns(string $name, array $exact, array $inventory): bool
    {
        return in_array($name, $exact, true)
            || (self::startsWithOne($name, $inventory['prefixes']) && !self::startsWithOne($name, $inventory['exclude']));
    }

    private static function startsWithOne(string $name, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (strpos($name, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }
}
