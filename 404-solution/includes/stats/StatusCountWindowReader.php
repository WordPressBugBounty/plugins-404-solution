<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Read a complete status aggregate in adaptive primary-key windows. */
final class ABJ404_Solution_StatusCountWindowReader {
    private const INITIAL_ROWS = 1000;
    private const MAX_ROWS = 5000;
    private const TARGET_SECONDS = 0.5;

    private ABJ404_Solution_DatabaseQueryInterface $dbCore;

    public function __construct(ABJ404_Solution_DatabaseQueryInterface $dbCore) {
        $this->dbCore = $dbCore;
    }

    /**
     * The query binds an exclusive ID cursor and row limit in that order.
     * Only a completed scan returns totals. An interrupted scan leaves cache
     * publication to a later refresh and returns the cause to the coordinator.
     *
     * @return array<string,mixed>
     */
    public function read(string $sql, ?float $deadline): array {
        $clock = ABJ404_Solution_ServiceLocator::clock();
        $safetyNet = ABJ404_Solution_StatementTimeout::safetyNet();
        $deadline = $deadline ?? $clock->nowFloat() + $safetyNet->seconds();
        $cursor = 0;
        $limit = self::INITIAL_ROWS;
        $estimate = 0.0;
        $totals = array();

        while ($clock->nowFloat() + $estimate < $deadline) {
            $timeout = $safetyNet->beforeDeadline($deadline, $clock);
            if ($timeout === null) { break; }
            $result = $this->dbCore->queryAndGetResults($sql, array(
                'query_params' => array($cursor, $limit), 'timeout' => $timeout,
            ));
            $elapsed = $result['elapsed_time'] ?? null;
            $seconds = is_int($elapsed) || is_float($elapsed) ? max(0.001, $elapsed) : self::TARGET_SECONDS;
            if (!empty($result['timed_out']) && $limit > 1) {
                $smallerLimit = intdiv($limit, 2);
                $estimate = $seconds * $smallerLimit / $limit;
                $limit = $smallerLimit;
                continue;
            }
            if (($result['query_succeeded'] ?? false) !== true || !empty($result['last_error']) || !empty($result['timed_out'])) {
                return $result;
            }

            $window = $this->window($result, $cursor, $limit);
            if ($window === null) {
                return $this->failure('Status count window returned unreadable totals or an invalid cursor.');
            }
            foreach ($window['counts'] as $bucket => $count) {
                $totals[$bucket] = ($totals[$bucket] ?? 0) + $count;
            }
            if ($window['rows'] < $limit) {
                return array('rows' => array($totals), 'query_succeeded' => true);
            }
            $cursor = $window['last_id'];
            $nextLimit = max(1, min(self::MAX_ROWS, $limit * 2, (int)floor($limit * self::TARGET_SECONDS / $seconds)));
            $estimate = $seconds * $nextLimit / $limit;
            $limit = $nextLimit;
        }
        return $this->failure('Status count scan ran out of request time before it could publish complete totals.');
    }

    /**
     * @param array<string,mixed> $result
     * @return array{counts:array<string,int>,rows:int,last_id:int}|null
     */
    private function window(array $result, int $cursor, int $limit): ?array {
        $rows = $result['rows'] ?? null;
        $row = is_array($rows) ? ($rows[0] ?? null) : null;
        if (!is_array($row)) { return null; }
        $count = ABJ404_Solution_ExactInteger::read($row['window_rows'] ?? null, 0);
        $lastId = $count === 0 ? $cursor : ABJ404_Solution_ExactInteger::read($row['window_last_id'] ?? null, 1);
        if ($count === null || $count > $limit || $lastId === null || ($count > 0 && $lastId <= $cursor)) {
            return null;
        }
        unset($row['window_rows'], $row['window_last_id']);
        if ($row === array()) { return null; }
        $counts = array();
        foreach ($row as $bucket => $value) {
            $total = ABJ404_Solution_ExactInteger::read($value ?? 0, 0);
            if (!is_string($bucket) || $total === null) { return null; }
            $counts[$bucket] = $total;
        }
        return array('counts' => $counts, 'rows' => $count, 'last_id' => $lastId);
    }

    /** @return array{query_succeeded:false,rows:array{},last_error:string} */
    private function failure(string $reason): array {
        return array('query_succeeded' => false, 'rows' => array(), 'last_error' => $reason);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_StatusCountWindowReader::class);
}
