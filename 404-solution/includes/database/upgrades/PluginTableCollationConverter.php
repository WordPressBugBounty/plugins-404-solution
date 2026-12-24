<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Converts one plugin table to a target charset and collation.
 *
 * The drift repair ({@see ABJ404_Solution_DatabaseUpgradeCollationDrift}) decides WHICH tables are off the
 * target and what the target is; this class owns the one table's conversion: the statement, the spelling
 * cache that has to be emptied first, and the retry after dropping the secondary indexes when one cannot hold
 * the wider characters. It names no charset itself: the target comes from
 * {@see ABJ404_Solution_PluginTableCollationPolicy} on every engine (KD-597).
 */
final class ABJ404_Solution_PluginTableCollationConverter {

    /** @var ABJ404_Solution_DatabaseUpgradeCoordinator */
    private $coordinator;

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_ContentRepositoryInterface */
    private $contentRepo;

    /**
     * @param ABJ404_Solution_DatabaseUpgradeCoordinator $coordinator Reached for the index component only when a retry needs it.
     * @param ABJ404_Solution_DatabaseCore $dbCore Deliberately untyped, as in
     *   {@see ABJ404_Solution_DatabaseTableDdlExecutor::__construct()}: test doubles implement the query
     *   interfaces without extending the concrete class.
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_ContentRepositoryInterface $contentRepo
     */
    public function __construct(ABJ404_Solution_DatabaseUpgradeCoordinator $coordinator, $dbCore,
            ABJ404_Solution_Logging $logger, $contentRepo) {
        $this->coordinator = $coordinator;
        $this->dbCore = $dbCore;
        $this->logger = $logger;
        $this->contentRepo = $contentRepo;
    }

    /**
     * Convert one table, dropping its secondary indexes and retrying once when an index cannot hold the
     * wider characters.
     *
     * @param array{table:string,charset:string,collation:string,declarations:array<string,array{collation:string,definition:string}>} $options
     *   The table, the target pair, and the permanent column contracts (explicit column collations such as
     *   the ASCII generation keys, which a plain CONVERT TO would overwrite).
     * @param bool $indexesDropped Shared restoration debt, set before attempting drops.
     * @return bool True when the table converted successfully.
     */
    public function convert(array $options, bool &$indexesDropped): bool {
        $tableName = $options['table'];
        $this->emptySpellingCacheBeforeConversion($tableName);
        $query = $this->conversionSql($options);

        $results = $this->dbCore->queryAndGetResults($query,
            array('ignore_errors' => ABJ404_Solution_DatabaseSchemaErrorTaxonomy::INDEX_TOO_LARGE_TO_WIDEN_MARKERS));
        $lastErr = isset($results['last_error']) && is_scalar($results['last_error']) ? (string)$results['last_error'] : '';
        $querySucceeded = ($results['query_succeeded'] ?? null) === true
            && (!array_key_exists('timed_out', $results) || $results['timed_out'] === false);
        if ($querySucceeded && $lastErr === '') {
            return true;
        }
        if (!$querySucceeded && $lastErr === '') {
            $this->logger->warn("Charset/collation change for $tableName failed without a native error.");
            return false;
        }
        if (!ABJ404_Solution_DatabaseSchemaErrorTaxonomy::isIndexTooLargeToWidenError($lastErr)) {
            $this->logger->warn("Charset/collation change for $tableName failed: " . $lastErr);
            return false;
        }

        $this->logger->warn("Charset/collation change for $tableName failed: $lastErr. Deleting indexes and retrying...");

        // A drop-in may throw after some DDL already committed. Restoration
        // is owed before attempting any potentially partial destructive drop.
        $indexesDropped = true;
        $this->coordinator->indexesUpgrade()->deleteIndexes($tableName);

        $retryResults = $this->dbCore->queryAndGetResults($query);
        $retryLastError = isset($retryResults['last_error']) && is_scalar($retryResults['last_error'])
            ? (string)$retryResults['last_error']
            : '';
        $retrySucceeded = ($retryResults['query_succeeded'] ?? null) === true
            && (!array_key_exists('timed_out', $retryResults) || $retryResults['timed_out'] === false);
        if (!$retrySucceeded || $retryLastError !== '') {
            $this->logger->warn("Charset/collation retry for $tableName failed: " . $retryLastError);
            return false;
        }
        return true;
    }

    /**
     * Empty the spelling cache before its collation changes.
     *
     * Its unique key (url, match_scope) holds one row per spelling under the old
     * collation; under a collation that equates more spellings (any letter case,
     * KD-492) two of them become one key and the conversion fails with a
     * duplicate entry on every repair pass. The rows are suggestions recomputed
     * on the next 404 for that URL, so emptying the cache costs nothing, as when
     * its unique index is added ({@see ABJ404_Solution_DatabaseUpgradeIndexes}).
     */
    private function emptySpellingCacheBeforeConversion(string $tableName): void {
        if (strtolower($tableName) === strtolower($this->dbCore->doTableNameReplacements('{wp_abj404_spelling_cache}'))) {
            $error = $this->contentRepo->deleteSpellingCache();
            if ($error !== '') {
                $this->logger->warn("Could not empty the spelling cache before converting {$tableName}; the "
                    . "conversion may fail on duplicate keys: " . $error);
            }
        }
    }

    /**
     * @param array{table:string,charset:string,collation:string,declarations:array<string,array{collation:string,definition:string}>} $options Permanent column contracts.
     */
    private function conversionSql(array $options): string {
        if (!empty($options['declarations'])) {
            return ABJ404_Solution_DatabaseTableCharacterSetChange::statement($this->dbCore, $options);
        }
        return 'ALTER TABLE ' . $options['table'] . ' CONVERT TO CHARSET ' . $options['charset'] . ' COLLATE ' . $options['collation'];
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PluginTableCollationConverter::class);
}
