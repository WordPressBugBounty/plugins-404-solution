<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The read-only question "which of this table's shipped indexes does the live
 * table lack or carry in the wrong shape, and in what order should they be
 * repaired?".
 *
 * The three modules of the table-index domain each answer one thing:
 * {@see ABJ404_Solution_TableIndexDefinitions} reads what the engine reports,
 * {@see ABJ404_Solution_IndexDefinitionComparator} says whether two
 * definitions agree, and {@see ABJ404_Solution_TableIndexWriter} issues the
 * DDL. This class is the decision between them: it reads the live table, sets
 * it against the shipped CREATE TABLE statement, and classifies every shipped
 * index as missing, drifted, or none of the plugin's business. It writes
 * nothing, so the repair ({@see ABJ404_Solution_DatabaseUpgradeIndexes}) and
 * the foreground "is there index work pending" question share one
 * classification and cannot disagree about what is missing.
 */
class ABJ404_Solution_IndexRepairPlanner {

    /**
     * Redirect admin-view performance goals, most valuable first. An index
     * named here is repaired ahead of one that is not, so a batch that is cut
     * short, or a race that falls back to one index at a time, has already
     * restored the sorts the admin list depends on.
     */
    private const REPAIR_PRIORITY = array(
        'idx_dest_for_view_id',
        'idx_status_disabled_timestamp_id',
        'idx_status_disabled_url_sort_id',
        'idx_disabled_url_sort_id',
        'idx_status_disabled_dest_sort_id',
        'idx_disabled_dest_sort_id',
        'idx_status_disabled_logshits_id',
        'idx_disabled_logshits_id',
        'idx_status_disabled_last_used_id',
        'idx_disabled_last_used_id',
        'idx_status_disabled_score_id',
        'idx_disabled_score_id',
        'idx_status_disabled',
        'idx_url_disabled_status',
        'idx_canonical_url',
    );

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore Reads the live index and column metadata.
     * @param ABJ404_Solution_Logging $logger
     */
    public function __construct($dbCore, $logger) {
        $this->dbCore = $dbCore;
        $this->logger = $logger;
    }

