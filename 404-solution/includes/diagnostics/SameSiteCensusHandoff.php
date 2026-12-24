<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../database/DatabaseMutationFailedException.php';
require_once __DIR__ . '/../database/DatabaseTransactionConnection.php';
require_once __DIR__ . '/../services/OptionCacheInvalidator.php';

/**
 * The durable handoff of one abandoned census row into the stranded-request
 * ledger.
 *
 * Split out of ABJ404_Solution_SameSiteRequestRegistry, which keeps the row
 * store: the names, the writes, the reads and the retirement of in-flight
 * rows. A handoff is a different kind of work. It is one serializable
 * transaction on a pinned native session that renames the stale source row
 * into the pending namespace, appends its account to
 * ABJ404_Solution_StrandedRequestLedger and deletes the pending row, so the
 * evidence is durable before the row that carried it is gone. Its only caller
 * is ABJ404_Solution_SameSiteCensusReaper.
 *
 * The reaper reaches this class through a capability gate during file
 * replacement. The handoff only accepts rows from its own cache namespace.
 *
 * @phpstan-import-type NativeResult from ABJ404_Solution_DatabaseTransactionConnection
 */
final class ABJ404_Solution_SameSiteCensusHandoff {

    /**
     * Atomically hand one stale row to the bounded ledger and remove it.
     *
     * Source rename, ledger append and pending delete all run on one pinned
     * native session. The source name and raw value are checked again under a
     * row lock, and the table engine is proved to be InnoDB before the first
     * mutation. A failed statement or commit is reported as unavailable so a
     * later bounded sweep can retry the unchanged source/pending row.
     *
     * @param array<string,mixed> $entry
     * @return 'recorded'|'already_durable'|'unavailable'
     */
    public static function run(array $entry): string {
        $optionName = isset($entry['option_name']) && is_string($entry['option_name'])
            ? $entry['option_name'] : '';
        $rawValue = isset($entry['raw_value']) && is_string($entry['raw_value'])
            ? $entry['raw_value'] : '';
        $isPending = strpos($optionName, ABJ404_Solution_ExpiringKeyStore::CENSUS_PENDING) === 0;
        if ($rawValue === '' || (!$isPending
                && strpos($optionName, ABJ404_Solution_ExpiringKeyStore::CENSUS_IN_FLIGHT) !== 0)) {
            return 'unavailable';
        }
        $dbCore = self::dbCore();
        if ($dbCore === null || !class_exists('ABJ404_Solution_StrandedRequestLedger')) {
            return 'unavailable';
        }
        global $wpdb;
        if (!is_object($wpdb) || !is_callable(array($wpdb, 'prepare'))) {
            return 'unavailable';
        }
        $table = $dbCore->doTableNameReplacements('{wp_abj404_view_cache}');
        $ledgerTable = $dbCore->doTableNameReplacements('{wp_options}');
        if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1
                || preg_match('/^[A-Za-z0-9_]+$/', $ledgerTable) !== 1) {
            return 'unavailable';
        }
        $pendingName = $isPending
            ? $optionName
            : ABJ404_Solution_ExpiringKeyStore::CENSUS_PENDING . md5($optionName);
        try {
            if (!is_callable(array($dbCore, 'transactionExecutor'))
                    || !is_callable(array('ABJ404_Solution_StrandedRequestLedger', 'recordHandoffInTransaction'))
                    || !is_callable(array('ABJ404_Solution_StrandedRequestLedger', 'reportCommittedHandoff'))) {
                return 'unavailable';
            }
            $executor = $dbCore->transactionExecutor();
            return $executor->runSerializableTransaction(function ($connection) use (
                $entry, $optionName, $rawValue, $pendingName, $isPending, $table, $ledgerTable, $wpdb, $executor
            ): string {
                self::lockExactRow($connection, $wpdb, $table, $ledgerTable, $optionName, $rawValue);
                // Access both tables under the transaction before proving
                // their engines, so a concurrent ALTER cannot invalidate the proof.
                self::requireInnoDb($connection, $wpdb, $table);
                self::requireInnoDb($connection, $wpdb, $ledgerTable);
                if (!$isPending) {
                    $renamed = self::executePrepared($connection, $wpdb,
                        "UPDATE `" . $table . "` SET cache_key = %s "
                            . "WHERE cache_key = %s AND " . ABJ404_Solution_StoredValueMatch::equals('cache_key', '%s') . " "
                            . "AND " . ABJ404_Solution_StoredValueMatch::equals('payload', '%s'),
                        array($pendingName, $optionName, $optionName, $rawValue));
                    if ($renamed['rows_affected'] !== 1) {
                        throw self::mutationFailure('The stale census source row was not renamed.');
                    }
                }

                $status = ABJ404_Solution_StrandedRequestLedger::recordHandoffInTransaction(
                    $connection, $entry, $pendingName, $ledgerTable, $wpdb);
                if ($status === 'unavailable') {
                    throw self::mutationFailure('The stranded-request ledger was not updated.');
                }
                $deleted = self::executePrepared($connection, $wpdb,
                    "DELETE FROM `" . $table . "` WHERE cache_key = %s "
                        . "AND " . ABJ404_Solution_StoredValueMatch::equals('cache_key', '%s') . " "
                        . "AND " . ABJ404_Solution_StoredValueMatch::equals('payload', '%s'),
                    array($pendingName, $pendingName, $rawValue));
                if ($deleted['rows_affected'] !== 1) {
                    throw self::mutationFailure('The pending census handoff was not deleted.');
                }
                if ($status === 'recorded') {
                    $executor->afterCommit(static function () use ($entry): void {
                        ABJ404_Solution_OptionCacheInvalidator::site(ABJ404_Solution_StrandedRequestLedger::OPTION_NAME);
                        ABJ404_Solution_StrandedRequestLedger::reportCommittedHandoff($entry);
                    });
                }
                return $status;
            });
        } catch (Throwable $e) {
            abj404_logPhpFallback('same-site-census-reaper',
                'durable census handoff failed (code ' . $e->getCode() . '): '
                . ($e instanceof ABJ404_Solution_DatabaseMutationFailedException
                    ? ABJ404_Solution_MutationFailure::databaseError($e) : $e->getMessage()));
            return 'unavailable';
        }
    }

    /** A destructive handoff requires a complete, successful SQL envelope. */
    /** @param array<string,mixed> $result */
    private static function querySucceeded(array $result): bool {
        return array_key_exists('query_succeeded', $result)
            && $result['query_succeeded'] === true
            && array_key_exists('last_error', $result)
            && is_string($result['last_error'])
            && $result['last_error'] === ''
            && (!array_key_exists('timed_out', $result) || $result['timed_out'] === false);
    }

    /** @throws ABJ404_Solution_DatabaseMutationFailedException */
    private static function requireInnoDb(
        ABJ404_Solution_DatabaseTransactionConnection $connection,
        object $wpdb,
        string $table
    ): void {
        $status = self::executePrepared($connection, $wpdb,
            'SHOW TABLE STATUS WHERE Name = %s', array($table));
        $rows = $status['rows'];
        if (count($rows) !== 1 || !is_array($rows[0])) {
            throw self::setupFailure('The census handoff table metadata could not be proved.');
        }
        $row = array_change_key_case($rows[0], CASE_LOWER);
        $engine = isset($row['engine']) && is_scalar($row['engine']) ? (string)$row['engine'] : '';
        if (strcasecmp($engine, 'InnoDB') !== 0) {
            throw self::setupFailure('The census handoff requires InnoDB.');
        }
    }

    /** @throws ABJ404_Solution_DatabaseMutationFailedException */
    private static function lockExactRow(
        ABJ404_Solution_DatabaseTransactionConnection $connection,
        object $wpdb,
        string $table,
        string $ledgerTable,
        string $name,
        string $raw
    ): void {
        $result = self::executePrepared($connection, $wpdb,
            "SELECT cache_key AS option_name, payload AS option_value, ledger.option_name AS ledger_key "
                . "FROM `" . $table . "` LEFT JOIN `" . $ledgerTable . "` ledger ON ledger.option_name = %s "
                . "WHERE cache_key = %s AND " . ABJ404_Solution_StoredValueMatch::equals('cache_key', '%s') . " "
                . "AND " . ABJ404_Solution_StoredValueMatch::equals('payload', '%s') . " FOR UPDATE",
            array(ABJ404_Solution_StrandedRequestLedger::OPTION_NAME, $name, $name, $raw));
        if (count($result['rows']) !== 1) {
            throw self::mutationFailure('The census source row changed after it was read.');
        }
        $row = is_array($result['rows'][0])
            ? array_change_key_case($result['rows'][0], CASE_LOWER) : null;
        // The SELECT matched the exact name and value, so the locked row must hand back those same strings.
        if (!is_array($row) || ($row['option_name'] ?? null) !== $name || ($row['option_value'] ?? null) !== $raw) {
            throw self::mutationFailure('The census source row changed after it was read.');
        }
    }

    /**
     * @param object $wpdb WordPress-compatible database envelope.
     * @param array<int,mixed> $params
     * @return NativeResult
     */
    private static function executePrepared(
        ABJ404_Solution_DatabaseTransactionConnection $connection,
        object $wpdb,
        string $sql,
        array $params
    ): array {
        $prepare = array($wpdb, 'prepare');
        if (!is_callable($prepare)) {
            throw self::mutationFailure('The census handoff SQL preparer is unavailable.');
        }
        $prepared = Closure::fromCallable($prepare)($sql, ...$params);
        if (!is_string($prepared) || $prepared === '') {
            throw self::mutationFailure('The census handoff SQL could not be prepared.');
        }
        $result = $connection->execute($prepared);
        if (!self::querySucceeded($result) || !array_key_exists('rows', $result)
                || !is_array($result['rows'])) {
            // Built before the throw: mutationFailure() escapes the message and keeps the raw text beside it.
            $refused = self::mutationFailure($result['last_error'] !== ''
                ? $result['last_error'] : 'The census handoff SQL was refused.');
            throw $refused;
        }
        return $result;
    }

    private static function mutationFailure(string $message): ABJ404_Solution_DatabaseMutationFailedException {
        return ABJ404_Solution_MutationFailure::escaped(
            ABJ404_Solution_DatabaseMutationFailedException::STATEMENT_REFUSED, $message);
    }

    private static function setupFailure(string $message): ABJ404_Solution_DatabaseMutationFailedException {
        return ABJ404_Solution_MutationFailure::escaped(
            ABJ404_Solution_DatabaseMutationFailedException::SETUP_FAILED, $message);
    }

    /**
     * Read straight from the container, as the registry does: the census runs
     * on every in-scope request, so instrumentation must not need the
     * presentation surface loaded in order to read a service.
     *
     * @return ABJ404_Solution_DatabaseQueryInterface|null
     */
    private static function dbCore() {
        if (!class_exists('ABJ404_Solution_ServiceContainer')) {
            return null;
        }
        $dbCore = ABJ404_Solution_ServiceContainer::safeGet('db_core');
        return ($dbCore instanceof ABJ404_Solution_DatabaseQueryInterface) ? $dbCore : null;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SameSiteCensusHandoff::class);
}
