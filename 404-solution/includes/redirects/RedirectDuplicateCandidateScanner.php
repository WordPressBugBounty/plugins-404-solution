<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Read-only discovery of redirect URLs that exist more than once, one bounded primary-key range at a time.
 *
 * The scan cursor is a primary-key boundary fixed by snapshotMaxId(); readRange() advances it across ranges
 * that hold no candidate and stops at the first range that does, so the caller spends a continuation and a
 * durable checkpoint only on work. Nothing here writes: choosing the survivor and deleting the extras belongs
 * to ABJ404_Solution_RedirectDuplicatesRepository, which owns the slice protocol around this scan.
 *
 * @phpstan-type DuplicateScan array{after_id:int,max_id:int}&array<string,mixed>
 * @phpstan-type DuplicateCandidate array{id:int,url:string}
 */
final class ABJ404_Solution_RedirectDuplicateCandidateScanner {

    /** Empty read ranges share one checkpoint without enlarging a destructive slice. */
    private const MAX_SCAN_RANGES_PER_SLICE = 20;

    /** @var ABJ404_Solution_CleanupQuerySession */
    private $querySession;

    public function __construct(ABJ404_Solution_CleanupQuerySession $querySession) {
        $this->querySession = $querySession;
    }

    /**
     * The highest redirect id at the start of a scan, the fixed upper bound of its cursor.
     *
     * @return int|null 0 for an empty table; null when the read failed (the reason is on the query session).
     */
    public function snapshotMaxId(): ?int {
        $result = $this->querySession->query(
            'SELECT id FROM {wp_abj404_redirects} ORDER BY id DESC LIMIT 1',
            array(),
            'duplicate scan snapshot'
        );
        if ($this->querySession->failure() !== '') {
            return null;
        }
        $rows = $result['rows'] ?? null;
        if (!is_array($rows)) {
            $this->querySession->noteFailure('duplicate scan snapshot omitted rows');
            return null;
        }
        if (count($rows) === 0) {
            return 0;
        }
        $row = $rows[0] ?? null;
        $id = is_array($row) ? ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 0) : null;
        if ($id === null) {
            $this->querySession->noteFailure('duplicate scan snapshot omitted a valid id');
            return null;
        }
        return $id;
    }

    /**
     * Read ahead across empty primary-key ranges before spending a continuation
     * and durable checkpoint. Each query still fetches at most 1000 IDs or one
     * candidate batch; the first nonempty candidate range ends the read-ahead.
     * A time budget and range ceiling also bound duplicate-free tables.
     *
     * @param DuplicateScan $scan
     * @param int $batchSize Candidates per read (the slice's normalized batch_size).
     * @return array{scan:DuplicateScan,last_id:int,candidates:list<DuplicateCandidate>}|null Null when a query failed;
     *     the reason is on the query session.
     */
    public function readRange(array $scan, int $batchSize): ?array {
        $deadline = ABJ404_Solution_ServiceLocator::clock()->nowFloat() + 5.0;
        $scanSize = min(1000, $batchSize * 50);
        $urlIndexHint = $this->urlProbeIndexHint();
        for ($range = 0; $range < self::MAX_SCAN_RANGES_PER_SLICE; $range++) {
            $ids = $this->scanIds($scan['after_id'], $scan['max_id'], $scanSize);
            if ($ids === null) { return null; }
            if (count($ids) === 0) {
                return ['scan' => $scan, 'last_id' => $scan['max_id'], 'candidates' => []];
            }
            $lastId = $ids[count($ids) - 1];
            $candidates = $this->duplicateCandidates([
                'after_id' => $scan['after_id'], 'last_id' => $lastId, 'batch_size' => $batchSize,
            ], $urlIndexHint);
            if ($candidates === null) { return null; }
            $result = ['scan' => $scan, 'last_id' => $lastId, 'candidates' => $candidates];
            if (count($candidates) > 0 || $lastId >= $scan['max_id']
                    || ABJ404_Solution_ServiceLocator::clock()->nowFloat() >= $deadline) {
                return $result;
            }
            $scan['after_id'] = $lastId;
        }
        return $result;
    }

    /** Prefer the known URL index despite stale statistics; unreadable metadata stays optional. */
    private function urlProbeIndexHint(): string {
        $definitions = $this->querySession->readIndexDefinitions('{wp_abj404_redirects}');
        $url = $definitions['url'] ?? array();
        $firstColumn = $url['columns'][0] ?? array();
        $prefix = $firstColumn['prefix'] ?? null;
        if (!ABJ404_Solution_TableIndexDefinitions::isDescribable($url)
                || !ABJ404_Solution_TableIndexDefinitions::isOptimizerUsable($url)
                || strtolower($firstColumn['column'] ?? '') !== 'url'
                || ($prefix !== null && $prefix < 190)) {
            return '';
        }
        return ' FORCE INDEX (url)';
    }

    /** @return array<int,int>|null */
    private function scanIds(int $afterId, int $maxId, int $rows): ?array {
        $result = $this->querySession->query(
            'SELECT id FROM {wp_abj404_redirects} FORCE INDEX (PRIMARY) WHERE id > %d AND id <= %d ORDER BY id ASC LIMIT %d',
            array('query_params' => array($afterId, $maxId, $rows)),
            'duplicate scan primary-key range'
        );
        if ($this->querySession->failure() !== '') {
            return null;
        }
        $rows = $result['rows'] ?? null;
        if (!is_array($rows)) {
            $this->querySession->noteFailure('duplicate scan primary-key range omitted rows');
            return null;
        }
        $ids = array();
        $previous = $afterId;
        foreach ($rows as $row) {
            $id = is_array($row) ? ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1) : null;
            if ($id === null || $id <= $previous || $id > $maxId) {
                $this->querySession->noteFailure('duplicate scan primary-key range returned an invalid id');
                return null;
            }
            $ids[] = $id;
            $previous = $id;
        }
        return $ids;
    }

    /**
     * @param array{after_id:int,last_id:int,batch_size:int} $range
     * @return list<DuplicateCandidate>|null
     */
    private function duplicateCandidates(array $range, string $urlIndexHint): ?array {
        // A scalar subquery keeps the URL probe dependent on this bounded PK
        // range. EXISTS can become a hash semijoin that scans the whole inner
        // table before returning even one candidate.
        // allow-unbounded-select: the statement ends with "ORDER BY r.id ASC LIMIT %d" and is also bounded by the PK range (the LIMIT lands in a separate concatenated string than SELECT/FROM)
        $result = $this->querySession->query(
            'SELECT r.id, r.url FROM {wp_abj404_redirects} r '
            . 'FORCE INDEX (PRIMARY) '
            . 'WHERE r.id > %d AND r.id <= %d '
            . sprintf('AND (SELECT duplicate.id FROM {wp_abj404_redirects} duplicate%s WHERE duplicate.url = r.url AND duplicate.id <> r.id LIMIT 1) IS NOT NULL ',
                $urlIndexHint)
            . 'ORDER BY r.id ASC LIMIT %d',
            array('query_params' => array($range['after_id'], $range['last_id'], $range['batch_size'])),
            'duplicate scan candidate range'
        );
        if ($this->querySession->failure() !== '') {
            return null;
        }
        $rows = $result['rows'] ?? null;
        if (!is_array($rows)) {
            $this->querySession->noteFailure('duplicate scan candidate range omitted rows');
            return null;
        }
        return $this->validateCandidates($rows, $range);
    }

    /**
     * Parse candidate boundaries before any survivor lookup or deletion.
     *
     * @param array<mixed> $rows
     * @param array{after_id:int,last_id:int,batch_size:int} $range
     * @return list<DuplicateCandidate>|null
     */
    private function validateCandidates(array $rows, array $range): ?array {
        $candidates = array();
        $candidateAfter = $range['after_id'];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                $this->querySession->noteFailure('duplicate scan candidate range returned a malformed row');
                return null;
            }
            $candidateId = ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1);
            $url = $row['url'] ?? null;
            if ($candidateId === null || $candidateId <= $candidateAfter || $candidateId > $range['last_id']
                    || !is_string($url)) {
                $this->querySession->noteFailure('duplicate scan candidate was malformed or outside its primary-key range');
                return null;
            }
            $candidates[] = array('id' => $candidateId, 'url' => $url);
            $candidateAfter = $candidateId;
        }
        return $candidates;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectDuplicateCandidateScanner::class);
}
