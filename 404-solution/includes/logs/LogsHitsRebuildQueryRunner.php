<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../database/DatabaseQueryTimeoutException.php';
require_once __DIR__ . '/../database/DatabaseQueryContentionException.php';

/**
 * Runs rollup SQL within the rebuild's remaining request budget and exclusive lease.
 * @internal
 */
final class ABJ404_Solution_LogsHitsRebuildQueryRunner {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;
    /** @var ABJ404_Solution_RebuildHealthState|null */
    private $rebuildHealth;
    /** @var (callable():bool)|null */
    private $leaseRenewer;

    /** @param (callable():bool)|null $leaseRenewer */
    public function __construct(ABJ404_Solution_DatabaseCore $dbCore,
        ?ABJ404_Solution_RebuildHealthState $rebuildHealth, ?callable $leaseRenewer) {
        $this->dbCore = $dbCore;
        $this->rebuildHealth = $rebuildHealth;
        $this->leaseRenewer = $leaseRenewer;
    }

    /**
     * Shared SQL admission for staging, canonical probes and metadata fallbacks.
     * @return array{timeout:ABJ404_Solution_StatementTimeout}
     */
    public function queryAdmissionOptions(ABJ404_Solution_LogsHitsRebuildBudget $budget): array {
        $this->renewLeaseOrThrow();
        return array('timeout' => ABJ404_Solution_RebuildBudgetStatementTimeout::of($budget));
    }

    /**
     * SQL timeout and exclusive-lease boundary shared by every staging unit.
     * @param array<string,mixed> $options
     * @return array{rows:array<mixed>,last_error?:mixed,timed_out?:mixed}
     */
    public function query(string $sql, ABJ404_Solution_LogsHitsRebuildBudget $budget, array $options = array()): array {
        $options = array_merge(array('log_too_slow' => false), $options, $this->queryAdmissionOptions($budget));
        $result = $this->dbCore->queryAndGetResults($sql, $options);
        $this->renewLeaseOrThrow();
        $error = is_string($result['last_error'] ?? null) ? $result['last_error'] : '';
        $failed = $error !== '' || !empty($result['timed_out'])
            || !array_key_exists('query_succeeded', $result) || $result['query_succeeded'] !== true;
        if ($failed && $this->rebuildHealth !== null
            && (strpos($sql, '#phase1Chunk') !== false || strpos($sql, '#phase2Aggregate') !== false)) {
            $this->rebuildHealth->recordHitsChunkFailure();
        }
        // A timeout or a lost lock contest is a yield the coordinator retries, not an error of the generation.
        ABJ404_Solution_DatabaseQueryTimeoutException::throwIfTimedOut($result, 'Logs-hits rebuild SQL');
        ABJ404_Solution_DatabaseQueryContentionException::throwIfContended($error, $this->dbCore->errorClassifier()->taxonomy()->connectivity());
        if ($error !== '') { throw new RuntimeException(esc_html($error)); }
        if ($failed) { throw new RuntimeException('Logs-hits rebuild SQL failed without an error message.'); }
        $rows = $result['rows'] ?? null;
        if (!is_array($rows)) {
            throw new UnexpectedValueException('Logs-hits rebuild SQL returned malformed rows.');
        }
        return array_merge($result, array('rows' => $rows));
    }

    /** Abort before a superseded worker can mutate or publish another unit. */
    public function renewLeaseOrThrow(): void {
        if ($this->leaseRenewer !== null && !(bool)call_user_func($this->leaseRenewer)) {
            throw new RuntimeException('The logs-hits rebuild lost its exclusive lease; preserving replacement ownership.', 409);
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsHitsRebuildQueryRunner::class);
}
