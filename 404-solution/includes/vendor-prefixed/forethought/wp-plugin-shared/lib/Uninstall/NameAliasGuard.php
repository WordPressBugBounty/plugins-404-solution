<?php
/** Refuse a by-name delete that WordPress's column collation would widen to names the plugin does not own. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;

/** @internal */
final class NameAliasGuard
{
    private Runner $runner;

    public function __construct(Runner $runner)
    {
        $this->runner = $runner;
    }

    /**
     * WordPress uses the column collation for its by-name deletes. Refuse a scope that includes foreign names.
     *
     * @param array{0: string, 1: string, 2: string} $location Quoted table, name column and extra WHERE prefix.
     */
    public function refuse(array $location, array $names, string $key): void
    {
        [$table, $column, $scope] = $location;
        $matches = CheckedSql::inList($column, $column === 'option_name' ? array_map('trim', $names) : $names);
        $owned = CheckedSql::exactInList($column, $names);
        $alias = $this->runner->value($key, "SELECT 1 FROM $table WHERE $scope$matches AND NOT ($owned) LIMIT 1", CheckedSql::PRIMARY);
        if ($alias !== null) {
            throw UninstallFailure::storageRefused(\esc_html($key));
        }
    }
}
