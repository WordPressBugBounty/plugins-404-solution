<?php
/** Checked WordPress storage operations for an explicitly owned inventory. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\ServerInteger;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;

/** @internal */
final class UninstallStore
{
    private const PAGE = 100;
    private const PRIMARY = ['primary' => true];

    private Runner $runner;
    private string $tablePrefix;

    public function __construct(Runner $runner, string $tablePrefix)
    {
        $this->runner = $runner;
        $this->tablePrefix = $tablePrefix;
    }

    /** Scope an API call so statements it issues are checked too. */
    public function call(string $key, callable $operation)
    {
        return $this->runner->call($key, $operation);
    }

    /** Return the owned option names that exist in the current site or the given network. */
    public function options(array $inventory, ?int $networkId = null): array
    {
        global $wpdb;
        [$table, $column, $scope] = self::optionLocation($networkId);
        $names = array_merge($inventory['names'], $inventory['last'] ?? []);
        $match = [];
        if ($names !== []) {
            $match[] = self::inList($column, $names);
        }
        foreach ($inventory['prefixes'] as $prefix) {
            $match[] = self::nameLike($column, $wpdb->esc_like($prefix) . '%');
        }
        if ($match === []) {
            return [];
        }
        $criteria = $scope . '(' . implode(' OR ', $match) . ')';
        $result = [];
        $after = '';
        do {
            $cursor = self::nameAfter($column, $after);
            // Page on stored bytes, while handing WordPress a lossless name in its connection charset.
            $page = $this->runner->rows('options.preflight', "SELECT DISTINCT CAST($column AS BINARY) AS stored_cursor,"
                . " CASE WHEN CAST(CONVERT($column USING utf8mb4) AS BINARY)"
                . " = CAST(CONVERT(CAST($column AS CHAR) USING utf8mb4) AS BINARY)"
                . " THEN CAST(CAST($column AS CHAR) AS BINARY) END AS stored_name FROM $table"
                . " WHERE $criteria AND $cursor ORDER BY stored_cursor LIMIT " . self::PAGE, self::PRIMARY);
            foreach ($page as $row) {
                $name = $row['stored_name'];
                if ($name === null) {
                    throw self::refused('options.name_encoding');
                }
                if (self::owns($name, $names, $inventory)) {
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
            $this->refuseNameAliases(self::optionLocation($networkId), $page, 'options.' . $page[0]);
            foreach ($page as $name) {
                $deleted = $this->call('options.' . $name, static fn () => $networkId === null
                    ? \delete_option($name) : \delete_network_option($networkId, $name));
                if (!$deleted) {
                    $this->verifyOptions([$name], $networkId);
                }
            }
            $this->verifyOptions($page, $networkId);
        }
    }

    /** Clear all scheduled instances of one hook, regardless of argument list. */
    public function deleteCron(string $hook): void
    {
        $key = 'cron.' . $hook;
        $this->call($key, static fn () => \wp_unschedule_hook($hook));
        $table = self::coreTable('options');
        $raw = $this->runner->value($key, "SELECT option_value FROM $table WHERE option_name = 'cron'", self::PRIMARY);
        if ($raw === null) {
            return;
        }
        $events = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($events)) {
            throw self::refused(\esc_html($key));
        }
        foreach ($events as $entry) {
            if (is_array($entry) && array_key_exists($hook, $entry)) {
                throw self::refused(\esc_html($key));
            }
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
                $this->refuseNameAliases(self::optionLocation(null), $rows, 'transients.' . $page[0]);
            }
            foreach ($page as $name) {
                // Core removes either the cache entry or the option, depending on the current cache backend.
                $this->call('transients.' . $name, static fn () => \delete_transient($name));
                if (\wp_using_ext_object_cache()) {
                    \wp_cache_get($name, 'transient', true, $found);
                    if ($found) {
                        throw self::refused(\esc_html('transients.' . $name));
                    }
                }
            }
            // A failed SQL call already stops the phase. Remove any rows left after a cache change or interrupted delete.
            $existing = $this->options(['names' => $rows, 'prefixes' => [], 'exclude' => []]);
            $this->deleteOptions($existing);
        }
    }

