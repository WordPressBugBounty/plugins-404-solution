<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Export and erasure operations on logsv2 rows.
 *
 * Three operations: paginated id-lookup for a username, paginated row-lookup
 * for export, and anonymize-by-ids for erasure. Site operators can also find
 * candidate rows by visitor address. The anonymize path overwrites
 * user_ip with the sentinel string '(Anonymized)' and nulls referrer,
 * requested_url_detail, and username.
 *
 * Extracted from LogsRepository under M201. Consumed by Privacy.php via the
 * LogsRepository facade.
 *
 * @phpstan-import-type QueryOptions from ABJ404_Solution_DatabaseQueryInterface
 */
class ABJ404_Solution_LogsPrivacyService {

    private const EXPORT_COLUMNS = ['id', 'timestamp', 'user_ip', 'referrer', 'requested_url', 'requested_url_detail', 'dest_url'];

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    public function __construct(ABJ404_Solution_DatabaseCore $dbCore) {
        $this->dbCore = $dbCore;
    }

    /**
     * Paginated id-only lookup. Returns logsv2 row ids whose username (via
     * lkup) matches the given value.
     *
     * @param string $lkupValue
     * @param int $page 1-indexed
     * @param int $perPage clamped to [1, 500]
     * @return int[]
     */
    public function getLogsv2IdsForLookupValue($lkupValue, $page = 1, $perPage = 100) {
        $lkupValue = trim($lkupValue);
        if ($lkupValue === '') { return array(); }
        $page = max(1, absint($page));
        $perPage = max(1, min(500, absint($perPage)));
        $offset = ($page - 1) * $perPage;
        $logsTable = $this->dbCore->doTableNameReplacements("{wp_abj404_logsv2}");
        $lookupTable = $this->dbCore->doTableNameReplacements("{wp_abj404_lookup}");
        $sql = "SELECT l.id FROM `{$logsTable}` l INNER JOIN `{$lookupTable}` u ON l.username = u.id WHERE u.lkup_value = %s ORDER BY l.id DESC LIMIT %d OFFSET %d";
        $rows = $this->readRows($sql, array('query_params' => array($lkupValue, $perPage, $offset)), array('id'));
        $ids = array();
        foreach ($rows as $row) {
            $ids[] = absint($row['id'] ?? null);
        }
        return array_values(array_filter($ids));
    }

    /**
     * Paginated row-lookup for export. Fetches a fixed projection of the
     * logsv2 columns relevant to a GDPR export.
     *
     * @param string $lkupValue
     * @param int $page
     * @param int $perPage
     * @return array<int, array<string, mixed>>
     */
    public function getLogsv2RowsForLookupValue($lkupValue, $page = 1, $perPage = 50) {
        $ids = $this->getLogsv2IdsForLookupValue($lkupValue, $page, $perPage);
        if (empty($ids)) { return array(); }
        $logsTable = $this->dbCore->doTableNameReplacements("{wp_abj404_logsv2}");
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $sql = 'SELECT ' . implode(', ', self::EXPORT_COLUMNS)
            . " FROM `{$logsTable}` WHERE id IN ({$placeholders}) ORDER BY id DESC";
        return $this->readRows($sql, array('query_params' => $ids), self::EXPORT_COLUMNS);
    }

    /**
     * Candidate rows for a site operator who has verified a privacy request.
     * @return array<int, array<string, mixed>>
     * @throws RuntimeException If a required read fails or returns unusable data.
     */
    public function getLogsv2RowsForVisitorAddress(string $address, int $page = 1, int $perPage = 50): array {
        $values = ABJ404_Solution_VisitorIpPseudonym::lookupValues($address);
        if ($values === array()) {
            return array();
        }
        $perPage = max(1, min(500, $perPage));
        $offset = (max(1, $page) - 1) * $perPage;
        $logsTable = $this->dbCore->doTableNameReplacements('{wp_abj404_logsv2}');
        $matchesAddress = ABJ404_Solution_StoredValueMatch::isOneOf('user_ip', array_fill(0, count($values), '%s'));
        $sql = 'SELECT ' . implode(', ', self::EXPORT_COLUMNS) . " FROM `{$logsTable}`"
            . ' WHERE ' . $matchesAddress . ' ORDER BY id DESC LIMIT %d OFFSET %d';
        return $this->readRows($sql, array(
            'query_params' => array_merge($values, array($perPage, $offset)),
            'log_errors' => false,
            'log_too_slow' => false,
        ), self::EXPORT_COLUMNS);
    }

    /**
     * @param QueryOptions $options
     * @param list<string> $columns
     * @return array<int, array<string, mixed>>
     * @throws RuntimeException If the database did not complete the read.
     */
    private function readRows(string $sql, array $options, array $columns): array {
        // Repair can turn a missing log table into a successful read of a new, empty table.
        $options['skip_repair'] = true;
        $read = ABJ404_Solution_DatabaseReadResultValidator::confirm(
            $this->dbCore->queryAndGetResults($sql, $options), 'Privacy log read'
        );
        if ($read['last_error'] !== '') {
            throw new RuntimeException('Could not read log rows for the privacy request.');
        }
        $rows = array();
        foreach ($read['rows'] as $candidate) {
            if (!is_array($candidate) || !isset($candidate['id'])) {
                throw new RuntimeException('The privacy lookup returned an unreadable log row.');
            }
            $row = array();
            foreach ($columns as $column) {
                $row[$column] = $candidate[$column] ?? null;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Anonymize logsv2 rows by id (GDPR erasure). Overwrites user_ip with
     * '(Anonymized)' and nulls referrer, requested_url_detail, username.
     *
     * @param int[] $ids
     * @return bool true on success, false on query error
     */
    public function anonymizeLogsv2RowsByIds($ids) {
        if (!is_array($ids) || empty($ids)) { return true; }
        $ids = array_values(array_filter(array_map('absint', $ids)));
        if (empty($ids)) { return true; }
        $logsTable = $this->dbCore->doTableNameReplacements("{wp_abj404_logsv2}");
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $sql = "UPDATE `{$logsTable}` SET user_ip = %s, referrer = NULL, requested_url_detail = NULL, username = NULL WHERE id IN ({$placeholders})";
        $params = array_merge(array('(Anonymized)'), $ids);
        $result = $this->dbCore->queryAndGetResults($sql, array('query_params' => $params));
        if (!empty($result['timed_out']) || (isset($result['last_error']) && $result['last_error'] != '')) { return false; }
        return true;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsPrivacyService::class);
}
