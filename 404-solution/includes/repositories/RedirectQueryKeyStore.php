<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Projects normalized sources in the comparison charset, ranks matching
 * projections, and fills the query order key in the reconcile window. Owned
 * writes use the same projections for a source or status change.
 *
 * @phpstan-import-type QueryIdentity from ABJ404_Solution_RedirectQueryIdentity
 * @phpstan-type StoredQuerySource array{id:int,status:int,urlHex:string,mode:?string,modeHex:?string,key:?string,identity:?QueryIdentity}
 */
final class ABJ404_Solution_RedirectQueryKeyStore {

    /**
     * Project all spellings in one scalar SELECT. Values are bound in the
     * connection charset, exactly as they are for the literal lookup.
     * @param list<string> $urls
     * @return array{identities: list<QueryIdentity|null>, last_error: string}
     */
    public static function projectUrls(ABJ404_Solution_DatabaseCore $dbCore, array $urls): array {
        $columns = array();
        $params = array();
        foreach ($urls as $i => $url) {
            $columns[] = self::projectionColumns('%s', '_' . $i);
            $params[] = $url;
            $params[] = $url;
        }
        $read = ABJ404_Solution_DatabaseReadResultValidator::confirm($dbCore->queryAndGetResults(
            'SELECT ' . implode(', ', $columns), array('query_params' => $params)
        ), 'Redirect query projection');
        $row = $read['rows'][0] ?? null;
        if (!is_array($row)) {
            return array('identities' => array(), 'last_error' => $read['last_error'] ?: 'Redirect query projection returned no source.');
        }
        $identities = array();
        foreach (array_keys($urls) as $i) {
            $exact = $row['query_source_' . $i] ?? null;
            $folded = $row['query_source_folded_' . $i] ?? null;
            if (!is_string($exact) || !is_string($folded)) {
                return array('identities' => array(), 'last_error' => 'Redirect query projection returned an invalid source.');
            }
            $identities[] = ABJ404_Solution_RedirectQueryIdentity::fromProjections($exact, $folded);
        }
        return array('identities' => $identities, 'last_error' => '');
    }

    public static function projectionColumns(string $source, string $suffix = ''): string {
        // A request spanning an update may hold the released StoredValueMatch,
        // whose projection methods are private. Use the same SQL expressions here.
        $converted = 'CONVERT(' . $source . ' USING ' . ABJ404_Solution_DatabaseEngineProfile::comparisonCharset() . ')';
        return 'CAST(' . $converted . ' AS BINARY) AS query_source' . $suffix
            . ', CAST(LOWER(' . $converted . ') AS BINARY) AS query_source_folded' . $suffix;
    }

    /**
     * The winner keeps its lookup-only columns, so a caller reading in pages can
     * rank it again against the next page.
     *
     * @param list<QueryIdentity|null> $identities Pairs of lookup spelling and slash twin.
     * @param array<int, mixed> $rows Candidate rows in descending timestamp order.
     * @return array<string, mixed>
     */
    public static function bestMatchingRow(array $identities, array $rows): array {
        $candidates = self::currentQueryOrderCandidates($rows);
        foreach (array_chunk($identities, 2) as list($requested, $twin)) {
            $exactTwin = $caseOnly = null;
            $foldedSpellings = array($requested['folded'] ?? null, $twin['folded'] ?? null);
            foreach ($candidates as $candidate) {
                $current = $candidate['identity'];
                if (!in_array($current['folded'], $foldedSpellings, true)) {
                    continue;
                }
                if ($current['exact'] === ($requested['exact'] ?? null)) {
                    return $candidate['row'];
                }
                if ($current['exact'] === ($twin['exact'] ?? null)) {
                    $exactTwin = $exactTwin ?? $candidate['row'];
                } else {
                    $caseOnly = $caseOnly ?? $candidate['row'];
                }
            }
            $winner = $exactTwin ?? $caseOnly;
            if ($winner !== null) {
                return $winner;
            }
        }
        return array('id' => 0);
    }