    /**
     * Compare one table's live indexes with the shipped definition.
     *
     * @param string $tableName
     * @param string $createTableStatementGoal The shipped CREATE TABLE statement for the table.
     * @return array{
     *     goal: array<string, array{name: string, columns: string, unique: bool}>,
     *     missing: list<string>,
     *     drifted: list<string>,
     *     live: array<string, array{columns: array<int, array{column: string, prefix: int|null}>, unique: bool}>,
     *     columns: array<int, string>
     * }|null Null when there is nothing to compare or the schema cannot be read.
     */
    public function plan($tableName, $createTableStatementGoal): ?array {

        // get the indexes.
        // Pattern matches lines starting with "KEY" / "UNIQUE KEY" - handles composite indexes with commas inside parens
        // Indexes: treat the CREATE TABLE SQL as source of truth, and treat the database as truth
        // for what exists (SHOW INDEX). Avoid parsing SHOW CREATE TABLE output, which is vendor/format dependent.
        $goalSpecsByName = ABJ404_Solution_CreateTableIndexParser::fromCreateTableSql($createTableStatementGoal);
        if (empty($goalSpecsByName)) {
            return null;
        }

        // An index is verified by its DEFINITION, never by its name alone. An
        // index can exist under exactly the right name and still be the wrong
        // index: MySQL and MariaDB silently strip a dropped column out of every
        // index that named it and keep the rest, so a table that once ran a
        // build whose DDL predated a column comes back with, say,
        // idx_status_disabled_logshits_id defined as (status, disabled, id).
        // A name-only check called that present and left the admin sort it was
        // built for filesorting the whole table on every load, forever.
        $definitions = new ABJ404_Solution_TableIndexDefinitions($this->dbCore);
        $liveDefinitions = $definitions->readLive($tableName);
        if ($liveDefinitions === null) {
            // Could not read the schema (missing table, denied permission, dead
            // connection). Never treat that as "no indexes exist" -- that would
            // issue DDL against a table we cannot even introspect.
            $this->logger->debugMessage("Skipping the index check on {$tableName}: its index metadata could not be read.");
            return null;
        }

        // Read the columns next to the indexes, not between deciding and acting:
        // both callers need it, and a table whose schema cannot be read is
        // not a table to issue ALTERs against for any reason.
        // The released definitions class (a request that began before an update) cannot list columns: skip this check.
        $existingColumns = method_exists($definitions, 'readColumnNames') // @phpstan-ignore function.alreadyNarrowedType (the released class can be in memory)
            ? $definitions->readColumnNames($tableName) : null;
        if ($existingColumns === null) {
            $this->logger->debugMessage("Skipping the index check on {$tableName}: its column metadata could not be read.");
            return null;
        }

        $missingIndexNames = [];
        $driftedIndexNames = [];
        foreach ($goalSpecsByName as $indexName => $spec) {
            $live = $liveDefinitions[strtolower((string)$indexName)] ?? null;
            if (ABJ404_Solution_IndexDefinitionComparator::signatureOfDdlSpec($spec) === null) {
                // Our OWN SQL template did not parse into a column list this
                // time -- a create*Table.sql truncated mid-write on a host that
                // hit its disk quota, say. There is no goal to compare against
                // and nothing safe to build: adding it would issue an ALTER
                // carrying whatever fragment failed to parse, and rebuilding to
                // it would drop a real index for one.
                $this->logger->debugMessage("Skipping index {$indexName} on {$tableName}: its shipped "
                    . "definition could not be read out of the plugin's own SQL.");
            } else if ($live === null) {
                $missingIndexNames[] = $indexName;
            } else if (!ABJ404_Solution_TableIndexDefinitions::isDescribable($live)) {
                // The index is present but the engine described it in a form we
                // cannot compare (a functional index reports no Column_name; a
                // driver that never reported Non_unique says nothing about its
                // uniqueness). Neither missing nor drifted: creating it would
                // collide with the name that already exists, and rebuilding it
                // would rewrite the table on a difference we never established.
                $this->logger->debugMessage("Leaving index {$indexName} on {$tableName} alone: "
                    . "the engine reports it in a form this version cannot describe.");
            } else if (ABJ404_Solution_IndexDefinitionComparator::isDriftedFromDdlSpec($live, $spec)) {
                $driftedIndexNames[] = $indexName;
            }
        }
        return array(
            'goal' => $goalSpecsByName,
            'missing' => self::inRepairOrder($missingIndexNames),
            'drifted' => self::inRepairOrder($driftedIndexNames),
            'live' => $liveDefinitions,
            'columns' => $existingColumns,
        );
    }

    /**
     * Put redirect admin-view performance goals first in a repair batch. The
     * order is stable, so indexes that share a priority (all the unlisted ones
     * share the last) keep the order the shipped DDL declares them in, which
     * also decides any single-index race fallback.
     *
     * @param list<string> $indexNames
     * @return list<string>
     */
    public static function inRepairOrder(array $indexNames): array {
        if (count($indexNames) < 2) {
            return $indexNames;
        }
        $originalPosition = array();
        foreach ($indexNames as $i => $name) {
            $originalPosition[$name] = $i;
        }
        $priority = array_flip(self::REPAIR_PRIORITY);
        usort($indexNames, function ($a, $b) use ($priority, $originalPosition) {
            $pa = array_key_exists($a, $priority) ? $priority[$a] : 1000;
            $pb = array_key_exists($b, $priority) ? $priority[$b] : 1000;
            if ($pa === $pb) {
                return ($originalPosition[$a] ?? 0) <=> ($originalPosition[$b] ?? 0);
            }
            return $pa <=> $pb;
        });
        return $indexNames;
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_IndexRepairPlanner::class);
}
