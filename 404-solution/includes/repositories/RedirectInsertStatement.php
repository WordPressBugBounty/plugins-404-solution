<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * SQL and bound values for one redirect insert.
 *
 * Owns the persistence-level distinction between an ordinary insert and the
 * conditional forms used by source-absence evidence capture and automatic
 * redirects. execute() makes those forms atomic with a SERIALIZABLE
 * transaction; a lone INSERT...SELECT is not sufficient under
 * READ COMMITTED isolation.
 *
 * // allow-no-test-found: exercised by RedirectWriteServiceUpdateAtomicityTest
 */
final class ABJ404_Solution_RedirectInsertStatement {

    /** @var string */
    private $sql;

    /** @var array<int, mixed> */
    private $params;

    /** @var 'any'|'manual'|'none' Source admission determines transaction isolation. */
    private $sourceConflictScope;

    /** @var int Live owner row this statement promotes; zero for a new row. */
    private $promotedId;

    /**
     * @param string $sql
     * @param array<int, mixed> $params
     * @param 'any'|'manual'|'none' $sourceConflictScope
     * @param int $promotedId
     */
    private function __construct(string $sql, array $params, string $sourceConflictScope, int $promotedId = 0) {
        $this->sql = $sql;
        $this->params = $params;
        $this->sourceConflictScope = $sourceConflictScope;
        $this->promotedId = $promotedId;
    }

    /**
     * Convert a domain redirect and its database context into a bound statement.
     *
     * @param ABJ404_Solution_RedirectSpec $spec
     * @param array{table: string, sourceUrl: string, timestamp: int, canonicalUrl: string,
     *   liveColumns: ABJ404_Solution_RedirectsLiveColumnSet, sourceConflictScope: 'any'|'manual'|'none', ownershipPredicate?: string,
     *   existingId?: int, queryOrderKey?: string|null, importSourceSpellings?: list<string>} $context
     * @return self
     */
    public static function fromSpec(ABJ404_Solution_RedirectSpec $spec, array $context): self {
        $engine = $spec->getEngine();
        $score = $spec->getScore();
        return self::fromRequest($context + array(
            'status' => $spec->getStatus(), 'type' => $spec->getType(),
            'finalDest' => $spec->getFinalDest(), 'code' => $spec->getCode(),
            'disabled' => $spec->getDisabled(), 'queryMode' => $spec->getQueryMode(),
            'engine' => $engine === null ? null : (string)$engine,
            'score' => $score === null ? null : (float)$score,
        ));
    }

