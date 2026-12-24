<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Read-only metadata queries against the database engine and WordPress content.
 *
 * Owns the three "ask the DB what it can do" reads previously inlined in
 * ViewReadService: per-table engine name, MyISAM support flag, and the
 * distinct post-type list from wp_posts. Extracted in the i805 ViewReadService
 * decomposition so the staged view-read service stays focused on its
 * pipeline.
 */
class ABJ404_Solution_DatabaseMetadataReader {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     */
    public function __construct(ABJ404_Solution_DatabaseCore $dbCore) {
        $this->dbCore = $dbCore;
    }

    /**
     * Run the canned selectTableEngines.sql query and return the raw
     * queryAndGetResults envelope (rows + last_error + timed_out).
     *
     * @return array<string, mixed>
     */
    public function getTableEngines(): array {
        $query = ABJ404_Solution_FileSystemService::readFileContents(__DIR__ . "/../sql/selectTableEngines.sql");
        return $this->dbCore->queryAndGetResults($query);
    }

    /**
     * @return bool True if the server reports SUPPORT=YES for MyISAM.
     */
    public function isMyISAMSupported(): bool {
        // MySQL 5.0 has SHOW ENGINES but no information_schema.ENGINES table.
        $result = $this->dbCore->queryAndGetResults('SHOW ENGINES', array('log_errors' => false));
        if (($result['last_error'] ?? '') !== '' || !is_array($result['rows'] ?? null)) {
            return false;
        }
        foreach ($result['rows'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $fields = array_change_key_case($row, CASE_LOWER);
            $engine = $fields['engine'] ?? null;
            if (is_string($engine) && strcasecmp($engine, 'MyISAM') === 0) {
                $support = $fields['support'] ?? null;
                return is_string($support) && strcasecmp($support, 'YES') === 0;
            }
        }
        return false;
    }

    /**
     * @return array<int, string> Distinct post_type values from wp_posts in alphabetical order.
     */
    public function getAllPostTypes(): array {
        // LIMIT 200 bounds the DISTINCT scan on wp_posts (design-audit-2026-06-06 M502 / i309).
        // CPT-heavy ecommerce/learning installs can hold tens of millions of rows; without a
        // LIMIT the admin advanced-settings render forces a full-table read to compute the
        // distinct set. WordPress sites with over 200 distinct post types are pathological, so
        // 200 is well above any legitimate count and keeps the read cheap on large installs.
        $query = "SELECT DISTINCT post_type FROM {wp_posts} order by post_type LIMIT 200";
        $results = $this->dbCore->queryAndGetResults($query);
        $rows = $results['rows'];

        $postType = array();
        if (is_array($rows)) {
            foreach ($rows as $row) {
                array_push($postType, $row['post_type']);
            }
        }
        return $postType;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseMetadataReader::class);
}
