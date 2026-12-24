<?php
/** Resolve, enumerate and drop the database tables a plugin owns, for one site or for removed sites. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use Closure;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Engine;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;

/** @internal */
final class OwnedTables
{
    private Runner $runner;
    private string $tablePrefix;

    public function __construct(Runner $runner, string $tablePrefix)
    {
        $this->runner = $runner;
        $this->tablePrefix = $tablePrefix;
    }

    /** Resolve owned site tables as suffix => physical table name. */
    public function tables(string $sitePrefix, array $inventory, bool $includeMissing = false): array
    {
        global $wpdb;
        CheckedSql::identifier($sitePrefix);
        if ($inventory['names'] === [] && $inventory['prefixes'] === []) {
            return [];
        }
        $exact = array_map(static fn (string $suffix): string => $sitePrefix . $suffix, $inventory['names']);
        if ($includeMissing || $exact === []) {
            $found = $exact;
        } else {
            $found = $this->runner->column('tables.preflight', 'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND ' . CheckedSql::inList('TABLE_NAME', $exact), CheckedSql::PRIMARY);
        }
        foreach ($inventory['prefixes'] as $prefix) {
            $like = $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($sitePrefix . $prefix) . '%');
            $found = array_merge($found, $this->runner->column('tables.prefix.' . $prefix, $like, CheckedSql::PRIMARY));
        }
        // An exact-only WordPress drop list already has the configured names and does not consult the catalog.
        $normalize = $includeMissing && $inventory['prefixes'] === []
            ? static fn (string $name): string => $name
            : $this->tableNameNormalizer();
        $prefixKey = $normalize($sitePrefix);
        $owned = self::tableInventoryKeys($inventory, $normalize);
        $categoryKeys = $includeMissing ? [] : self::tableCategoryKeys($inventory['categoryOf'] ?? [], $normalize);
        $tables = [];
        foreach ($found as $table) {
            $tableKey = $normalize($table);
            $suffix = substr($tableKey, strlen($prefixKey));
            if (strpos($tableKey, $prefixKey) === 0 && OwnedNames::owns($suffix, $owned['names'], $owned)) {
                CheckedSql::identifier($table);
                $tables[$categoryKeys[$suffix] ?? $suffix] = $table;
            }
        }
        return $tables;
    }

    /** Resolve the physical prefix for the plugin's tables on the current or requested site. */
    public function sitePrefix(?int $siteId = null): string
    {
        global $wpdb;
        $prefix = $siteId === null ? (string) $wpdb->prefix : $wpdb->get_blog_prefix($siteId);
        return RuntimeConfig::physicalTablePrefix($this->tablePrefix, $prefix);
    }

    /** Drop previously resolved, checked table names. */
    public function deleteTables(array $tables): void
    {
        foreach ($tables as $table) {
            $this->runner->write('tables.' . $table, 'DROP TABLE IF EXISTS ' . CheckedSql::identifier($table));
        }
    }

    /** Find plugin tables of removed subsites without crossing into another WordPress install. */
    public function deletedSiteTables(array $inventory, array $live): array
    {
        if ($inventory['names'] === [] && $inventory['prefixes'] === []) {
            return [];
        }
        global $wpdb;
        $base = (string) $wpdb->base_prefix;
        CheckedSql::identifier($base);
        $physicalBase = RuntimeConfig::physicalTablePrefix($this->tablePrefix, $base);
        $sql = $wpdb->prepare(
            'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND (TABLE_NAME LIKE %s OR TABLE_NAME LIKE %s)',
            $wpdb->esc_like($base) . '%',
            $wpdb->esc_like($physicalBase) . '%'
        );
        $names = $this->runner->column('tables.deleted_sites', $sql, CheckedSql::PRIMARY);
        $normalize = $this->tableNameNormalizer();
        $baseKey = $normalize($physicalBase);
        $owned = self::tableInventoryKeys($inventory, $normalize);
        // A case variant of a discovered core options table also counts as evidence that the site exists.
        $present = array_fill_keys(array_map([self::class, 'foldTableName'], $names), true);
        $result = [];
        foreach ($names as $table) {
            $tableKey = $normalize($table);
            if (strpos($tableKey, $baseKey) !== 0
                || !preg_match('~^([1-9][0-9]*)_(.+)$~D', substr($tableKey, strlen($baseKey)), $parts)) {
                continue;
            }
            [, $site, $suffix] = $parts;
            if (!isset($live[$site]) && !isset($present[self::foldTableName($base . $site . '_options')])
                && OwnedNames::owns($suffix, $owned['names'], $owned)) {
                CheckedSql::identifier($table);
                $result[] = $table;
            }
        }
        return $result;
    }

    /** Use the server's identifier case rules for comparison keys, keeping the original names for DDL. */
    private function tableNameNormalizer(): Closure
    {
        try {
            $mode = Engine::tableNameCase($this->runner);
        } catch (PackageError $error) {
            if ($error->getCode() !== 'DATABASE_TABLE_NAME_CASE_UNKNOWN') {
                throw $error;
            }
            throw UninstallFailure::storageRefused('tables.name_case');
        }
        return $mode === '0' ? static fn (string $name): string => $name : Closure::fromCallable([self::class, 'foldTableName']);
    }

    private static function foldTableName(string $name): string
    {
        return strtr($name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    private static function tableInventoryKeys(array $inventory, Closure $normalize): array
    {
        return [
            'names' => array_map($normalize, $inventory['names']),
            'prefixes' => array_map($normalize, $inventory['prefixes']),
            'exclude' => array_map($normalize, $inventory['exclude']),
        ];
    }

    /** Keep category selection keyed by its configured spelling when the catalog uses another spelling. */
    private static function tableCategoryKeys(array $categories, Closure $normalize): array
    {
        $keys = [];
        foreach ($categories as $name => $category) {
            $key = $normalize($name);
            if (isset($keys[$key]) && $categories[$keys[$key]] !== $category) {
                throw UninstallFailure::storageRefused('tables.category_alias');
            }
            $keys[$key] = $name;
        }
        return $keys;
    }
}