    /**
     * @param array{table: string, sourceUrl: string, status: int|string, type: int|string,
     *        finalDest: string, code: int|string, disabled: int, timestamp: int,
     *        canonicalUrl: string,
     *        engine: string|null, score: float|null, liveColumns: ABJ404_Solution_RedirectsLiveColumnSet,
     *        queryMode?: string|null, sourceConflictScope: 'any'|'manual'|'none', ownershipPredicate?: string,
     *        existingId?: int, queryOrderKey?: string|null, importSourceSpellings?: list<string>} $request
     */
    public static function fromRequest(array $request): self {
        $table = $request['table'];
        $insertData = array(
            'url' => $request['sourceUrl'],
            'status' => $request['status'],
            'type' => $request['type'],
            'final_dest' => $request['finalDest'],
            'code' => $request['code'],
            'disabled' => $request['disabled'],
            'timestamp' => $request['timestamp'],
        );
        $insertFormats = array('url' => '%s', 'status' => '%d', 'type' => '%d', 'final_dest' => '%s',
            'code' => '%d', 'disabled' => '%d', 'timestamp' => '%d');
        $liveColumns = $request['liveColumns'];
        $optionalCandidates = array(array(
            'columnName' => 'canonical_url',
            'value' => $request['canonicalUrl'],
            'format' => '%s',
        ), array(
            'columnName' => 'regex_scope',
            'value' => ABJ404_Solution_RegexScopeKey::classify($request['sourceUrl']),
            'format' => '%s',
        ));
        if ($request['engine'] !== null) {
            $optionalCandidates[] = array(
                'columnName' => 'engine',
                'value' => substr($request['engine'], 0, 64),
                'format' => '%s',
            );
        }
        if ($request['score'] !== null) {
            $optionalCandidates[] = array(
                'columnName' => 'score',
                'value' => round($request['score'], 2),
                'format' => '%f',
            );
        }
        if (($request['queryMode'] ?? null) !== null) {
            $optionalCandidates[] = array('columnName' => 'query_mode', 'value' => $request['queryMode'], 'format' => '%s');
        }
        foreach ($optionalCandidates as $candidate) {
            $presentCandidate = $liveColumns->candidateIfPresent($candidate);
            if ($presentCandidate === null) {
                continue;
            }
            $insertData[$presentCandidate['columnName']] = $presentCandidate['value'];
            $insertFormats[$presentCandidate['columnName']] = $presentCandidate['format'];
        }
        if (array_key_exists('queryOrderKey', $request)) {
            $insertData['query_order_key'] = $request['queryOrderKey'];
            $insertFormats['query_order_key'] = $request['queryOrderKey'] === null ? 'NULL' : 'UNHEX(%s)';
        }

        // Promoting captured evidence preserves its id, hit history and
        // timestamp. The writer holds the same graph lock as ordinary inserts.
        if (($request['existingId'] ?? 0) > 0) {
            unset($insertData['timestamp'], $insertFormats['timestamp']);
            $sets = array();
            foreach ($insertFormats as $column => $format) { $sets[] = '`' . $column . '` = ' . $format; }
            $params = self::boundValues($insertData, $insertFormats);
            $params[] = $request['existingId'];
            return new self('UPDATE `' . $table . '` SET ' . implode(', ', $sets)
                . ' WHERE id = %d AND disabled = 0 AND ' . ($request['ownershipPredicate'] ?? '1=1'), $params, 'none',
                (int)$request['existingId']);
        }

        $sql = "INSERT INTO `" . $table . "` (`" .
            implode('`, `', array_keys($insertData)) . "`) ";
        $params = self::boundValues($insertData, $insertFormats);

        $scope = $request['sourceConflictScope'] ?? 'none';
        $ownership = $request['ownershipPredicate'] ?? '1=1';
        if ($scope !== 'none' || $ownership !== '1=1') {
            // The transaction executor runs this indexed absence check under
            // SERIALIZABLE isolation. Concurrent callers therefore cannot
            // both pass the range check; a retried deadlock loser observes the
            // winner without a UNIQUE(url) constraint, so archived rows can
            // retain the source while the writer admits only one live owner.
            $sql .= "SELECT " . implode(', ', $insertFormats) . " FROM DUAL WHERE ";
            if (isset($request['importSourceSpellings'])) {
                // A match sends this row back to ordinary page ranking and source-owner admission.
                $spellings = array_values(array_unique(array_merge($request['importSourceSpellings'], array($request['sourceUrl']))));
                $placeholders = implode(', ', array_fill(0, count($spellings), '%s'));
                $sql .= 'NOT EXISTS (SELECT 1 FROM `' . $table . '` WHERE url IN (' . $placeholders
                    . ') AND disabled = 0 LIMIT 1) AND ' . $ownership;
                $params = array_merge($params, $spellings);
            } elseif ($scope !== 'none') {
                $sql .= self::sourceConflictPredicate($table, $request['sourceUrl'], $scope, $ownership, $params);
            } else {
                $sql .= $ownership;
            }
        } else {
            $sql .= "VALUES (" . implode(', ', $insertFormats) . ")";
        }

        return new self($sql, $params, $scope);
    }

