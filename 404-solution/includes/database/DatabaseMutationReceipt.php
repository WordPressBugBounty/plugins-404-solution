<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * What one write reported about itself: the rows it changed and the id it
 * generated, read from the server as ROW_COUNT() and LAST_INSERT_ID().
 *
 * The one owner of the rule for reading a write's receipt. Two places need it:
 * the result harvester, after a write wpdb sent itself but did not record, and
 * the transaction connection, after every write it carries through PREPARE and
 * EXECUTE (wpdb records nothing for EXECUTE). Both must agree on which
 * statements are writes and on when LAST_INSERT_ID() belongs to the statement;
 * when each kept its own copy, the connection recognised only a bare leading
 * keyword and reported 0 rows and no id for a write behind MariaDB's
 * SET STATEMENT timeout wrapper or a leading comment (KD-554).
 *
 * The caller sends QUERY on the write's own session, immediately after the
 * write, and hands the returned row to fromRow().
 */
final class ABJ404_Solution_DatabaseMutationReceipt {

    /**
     * A write: INSERT, UPDATE, DELETE or REPLACE, behind any number of leading
     * comments and SET STATEMENT var=value FOR wrappers. Group 1 is the keyword.
     */
    private const WRITE = '/^\s*(?:(?:\/\*.*?\*\/|(?:--(?=\s)|#)[^\n]*(?:\n|$)'
        . '|SET\s+STATEMENT\s+\w+\s*=\s*\d+(?:\.\d+)?\s+FOR\b)\s*)*(INSERT|UPDATE|DELETE|REPLACE)\b/is';

    /**
     * The previous statement's receipt. The leading comment is deliberate:
     * HyperDB and LudicrousDB send only statements beginning with SELECT to a
     * reader, so this goes to the writer connection that ran the write.
     */
    public const QUERY = '/* 404 Solution: receipt of the previous statement */ '
        . 'SELECT ROW_COUNT() AS row_count, LAST_INSERT_ID() AS insert_id';

    /** @var int */
    private $rowCount;

    /** @var int */
    private $insertId;

    private function __construct(int $rowCount, int $insertId) {
        $this->rowCount = $rowCount;
        $this->insertId = $insertId;
    }

    /**
     * The write keyword of a statement, uppercase, or null when it is not a write.
     *
     * @return 'INSERT'|'UPDATE'|'DELETE'|'REPLACE'|null
     */
    public static function writeCommand(string $sql): ?string {
        $match = array();
        if (preg_match(self::WRITE, $sql, $match) !== 1) {
            return null;
        }
        /** @var 'INSERT'|'UPDATE'|'DELETE'|'REPLACE' $command */
        $command = strtoupper($match[1]);
        return $command;
    }

    /**
     * The receipt of write $sql from the row QUERY returned.
     *
     * LAST_INSERT_ID() is session state that survives statements which
     * generate no id, so it is this statement's id only when the statement
     * inserted rows or assigned it through LAST_INSERT_ID(expr) (the lookup
     * table's ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), which reports
     * the existing row's id with zero changed rows). An INSERT that names an
     * explicit AUTO_INCREMENT value leaves LAST_INSERT_ID() unchanged; no
     * caller reads the insert id of such a statement.
     *
     * @param mixed $row The row QUERY returned, as an associative array.
     * @return self|null Null when $sql is not a write or the row does not hold
     *   two exact non-negative integers (ROW_COUNT() is -1 after a statement
     *   that returned rows): the count is unknown, never 0.
     */
    public static function fromRow(string $sql, $row): ?self {
        $command = self::writeCommand($sql);
        if ($command === null || !is_array($row)) {
            return null;
        }
        $rowCount = ABJ404_Solution_ExactInteger::read($row['row_count'] ?? null, 0);
        $insertId = ABJ404_Solution_ExactInteger::read($row['insert_id'] ?? null, 0);
        if ($rowCount === null || $insertId === null) {
            return null;
        }
        $assignsId = stripos($sql, 'LAST_INSERT_ID(') !== false;
        $inserted = ($command === 'INSERT' || $command === 'REPLACE') && $rowCount > 0;
        return new self($rowCount, $assignsId || $inserted ? $insertId : 0);
    }

    /** The rows the write changed. */
    public function rowCount(): int {
        return $this->rowCount;
    }

    /** The id the write generated or assigned, 0 when it did neither. */
    public function insertId(): int {
        return $this->insertId;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DatabaseMutationReceipt::class);
}
