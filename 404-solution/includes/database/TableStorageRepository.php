<?php

if (!defined('ABSPATH')) { exit; }

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Native table allocation, private-tablespace checks and optional rebuilds. */
final class ABJ404_Solution_TableStorageRepository {
    public const STATE_OPTION = 'abj404_table_rebuilds';
    private const TABLES = [
        'logsv2' => '{wp_abj404_logsv2}', 'redirects' => '{wp_abj404_redirects}',
        'permalink_cache' => '{wp_abj404_permalink_cache}', 'spelling_cache' => '{wp_abj404_spelling_cache}',
    ];
    private ABJ404_Solution_DatabaseQueryInterface $core;

    public function __construct(ABJ404_Solution_DatabaseQueryInterface $core) { $this->core = $core; }

    /** @return array{engine:string,allocated_bytes:int,free_bytes:int,extent_bytes:int}|null Null means absent. */
    public function metadata(string $table): ?array {
        $name = $this->tableName($table);
        ['stats_expiry' => $statsExpiry, 'extent_bytes' => $extent, 'fixed_page_size' => $fixedPageSize]
            = $this->allocationSettings();
        $refreshStats = $statsExpiry !== null && $statsExpiry > 0;
        if ($refreshStats) {
            $this->query('SET SESSION information_schema_stats_expiry = 0');
        }

        try {
            $result = $this->query('SELECT ENGINE, DATA_LENGTH, INDEX_LENGTH, DATA_FREE, TABLE_COMMENT FROM information_schema.TABLES '
                . 'WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s LIMIT 1', [$name]);
            $row = $this->metadataRow($result);
            if ($row === null) { return null; }
            $data = ABJ404_Solution_ExactInteger::read($row['data_length'] ?? null, 0);
            $index = ABJ404_Solution_ExactInteger::read($row['index_length'] ?? null, 0);
            $free = $this->freeBytes($row, $fixedPageSize);
            if (!is_string($row['engine'] ?? null) || $data === null || $index === null || $free === null) {
                throw new UnexpectedValueException(\esc_html('Unreadable allocation metadata for ' . $table));
            }
            return ['engine' => $row['engine'], 'allocated_bytes' => $data + $index, 'free_bytes' => $free, 'extent_bytes' => $extent];
        } finally {
            if ($refreshStats) {
                $this->query('SET SESSION information_schema_stats_expiry = ' . $statsExpiry);
            }
        }
    }

    /**
     * The server settings that govern an allocation read: how long information_schema caches its statistics
     * (null when the server has no such cache), the extent size free space is released in, and whether the
     * server is old enough to have a fixed page size.
     *
     * @return array{stats_expiry:int|null,extent_bytes:int,fixed_page_size:bool}
     */
    private function allocationSettings(): array {
        $settings = $this->query('SHOW SESSION VARIABLES WHERE Variable_name IN (%s, %s)',
            ['information_schema_stats_expiry', 'innodb_page_size']);
        $values = [];
        for ($offset = 0; ($setting = $this->metadataRow($settings, $offset)) !== null; ++$offset) {
            $variable = $setting['variable_name'] ?? null;
            if (!is_string($variable)) {
                throw new UnexpectedValueException('Unreadable table storage session variable name.');
            }
            $values[strtolower($variable)] = $setting['value'] ?? null;
        }
        $statsExpiry = null;
        if (array_key_exists('information_schema_stats_expiry', $values)) {
            $statsExpiry = ABJ404_Solution_ExactInteger::read($values['information_schema_stats_expiry'], 0);
            if ($statsExpiry === null) {
                throw new UnexpectedValueException('Unreadable information_schema_stats_expiry session variable.');
            }
        }
        // Legacy InnoDB has fixed 16 KiB pages and does not expose a page-size variable.
        $extent = 1048576;
        $fixedPageSize = !array_key_exists('innodb_page_size', $values);
        if (!$fixedPageSize) {
            $pageSize = ABJ404_Solution_ExactInteger::read($values['innodb_page_size'], 1);
            if ($pageSize === null || $pageSize > intdiv(PHP_INT_MAX, 64)) {
                throw new UnexpectedValueException('Unreadable innodb_page_size server variable.');
            }
            $extent = max($extent, $pageSize * 64);
        }
        return ['stats_expiry' => $statsExpiry, 'extent_bytes' => $extent, 'fixed_page_size' => $fixedPageSize];
    }