    /** @param 'any'|'manual' $scope
     *  @param list<mixed> $params */
    private static function sourceConflictPredicate(string $table, string $source, string $scope, string $ownership,
                                                    array &$params): string {
        $sql = 'NOT EXISTS (SELECT 1 FROM `' . $table . '` ';
        if ($scope === 'any') {
            // Evidence asks whether either slash spelling already has a row, ignoring only letter case.
            // IN is the index prefilter. StoredValueMatch keeps the same page the visitor's request finds.
            $twin = ABJ404_Solution_RedirectPageSpelling::trailingSlashTwin($source);
            $sql .= 'WHERE `url` IN (%s, %s) AND ('
                . ABJ404_Solution_StoredValueMatch::equalsIgnoringCase('`url`', '%s') . ' OR '
                . ABJ404_Solution_StoredValueMatch::equalsIgnoringCase('`url`', '%s') . ')';
            array_push($params, $source, $twin, $source, $twin);
        } else {
            $sql .= 'WHERE `url` = %s AND `status` = %d AND `disabled` = 0';
            array_push($params, $source, ABJ404_STATUS_MANUAL);
        }
        return $sql . ' LIMIT 1)' . ($ownership === '1=1' ? '' : ' AND ' . $ownership);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $formats
     * @return list<mixed>
     */
    private static function boundValues(array $data, array $formats): array {
        $params = array();
        foreach ($formats as $column => $format) {
            if ($format !== 'NULL') {
                $params[] = $data[$column];
            }
        }
        return $params;
    }

    /**
     * Execute this insert with the isolation its source-admission predicate needs.
     *
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @return array<string, mixed>
     */
    public function execute(ABJ404_Solution_DatabaseCore $dbCore): array {
        if ($this->sourceConflictScope === 'none') {
            $result = $dbCore->queryAndGetResults($this->sql, array('query_params' => $this->params));
            // Mutable wpdb row/id metadata can survive a refused query. Only
            // its raw receipt authorizes interpreting that metadata as stored.
            if (($result['query_succeeded'] ?? false) !== true) {
                $error = isset($result['last_error']) && is_string($result['last_error'])
                    && $result['last_error'] !== '' ? $result['last_error']
                    : 'Redirect write was not confirmed by the database driver ('
                        . ABJ404_Solution_DatabaseMutationFailedException::STATEMENT_REFUSED . ').';
                $exception = new ABJ404_Solution_DatabaseMutationFailedException(
                    ABJ404_Solution_DatabaseMutationFailedException::STATEMENT_REFUSED,
                    $error, isset($result['cause']) && $result['cause'] instanceof Throwable ? $result['cause'] : null);
                throw $exception;
            }
            return $result;
        }
        return $dbCore->transactionExecutor()->executeSerializableMutation(array(
            'sql' => $this->sql, 'params' => $this->params,
            'description' => $this->sourceConflictScope === 'any'
                ? 'atomically recording source-absent redirect evidence'
                : 'atomically admitting automatic redirect without overriding a manual source',
        ));
    }

    /** @return int|string New ID, zero for an owned no-op, or the database's statement refusal. */
    public function executeImport(ABJ404_Solution_DatabaseCore $dbCore, string $predicate) {
        global $wpdb;
        $result = $dbCore->queryExecutor()->queryMutationOnce($this->sql, $this->params);
        $succeeded = ($result['query_succeeded'] ?? false) === true;
        $affected = $result['query_rows_affected'] ?? null;
        if ($succeeded && $affected === 1) {
            $id = ABJ404_Solution_ExactInteger::read($result['insert_id'], 1);
            if ($id !== null) { return $id; }
        }

        $error = is_string($result['last_error'] ?? null) ? $result['last_error'] : '';
        $connection = $result['query_connection'] ?? null;
        // A routed read on a different connection cannot confirm where the zero-row write ran.
        if (is_object($connection) && ABJ404_Solution_RedirectGraphLock::predicateIsOwned($predicate)
            && ($wpdb->dbh ?? $wpdb->pdo ?? null) === $connection) {
            if ($succeeded && $affected === 0) {
                return 0;
            }
            $connectivity = $dbCore->errorClassifier()->taxonomy()->connectivity();
            if (!$succeeded && $error !== '' && !$connectivity->isTransientConnectionError($error)
                && !$connectivity->isCommandsOutOfSyncError($error)) {
                return $error;
            }
        }
        $unconfirmed = new ABJ404_Solution_DatabaseMutationFailedException(
            ABJ404_Solution_DatabaseMutationFailedException::STATEMENT_REFUSED,
            'The database did not confirm the CSV insert on its owned session. ' . $error
        );
        throw $unconfirmed;
    }

    /**
     * The id this statement stored, read from its execute() result.
     *
     * A promotion's id is the owner it was built for, but only when the
     * guarded UPDATE changed that row. Promotion always changes the status,
     * so zero affected rows means the owner left the live set (trashed,
     * deleted) or the ownership fence failed between admission and write.
     * A conditional INSERT whose absence check failed reports insert_id 0.
     *
     * @param array<string, mixed> $result
     * @return int Zero when nothing was stored.
     */
    public function storedId(array $result): int {
        if ($this->promotedId > 0) {
            return ABJ404_Solution_ExactInteger::readOr($result['rows_affected'] ?? null, 0, 0) > 0
                ? $this->promotedId : 0;
        }
        $insertId = $result['insert_id'] ?? 0;
        return is_scalar($insertId) ? (int)$insertId : 0;
    }

    public function sql(): string {
        return $this->sql;
    }

    /** @return array<int, mixed> */
    public function params(): array {
        return $this->params;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectInsertStatement::class);
}
