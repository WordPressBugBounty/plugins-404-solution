<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * What the database server's own catalog says about a character set.
 *
 * Today that is one fact, the collation the server uses for a charset when a table names none. It is read
 * from information_schema.CHARACTER_SETS and never derived from the charset's name, because the default is
 * `<charset>_general_ci` for utf8 but `latin1_swedish_ci` for latin1 and `gbk_chinese_ci` for gbk (KD-597).
 *
 * Data access only: whether an answer is usable (belongs to the charset, ignores letter case) is
 * {@see ABJ404_Solution_PluginTableCollationPolicy}'s decision. The reader reports what the server says.
 *
 * @phpstan-import-type QueryOptions from ABJ404_Solution_DatabaseQueryInterface
 */
final class ABJ404_Solution_CharacterSetCatalog {

    /** @var callable(string, QueryOptions): array<string,mixed> */
    private $queryRunner;

    /**
     * @param callable(string, QueryOptions): array<string,mixed> $queryRunner Runs a SQL query through the
     *        plugin's centralized error-handling pipeline (DatabaseCore::queryAndGetResults) and returns its
     *        result array.
     */
    public function __construct(callable $queryRunner) {
        $this->queryRunner = $queryRunner;
    }

    /**
     * The collation the server itself uses for a charset when a table names none.
     *
     * The charset is looked up under both of its spellings
     * ({@see ABJ404_Solution_PluginTableCollationPolicy::charsetSpellings()}), because a modern catalog lists
     * the three-byte unicode charset as utf8mb3 only while WordPress and every pre-5.5.3 engine call it utf8.
     *
     * @param mixed $charset Raw charset name, typically $wpdb->charset.
     * @return string Sanitized default collation name, or '' when the charset is not a usable name, is not in
     *                the catalog, or the catalog could not be read. Never a guess.
     */
    public function defaultCollation($charset): string {
        $spellings = ABJ404_Solution_PluginTableCollationPolicy::charsetSpellings($charset);
        if ($spellings === array()) {
            return '';
        }
        // Both spellings are BOUND by the query runner (`query_params`), after its `{token}` pass.
        $result = ($this->queryRunner)(
            "SELECT DEFAULT_COLLATE_NAME FROM information_schema.CHARACTER_SETS "
            . "WHERE CHARACTER_SET_NAME IN (%s, %s) "
            . "LIMIT 1",
            array('query_params' => $spellings)
        );
        $rows = is_array($result['rows'] ?? null) ? $result['rows'] : array();
        if (empty($rows) || !is_array($rows[0])) {
            return '';
        }
        $row = array_change_key_case($rows[0]);
        return ABJ404_Solution_DatabaseCollationHelper::sanitizeCollationName($row['default_collate_name'] ?? '');
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_CharacterSetCatalog::class);
}