    /** Resolve owned site tables as suffix => physical table name. */
    public function tables(string $sitePrefix, array $inventory, bool $includeMissing = false): array
    {
        global $wpdb;
        self::identifier($sitePrefix);
        $exact = array_map(static fn (string $suffix): string => $sitePrefix . $suffix, $inventory['names']);
        if ($includeMissing || $exact === []) {
            $found = $exact;
        } else {
            $found = $this->runner->column('tables.preflight', 'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND ' . self::inList('BINARY TABLE_NAME', $exact), self::PRIMARY);
        }
        foreach ($inventory['prefixes'] as $prefix) {
            $like = $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($sitePrefix . $prefix) . '%');
            $found = array_merge($found, $this->runner->column('tables.prefix.' . $prefix, $like, self::PRIMARY));
        }
        $tables = [];
        foreach ($found as $table) {
            $suffix = substr($table, strlen($sitePrefix));
            if (strpos($table, $sitePrefix) === 0 && self::owns($suffix, $inventory['names'], $inventory)) {
                self::identifier($table);
                $tables[$suffix] = $table;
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
            $this->runner->write('tables.' . $table, 'DROP TABLE IF EXISTS ' . self::identifier($table));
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
        self::identifier($base);
        $physicalBase = RuntimeConfig::physicalTablePrefix($this->tablePrefix, $base);
        $sql = $wpdb->prepare(
            'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND (TABLE_NAME LIKE %s OR TABLE_NAME LIKE %s)',
            $wpdb->esc_like($base) . '%',
            $wpdb->esc_like($physicalBase) . '%'
        );
        $names = $this->runner->column('tables.deleted_sites', $sql, self::PRIMARY);
        $present = array_fill_keys(array_map('strtolower', $names), true);
        $result = [];
        foreach ($names as $table) {
            if (strpos($table, $physicalBase) !== 0
                || !preg_match('~^([1-9][0-9]*)_(.+)$~D', substr($table, strlen($physicalBase)), $parts)) {
                continue;
            }
            [, $site, $suffix] = $parts;
            if (!isset($live[$site]) && !isset($present[strtolower($base . $site . '_options')])
                && self::owns($suffix, $inventory['names'], $inventory)) {
                self::identifier($table);
                $result[] = $table;
            }
        }
        return $result;
    }

    /** Inspect owned posts by type and configured metadata before the first durable deletion. */
    public function posts(array $posts): array
    {
        if ($posts['types'] === []) {
            return [];
        }
        $table = self::coreTable('posts');
        $where = self::exactInList('post_type', $posts['types']) . self::postMetaConditions($posts['meta']);
        return $this->runner->column('posts.preflight', "SELECT p.ID FROM $table p WHERE $where", self::PRIMARY);
    }

    /** Keep per-post and revision deletes on WordPress's cache-aware path. */
    public function deletePosts(array $ids, array $posts): void
    {
        global $wpdb;
        // The statements below name the table through WordPress's own property; refuse an unsafe name before they run.
        $table = self::coreTable('posts');
        $meta = $ids === [] ? '' : self::postMetaConditions($posts['meta']);
        foreach ($ids as $id) {
            $id = (int) $id;
            $type = $this->runner->value('posts.type.' . $id,
                $wpdb->prepare("SELECT post_type FROM `{$wpdb->posts}` WHERE ID = %d", $id), self::PRIMARY);
            if ($type === null) {
                continue;
            }
            if (!in_array($type, $posts['types'], true)) {
                throw self::refused(\esc_html('posts.type.' . $id));
            }
            if ($meta !== '' && $this->runner->value('posts.meta.' . $id,
                "SELECT 1 FROM $table p WHERE p.ID = $id$meta", self::PRIMARY) === null) {
                throw self::refused(\esc_html('posts.meta.' . $id));
            }
            $revisions = $this->runner->column('posts.revisions.' . $id,
                $wpdb->prepare("SELECT ID FROM `{$wpdb->posts}` WHERE post_parent = %d AND post_type = 'revision'", $id), self::PRIMARY);
            // Core can proceed to the parent after a revision delete fails. Keep the parent for a retry.
            foreach ($revisions as $revision) {
                $revision = (int) $revision;
                $this->call('posts.revision.' . $revision, static fn () => \wp_delete_post_revision($revision));
                $this->verifyPost($revision);
            }
            $this->call('posts.' . $id, static function () use ($id) {
                \clean_post_cache($id);
                return \wp_delete_post($id, true);
            });
            $this->verifyPost($id);
        }
    }

    /** Use the same exact metadata conditions for preflight and before deleting. */
    private static function postMetaConditions(array $pairs): string
    {
        if ($pairs === []) {
            return '';
        }
        $table = self::coreTable('postmeta');
        $conditions = '';
        foreach ($pairs as $key => $value) {
            $conditions .= " AND EXISTS (SELECT 1 FROM $table m WHERE m.post_id = p.ID AND "
                . self::exactInList('meta_key', [$key]) . ' AND ' . self::exactInList('meta_value', [$value]) . ')';
        }
        return $conditions;
    }

    /** Return existing install-wide user meta keys. */
    public function userMeta(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $table = self::coreTable('usermeta');
        return $this->runner->column('userMeta.preflight', "SELECT DISTINCT CAST(CAST(meta_key AS CHAR) AS BINARY) AS stored_name FROM $table WHERE "
            . self::exactInList('meta_key', $keys), self::PRIMARY);
    }

    /** Invalidate affected users' metadata caches through WordPress and check the primary rows. */
    public function deleteUserMeta(array $keys): void
    {
        foreach ($keys as $key) {
            $this->refuseNameAliases([self::coreTable('usermeta'), 'meta_key', ''], [$key], 'userMeta.' . $key);
            $this->call('userMeta.' . $key, static fn () => \delete_metadata('user', 0, \wp_slash($key), '', true));
            if ($this->userMeta([$key]) !== []) {
                throw self::refused(\esc_html('userMeta.' . $key));
            }
        }
    }

    private function verifyOptions(array $names, ?int $networkId): void
    {
        [$table, $column, $scope] = self::optionLocation($networkId);
        $where = $scope . self::exactInList($column, $names);
        $row = $this->runner->row('options.verify', "SELECT COUNT(*) AS remaining FROM $table WHERE $where", self::PRIMARY);
        if (!self::noneRemain($row)) {
            throw self::refused(\esc_html('options.' . $names[0]));
        }
    }

    /** WordPress uses the column collation for its by-name deletes. Refuse a scope that includes foreign names. */
    private function refuseNameAliases(array $location, array $names, string $key): void
    {
        [$table, $column, $scope] = $location;
        $matches = self::inList($column, $column === 'option_name' ? array_map('trim', $names) : $names);
        $owned = self::exactInList($column, $names);
        $alias = $this->runner->value($key, "SELECT 1 FROM $table WHERE $scope$matches AND NOT ($owned) LIMIT 1", self::PRIMARY);
        if ($alias !== null) {
            throw self::refused(\esc_html($key));
        }
    }

    private function verifyPost(int $id): void
    {
        $posts = self::coreTable('posts');
        $meta = self::coreTable('postmeta');
        $row = $this->runner->row('posts.verify.' . $id, "SELECT (SELECT COUNT(*) FROM $posts WHERE ID = $id)"
            . " + (SELECT COUNT(*) FROM $meta WHERE post_id = $id) AS remaining", self::PRIMARY);
        if (!self::noneRemain($row)) {
            throw self::refused(\esc_html('posts.' . $id));
        }
    }

    /**
     * Whether a remaining-row count is MySQL's own zero. A cast would read a float 0.0 as zero and report rows the
     * database never counted as cleared.
     */
    private static function noneRemain(?array $row): bool
    {
        return ServerInteger::exact($row['remaining'] ?? null) === '0';
    }

    private static function optionLocation(?int $networkId): array
    {
        return $networkId === null
            ? [self::coreTable('options'), 'option_name', '']
            : [self::coreTable('sitemeta'), 'meta_key', 'site_id = ' . $networkId . ' AND '];
    }

    private static function owns(string $name, array $exact, array $inventory): bool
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

    /**
     * Find candidates using the column's collation, or compare validated ASCII table identifiers.
     * Names travel as `_utf8mb4 X'..'` literals: a literal is coercible and takes the column's collation, while a
     * CAST(.. AS CHAR) result carries the connection collation and fails with error 1267 on MariaDB 11.4 and later
     * when that differs from the table's (utf8mb4_uca1400_ai_ci against utf8mb4_unicode_ci).
     * Keep the prepared statements and placeholder lists literal for WordPress 5.0 and the release SQL check.
     */
    private static function inList(string $column, array $values): string
    {
        global $wpdb;
        switch ($column) {
            case 'option_name':
                return $wpdb->prepare('option_name IN ('
                    . implode(', ', array_fill(0, count($values), '_utf8mb4 X%s')) . ')', array_map('bin2hex', $values));
            case 'meta_key':
                return $wpdb->prepare('meta_key IN ('
                    . implode(', ', array_fill(0, count($values), '_utf8mb4 X%s')) . ')', array_map('bin2hex', $values));
            case 'BINARY TABLE_NAME':
                return $wpdb->prepare('BINARY TABLE_NAME IN (' . implode(', ', array_fill(0, count($values), '%s')) . ')', $values);
        }
        throw self::refused('sql.column');
    }

    /** Compare text byte for byte after converting both operands to the same charset. */
    private static function exactInList(string $column, array $values): string
    {
        global $wpdb;
        // ASCII transport avoids wpdb's table-level text check changing a literal on mixed-charset tables.
        $hex = array_map('bin2hex', $values);
        switch ($column) {
            case 'option_name':
                return $wpdb->prepare('CAST(CONVERT(option_name USING utf8mb4) AS BINARY) IN ('
                    . implode(', ', array_fill(0, count($hex), 'CAST(CONVERT(CAST(UNHEX(%s) AS CHAR) USING utf8mb4) AS BINARY)')) . ')', $hex);
            case 'meta_key':
                return $wpdb->prepare('CAST(CONVERT(meta_key USING utf8mb4) AS BINARY) IN ('
                    . implode(', ', array_fill(0, count($hex), 'CAST(CONVERT(CAST(UNHEX(%s) AS CHAR) USING utf8mb4) AS BINARY)')) . ')', $hex);
            case 'meta_value':
                return $wpdb->prepare('CAST(CONVERT(meta_value USING utf8mb4) AS BINARY) IN ('
                    . implode(', ', array_fill(0, count($hex), 'CAST(CONVERT(CAST(UNHEX(%s) AS CHAR) USING utf8mb4) AS BINARY)')) . ')', $hex);
            case 'post_type':
                return $wpdb->prepare('CAST(CONVERT(post_type USING utf8mb4) AS BINARY) IN ('
                    . implode(', ', array_fill(0, count($hex), 'CAST(CONVERT(CAST(UNHEX(%s) AS CHAR) USING utf8mb4) AS BINARY)')) . ')', $hex);
        }
        throw self::refused('sql.column');
    }

    /** Match an option name column against a LIKE pattern, with one fixed statement per column. */
    private static function nameLike(string $column, string $pattern): string
    {
        global $wpdb;
        switch ($column) {
            case 'option_name':
                return $wpdb->prepare('option_name LIKE _utf8mb4 X%s', bin2hex($pattern));
            case 'meta_key':
                return $wpdb->prepare('meta_key LIKE _utf8mb4 X%s', bin2hex($pattern));
        }
        throw self::refused('sql.column');
    }

    /** Page past the stored bytes without interpreting them as connection text. */
    private static function nameAfter(string $column, string $cursor): string
    {
        global $wpdb;
        switch ($column) {
            case 'option_name':
                return $wpdb->prepare('CAST(option_name AS BINARY) > UNHEX(%s)', bin2hex($cursor));
            case 'meta_key':
                return $wpdb->prepare('CAST(meta_key AS BINARY) > UNHEX(%s)', bin2hex($cursor));
        }
        throw self::refused('sql.column');
    }

    private static function coreTable(string $property): string
    {
        global $wpdb;
        return self::identifier((string) $wpdb->{$property});
    }

    private static function identifier(string $table): string
    {
        if (preg_match('~\A[A-Za-z0-9_]+\z~', $table) !== 1) {
            throw self::refused('tables.identifier');
        }
        return chr(96) . $table . chr(96);
    }

    private static function refused(string $key): PackageError
    {
        return new PackageError('UNINSTALL_DELETE_FAILED', \esc_html($key), 'WordPress storage could not be cleared safely.',
            'Check the stored item and write access before retrying uninstall.');
    }
}
