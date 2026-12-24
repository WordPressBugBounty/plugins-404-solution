<?php
/** Read and delete the options and transients a plugin owns, on the current site or in a network. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;

/** @internal */
final class StoredOptions
{
    private const PAGE = 100;

    private Runner $runner;
    private NameAliasGuard $aliases;

    public function __construct(Runner $runner)
    {
        $this->runner = $runner;
        $this->aliases = new NameAliasGuard($runner);
    }

    /** Return the owned option names that exist in the current site or the given network. */
    public function options(array $inventory, ?int $networkId = null): array
    {
        global $wpdb;
        [$table, $column, $scope] = self::optionLocation($networkId);
        $names = array_merge($inventory['names'], $inventory['last'] ?? []);
        $match = [];
        if ($names !== []) {
            $match[] = CheckedSql::inList($column, $names);
        }
        foreach ($inventory['prefixes'] as $prefix) {
            $match[] = CheckedSql::nameLike($column, $wpdb->esc_like($prefix) . '%');
        }
        if ($match === []) {
            return [];
        }
        $criteria = $scope . '(' . implode(' OR ', $match) . ')';
        $result = [];
        $after = '';
        do {
            $cursor = CheckedSql::nameAfter($column, $after);
            // Page on stored bytes, while handing WordPress a lossless name in its connection charset.
            $page = $this->runner->rows('options.preflight', CheckedSql::forServer("SELECT DISTINCT CAST($column AS BINARY) AS stored_cursor,"
                . " CASE WHEN CAST(CONVERT($column USING utf8mb4) AS BINARY)"
                . " = CAST(CONVERT(CAST($column AS CHAR) USING utf8mb4) AS BINARY)"
                . " THEN CAST(CAST($column AS CHAR) AS BINARY) END AS stored_name FROM $table"
                . " WHERE $criteria AND $cursor ORDER BY stored_cursor LIMIT " . self::PAGE), CheckedSql::PRIMARY);
            foreach ($page as $row) {
                $name = $row['stored_name'];
                if ($name === null) {
                    throw UninstallFailure::storageRefused('options.name_encoding');
                }
                if (OwnedNames::owns($name, $names, $inventory)) {
                    $result[] = $name;
                }
                $after = (string) $row['stored_cursor'];
            }
        } while (count($page) === self::PAGE);
        return $result;
    }

    /** Delete options through WordPress for cache invalidation and check the primary rows directly. */
    public function deleteOptions(array $names, ?int $networkId = null): void
    {
        foreach (array_chunk($names, self::PAGE) as $page) {
            $this->aliases->refuse(self::optionLocation($networkId), $page, 'options.' . $page[0]);
            foreach ($page as $name) {
                $deleted = $this->runner->call('options.' . $name, static fn () => $networkId === null
                    ? \delete_option($name) : \delete_network_option($networkId, $name));
                if (!$deleted) {
                    $this->verifyOptions([$name], $networkId);
                }
            }
            $this->verifyOptions($page, $networkId);
        }
    }

    /** Find the transient names stored in options, including orphan timeout rows. */
    public function transientNames(array $inventory): array
    {
        $names = $inventory['names'];
        foreach (['_transient_', '_transient_timeout_'] as $storagePrefix) {
            $sweep = [
                'names' => [],
                'prefixes' => array_map(static fn (string $prefix): string => $storagePrefix . $prefix, $inventory['prefixes']),
                'exclude' => array_map(static fn (string $prefix): string => $storagePrefix . $prefix, $inventory['exclude']),
            ];
            foreach ($this->options($sweep) as $option) {
                $names[] = substr($option, strlen($storagePrefix));
            }
        }
        return array_values(array_unique($names));
    }

    /** Clear cache-backed transients and any rows left from database-backed storage. */
    public function deleteTransients(array $names): void
    {
        foreach (array_chunk($names, self::PAGE) as $page) {
            $rows = array_merge(
                array_map(static fn (string $name): string => '_transient_' . $name, $page),
                array_map(static fn (string $name): string => '_transient_timeout_' . $name, $page)
            );
            if (!\wp_using_ext_object_cache()) {
                $this->aliases->refuse(self::optionLocation(null), $rows, 'transients.' . $page[0]);
            }
            foreach ($page as $name) {
                // Core removes either the cache entry or the option, depending on the current cache backend.
                $this->runner->call('transients.' . $name, static fn () => \delete_transient($name));
                if (\wp_using_ext_object_cache()) {
                    \wp_cache_get($name, 'transient', true, $found);
                    if ($found) {
                        throw UninstallFailure::storageRefused(\esc_html('transients.' . $name));
                    }
                }
            }
            // A failed SQL call already stops the phase. Remove any rows left after a cache change or interrupted delete.
            $existing = $this->options(['names' => $rows, 'prefixes' => [], 'exclude' => []]);
            $this->deleteOptions($existing);
        }
    }

    private function verifyOptions(array $names, ?int $networkId): void
    {
        [$table, $column, $scope] = self::optionLocation($networkId);
        $where = $scope . CheckedSql::exactInList($column, $names);
        $row = $this->runner->row('options.verify', "SELECT COUNT(*) AS remaining FROM $table WHERE $where", CheckedSql::PRIMARY);
        if (!CheckedSql::noneRemain($row)) {
            throw UninstallFailure::storageRefused(\esc_html('options.' . $names[0]));
        }
    }

    private static function optionLocation(?int $networkId): array
    {
        return $networkId === null
            ? [CheckedSql::coreTable('options'), 'option_name', '']
            : [CheckedSql::coreTable('sitemeta'), 'meta_key', 'site_id = ' . $networkId . ' AND '];
    }
}