    /**
     * @param array<int, mixed> $rows
     * @return list<array{identity: QueryIdentity, row: array<string, mixed>}>
     */
    private static function currentQueryOrderCandidates(array $rows): array {
        $candidates = array();
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['query_source'] ?? null) || !is_string($row['query_source_folded'] ?? null)) {
                continue;
            }
            $current = ABJ404_Solution_RedirectQueryIdentity::fromProjections($row['query_source'], $row['query_source_folded']);
            if ($current !== null) {
                $candidates[] = array('identity' => $current, 'row' => $row);
            }
        }
        return $candidates;
    }

    /** @return array{key: string|null, last_error: string} */
    public static function keyForWrite(ABJ404_Solution_DatabaseCore $dbCore, string $url, int $status, ?string $mode): array {
        if (!ABJ404_Solution_RedirectQueryIdentity::isEligible($status, $mode)
            || !ABJ404_Solution_RedirectQueryIdentity::hasMultipleGroups($url)) {
            return array('key' => null, 'last_error' => '');
        }
        $read = self::projectUrls($dbCore, array($url));
        return array('key' => $read['identities'][0]['key'] ?? null, 'last_error' => $read['last_error']);
    }

    /**
     * Use the stored source's bytes for status-only changes. The connection's
     * text result charset may be narrower than the URL column's charset.
     * @param array<string, mixed> $row
     * @return array{sql: string, params: list<string>, last_error: string}
     */
    public static function statusAssignment(ABJ404_Solution_DatabaseCore $dbCore, array $row, int $status): array {
        $assignment = array('sql' => '', 'params' => array(), 'last_error' => '');
        if (!array_key_exists('query_order_key', $row)) {
            return $assignment;
        }
        $assignment['sql'] = ', query_order_key = NULL';
        $url = $row['url'] ?? null;
        if (!ABJ404_Solution_RedirectQueryIdentity::isEligible($status, ABJ404_Solution_QueryStringHelper::storedQueryMode($row))
            || !is_string($url) || !ABJ404_Solution_RedirectQueryIdentity::hasMultipleGroups($url)) {
            return $assignment;
        }
        $id = ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1);
        if ($id === null) {
            $assignment['last_error'] = 'Stored redirect has an invalid ID.';
            return $assignment;
        }
        $hasMode = array_key_exists('query_mode', $row);
        $query = self::storedSourceSelect('{wp_abj404_redirects}', $hasMode) . ' WHERE r.id = %d';
        $read = ABJ404_Solution_DatabaseReadResultValidator::confirm($dbCore->queryAndGetResults($query,
            array('query_params' => array($id))), 'Redirect status change query source');
        $current = self::storedSource($read['rows'][0] ?? null);
        if ($current === null) {
            $assignment['last_error'] = $read['last_error'] ?: 'Could not confirm the stored source for a redirect status change.';
            return $assignment;
        }
        if ($current['identity'] !== null && ABJ404_Solution_RedirectQueryIdentity::isEligible($status, $current['mode'])) {
            $guard = self::storedSourceGuard($current, $hasMode);
            $assignment['sql'] = ', query_order_key = CASE WHEN ' . $guard['sql'] . ' THEN UNHEX(%s) ELSE NULL END';
            $assignment['params'] = array_merge($guard['params'], array($current['identity']['key']));
        }
        return $assignment;
    }

    /** @param array<int, int> $ids The existing primary-key reconcile window. */
    public static function reconcile(ABJ404_Solution_DatabaseCore $dbCore, string $table, array $ids, bool $hasMode): bool {
        $idClause = ABJ404_Solution_RedirectsDenormColumnSql::buildIdClauses($ids)['aliased'];
        // allow-unbounded-select: the current reconcile window supplies the bounded ID clause.
        $query = self::storedSourceSelect($table, $hasMode)
            . " WHERE (r.query_order_key IS NOT NULL OR (r.status = %d AND r.url LIKE %s))" . $idClause;
        $read = ABJ404_Solution_DatabaseReadResultValidator::confirm($dbCore->queryAndGetResults($query,
            array('query_params' => array(ABJ404_STATUS_MANUAL, '%?%&%'))), 'Redirect query order reconcile read');
        if ($read['last_error'] !== '') {
            return false;
        }

        $changes = array();
        foreach ($read['rows'] as $row) {
            $source = self::storedSource($row);
            if ($source === null) {
                return false;
            }
            $key = ABJ404_Solution_RedirectQueryIdentity::isEligible($source['status'], $source['mode'])
                ? ($source['identity']['key'] ?? null) : null;
            if ($key !== $source['key']) {
                $changes[] = array('row' => $source, 'key' => $key);
            }
        }
        // The guard binds up to 16 KiB of hex URL bytes per row. Keep each
        // statement within the legacy 1 MiB maximum packet default.
        foreach (array_chunk($changes, 50) as $batch) {
            if (!self::writeReconciledKeys($dbCore, $table, $batch, $hasMode)) {
                return false;
            }
        }
        return true;
    }

    /** @param list<array{row: StoredQuerySource, key: string|null}> $changes */
    private static function writeReconciledKeys(ABJ404_Solution_DatabaseCore $dbCore, string $table, array $changes, bool $hasMode): bool {
        $cases = $caseParams = $guards = $guardParams = array();
        foreach ($changes as $change) {
            $row = $change['row'];
            $id = $row['id'];
            $key = $change['key'];
            $cases[] = 'WHEN %d THEN ' . ($key === null ? 'NULL' : 'UNHEX(%s)');
            $caseParams[] = $id;
            if ($key !== null) {
                $caseParams[] = $key;
            }
            $guard = self::storedSourceGuard($row, $hasMode);
            $guards[] = '(id = %d AND status = %d AND ' . $guard['sql'] . ')';
            $guardParams[] = $id;
            $guardParams[] = $row['status'];
            foreach ($guard['params'] as $param) {
                $guardParams[] = $param;
            }
        }
        $query = 'UPDATE `' . $table . '` SET query_order_key = CASE id ' . implode(' ', $cases)
            . ' END WHERE ' . implode(' OR ', $guards);
        return ABJ404_Solution_DatabaseMutationResultValidator::confirms($dbCore->queryAndGetResults(
            $query, array('query_params' => array_merge($caseParams, $guardParams))
        ));
    }

    private static function storedSourceSelect(string $table, bool $hasMode): string {
        $mode = $hasMode ? ', r.query_mode, HEX(r.query_mode) AS query_mode_hex' : '';
        return 'SELECT r.id, r.status, HEX(r.query_order_key) AS query_order_key_hex, HEX(r.url) AS query_source_hex, '
            . self::projectionColumns('r.url') . $mode . ' FROM `' . $table . '` r';
    }

    /**
     * @param mixed $row
     * @return StoredQuerySource|null
     */
    private static function storedSource($row): ?array {
        if (!is_array($row)) {
            return null;
        }
        $id = ABJ404_Solution_ExactInteger::read($row['id'] ?? null, 1);
        $status = ABJ404_Solution_ExactInteger::read($row['status'] ?? null, PHP_INT_MIN);
        $urlHex = $row['query_source_hex'] ?? null;
        $exact = $row['query_source'] ?? null;
        $folded = $row['query_source_folded'] ?? null;
        if ($id === null || $status === null || !is_string($urlHex) || !is_string($exact) || !is_string($folded)) {
            return null;
        }
        $key = $row['query_order_key_hex'] ?? null;
        $modeHex = $row['query_mode_hex'] ?? null;
        return array('id' => $id, 'status' => $status, 'urlHex' => $urlHex,
            'mode' => ABJ404_Solution_QueryStringHelper::storedQueryMode($row),
            'modeHex' => is_string($modeHex) ? $modeHex : null, 'key' => is_string($key) ? strtolower($key) : null,
            'identity' => ABJ404_Solution_RedirectQueryIdentity::fromProjections($exact, $folded));
    }

    /**
     * Compare hex snapshots to preserve every original column byte over a
     * connection with a narrower charset. Guard query mode as well as the source.
     * @param StoredQuerySource $row
     * @return array{sql: string, params: list<string>}
     */
    private static function storedSourceGuard(array $row, bool $hasMode): array {
        $sql = ABJ404_Solution_StoredValueMatch::equals('HEX(url)', '%s');
        $params = array($row['urlHex']);
        if ($hasMode) {
            if ($row['modeHex'] === null) {
                $sql .= ' AND query_mode IS NULL';
            } else {
                $sql .= ' AND ' . ABJ404_Solution_StoredValueMatch::equals('HEX(query_mode)', '%s');
                $params[] = $row['modeHex'];
            }
        }
        return array('sql' => $sql, 'params' => $params);
    }
}