    /**
     * MySQL 5.0 leaves InnoDB DATA_FREE at 0 and reports the free space as "InnoDB free: N kB" in the comment.
     *
     * @param array<string,mixed> $row
     * @return int|null Null means DATA_FREE was unreadable.
     */
    private function freeBytes(array $row, bool $fixedPageSize): ?int {
        $free = ABJ404_Solution_ExactInteger::read($row['data_free'] ?? null, 0);
        $comment = $row['table_comment'] ?? null;
        if ($fixedPageSize && $free === 0 && ($row['engine'] ?? null) === 'InnoDB' && is_string($comment)
            && preg_match('/(?:^|; )InnoDB free: (\d+) kB$/D', $comment, $matches) === 1) {
            return (int)$matches[1] * 1024;
        }
        return $free;
    }

    /**
     * Identify a private rebuild destination without requiring PROCESS access
     * to the InnoDB dictionary. Explicit shared tablespaces retain their DDL
     * assignment across OPTIMIZE and cannot release a private table file.
     * @param array{engine:string,allocated_bytes:int,free_bytes:int,extent_bytes:int} $metadata
     */
    public function tablespace(string $table, array $metadata): string {
        if (strcasecmp($metadata['engine'], 'InnoDB') !== 0) { return $metadata['engine']; }
        // SHOW answers on every engine; `@@innodb_file_per_table` is an unknown-variable error on MySQL 5.0.
        $setting = $this->query('SHOW VARIABLES WHERE Variable_name = %s', ['innodb_file_per_table']);
        $settingRow = $this->metadataRow($setting) ?? [];
        $enabled = $settingRow['value'] ?? null;
        if (!is_scalar($enabled) || !in_array(strtolower((string)$enabled), ['1', 'on'], true)) {
            return 'file_per_table_off';
        }
        $this->tableName($table);
        $result = $this->query('SHOW CREATE TABLE ' . self::TABLES[$table]);
        $row = $this->metadataRow($result) ?? [];
        $ddl = $row['create table'] ?? null;
        if (!is_string($ddl) || $ddl === '') { return 'unknown_tablespace'; }
        $assignment = ABJ404_Solution_CreateTableOptionsParser::tableTablespace($ddl);
        if ($assignment === null) { return 'unknown_tablespace'; }
        // An ordinary rebuild uses the current file-per-table setting. Named
        // shared spaces retain their assignment across OPTIMIZE.
        return $assignment['name'] !== null && strcasecmp($assignment['name'], 'innodb_file_per_table') !== 0
            ? 'shared_tablespace' : 'single';
    }

