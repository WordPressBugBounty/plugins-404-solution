<?php
/** The names under which the database job stores its state, for the uninstall that removes them. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

/** @internal */
final class StoredStateNames
{
    /** @internal The state transient, plus the per-key names that earlier releases wrote for the current table inventory. */
    public static function uninstallNames(DatabaseSection $config, array $tables): array
    {
        $keys = array_merge(NoticeBoard::stateKeys(), Recovery::stateKeys($tables), [StatementLimits::UNSUPPORTED]);
        return array_merge([$config->stateTransient], array_map(static fn (string $key): string => $config->stateKey . $key, $keys));
    }
}
