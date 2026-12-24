<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/LogsReadResult.php';

/**
 * Bounds one unit of logs-hits work by the log rows it reads, not by id span.
 *
 * Empty id gaps (rows removed by retention) must neither consume many units nor
 * train the next dense range to use an oversized one, so a unit's end is the id of
 * the last of at most `limit` rows that exist, found by a walk of the primary key.
 * Shared by the full pass's preaggregate phase and the tail pass's fold phase.
 */
final class ABJ404_Solution_LogsHitsLogRange {

    private function __construct() {
    }

    /**
     * @param callable(string,array{query_params:array{int,int,int}}):array<string,mixed> $run Executes one statement.
     * @param string $source The `abj404:src=` tag identifying the caller in query logs.
     * @return int The id of the last of the next `limit` log rows within [start, max], or 0 when there are none.
     */
    public static function lastIdOfNextRows(callable $run, string $source, int $start, int $max, int $limit): int {
        // Walk PRIMARY so covering secondary indexes cannot filesort the history.
        $boundary = $run('/* abj404:src=' . $source . ' */ '
            . 'SELECT MAX(id) AS range_end FROM (SELECT id FROM {wp_abj404_logsv2} FORCE INDEX (PRIMARY) WHERE id >= %d AND id <= %d ORDER BY id ASC LIMIT %d) bounded_logs',
            array('query_params' => array($start, $max, $limit)));
        $lastId = (new ABJ404_Solution_LogsReadResult($boundary, 'logs-hits range boundary'))->integerAggregate(true);
        if ($lastId !== 0 && ($lastId < $start || $lastId > $max)) {
            throw new UnexpectedValueException('Logs-hits range boundary is outside its snapshot.');
        }
        return $lastId;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsHitsLogRange::class);
}