    /** Require native OK status, since OPTIMIZE can return errors as rows. */
    public function optimize(string $table): void {
        $this->tableName($table);
        $result = $this->query('OPTIMIZE TABLE ' . self::TABLES[$table]);
        $rows = !empty($result['rows']) ? $result['rows'] : ($result['last_result'] ?? []);
        $ok = false;
        $failures = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $row = array_change_key_case((array)$row, CASE_LOWER);
            $type = isset($row['msg_type']) && is_scalar($row['msg_type']) ? strtolower((string)$row['msg_type']) : '';
            $text = isset($row['msg_text']) && is_scalar($row['msg_text']) ? trim((string)$row['msg_text']) : '';
            if ($type === 'status' && strcasecmp($text, 'OK') === 0) { $ok = true; }
            if ($type === 'error' || $type === 'warning') { $failures[] = $text; }
        }
        if (!$ok || $failures !== []) {
            throw new UnexpectedValueException(\esc_html('OPTIMIZE ' . $table . ': '
                . ($failures !== [] ? implode('; ', $failures) : 'no positive native status')));
        }
    }

    /**
     * Scalar-only, fixed table identities; safe to include in diagnostics.
     * A strict maintenance read refuses malformed cooldown state.
     * @return array<string,array{attempted_at:int,outcome:string}>
     */
    public static function rebuilds(bool $strict = false): array {
        if ($strict) { ABJ404_Solution_OptionCacheInvalidator::site(self::STATE_OPTION); }
        $raw = ABJ404_Solution_OptionShapeRead::arrayValue(self::STATE_OPTION, false);
        if ($raw === false) { return []; }
        if (!is_array($raw) || ($raw['version'] ?? null) !== 1 || !is_array($raw['tables'] ?? null)) {
            if ($strict) { throw new UnexpectedValueException('Table rebuild checkpoint has an unsupported shape or version.'); }
            return [];
        }
        $records = [];
        foreach (array_intersect_key($raw['tables'], self::TABLES) as $table => $record) {
            $time = is_array($record) ? ABJ404_Solution_ExactInteger::read($record['attempted_at'] ?? null, 0) : null;
            $outcome = is_array($record) ? ($record['outcome'] ?? null) : null;
            if ($time === null || !in_array($outcome, ['started', 'ok', 'failed', 'unsupported', 'unchanged'], true)) {
                if ($strict) { throw new UnexpectedValueException(\esc_html('Invalid table rebuild checkpoint for ' . $table)); }
                continue;
            }
            $records[$table] = ['attempted_at' => $time, 'outcome' => $outcome];
        }
        return $records;
    }

    /** @param array{attempted_at:int,outcome:string} $record Callers hold maintenance_pass. */
    public function saveRebuild(string $table, array $record): void {
        $this->tableName($table);
        $records = self::rebuilds(true);
        $records[$table] = $record;
        if (!update_option(self::STATE_OPTION, ['version' => 1, 'tables' => $records], false)) {
            global $wpdb;
            throw new UnexpectedValueException(\esc_html('Table rebuild checkpoint refused for ' . $table . ': '
                . (string)($wpdb->last_error ?? 'option write did not confirm success')));
        }
    }

    private function tableName(string $table): string {
        if (!isset(self::TABLES[$table])) { throw new InvalidArgumentException(\esc_html('Unknown rebuild table: ' . $table)); }
        return $this->core->doTableNameReplacements(self::TABLES[$table]);
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,mixed>|null
     */
    private function metadataRow(array $result, int $offset = 0): ?array {
        $rows = $result['rows'] ?? null;
        if (!is_array($rows)) { throw new UnexpectedValueException('Table metadata result omitted rows.'); }
        $row = $rows[$offset] ?? null;
        if ($row === null) { return null; }
        if (!is_array($row) && !is_object($row)) { throw new UnexpectedValueException('Table metadata row was malformed.'); }
        $lowered = array();
        foreach ((array)$row as $column => $value) {
            if (is_string($column)) {
                $lowered[strtolower($column)] = $value;
            }
        }
        return $lowered;
    }

    /**
     * @param list<mixed> $params
     * @return array<string,mixed>
     */
    private function query(string $sql, array $params = []): array {
        // Single-table metadata and OPTIMIZE are indivisible server operations.
        // The optional reclaim keeps its previous outcome on a refused query.
        $result = $this->core->queryAndGetResults($sql, ['query_params' => $params,
            'timeout' => ABJ404_Solution_StatementTimeout::safetyNet(),
            'log_errors' => false, 'log_too_slow' => false, 'skip_repair' => true]);
        if (($result['query_succeeded'] ?? null) !== true || !empty($result['timed_out']) || !empty($result['last_error'])) {
            $error = isset($result['last_error']) && is_scalar($result['last_error']) ? (string)$result['last_error'] : 'unreadable query result';
            throw new UnexpectedValueException(\esc_html('Table storage query failed: '
                . $error . (!empty($result['timed_out']) ? ' (timed out)' : '')));
        }
        return $result;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_TableStorageRepository::class);
}
