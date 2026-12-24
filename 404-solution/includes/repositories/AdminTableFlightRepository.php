<?php
if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Atomic, blog-local storage for short-lived admin response handoffs.
 * Reads bypass the object cache, including on sites without a persistent cache.
 * Expiry and content occupy one CAS record; cleanup cannot reap a new owner
 * using an older, separately stored timeout.
 * Policy (identity, ownership, expiry and admission) belongs to AdminTableFlight.
 *
 * @phpstan-type FlightRow array{value:string,record:array<string,mixed>}
 * @phpstan-type FlightRecord array<string,mixed>
 * // allow-no-test-found: tests/AdminTableFlightTest.php exercises this store through the authorized AJAX endpoint against a real database.
 */
final class ABJ404_Solution_AdminTableFlightRepository {
    public const PREFIX = 'abj404_table_flight_';
    private const GENERATION_OPTION = self::PREFIX . 'generation';

    /** @var ABJ404_Solution_ExclusiveOptionRow */
    private $rows;

    public function __construct() {
        $this->rows = new ABJ404_Solution_ExclusiveOptionRow();
    }

    /** Read past the object cache so a refresh observes completed mutations. */
    public function generation(): string {
        $value = $this->rows->valueOf(self::GENERATION_OPTION, $error);
        $this->checkStorage('read its mutation generation', $error);
        return $value === '' ? '' : hash('sha256', $value);
    }

    /** Publish one new generation without deleting or waiting on active owners. */
    public function advanceGeneration(): void {
        $now = ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        $value = wp_json_encode(array('version' => 1, 'kind' => 'admin_table_generation',
            'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null,
            'token' => ABJ404_Solution_ExclusiveOptionRow::uniqueClaimValue('mutation')));
        if (!is_string($value)) { throw $this->unavailable('encode its mutation generation'); }
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $prior = $this->rows->valueOf(self::GENERATION_OPTION, $error);
            $this->checkStorage('read its mutation generation', $error);
            $changed = $prior === ''
                ? $this->claimEmptyRow(array('optionName' => self::GENERATION_OPTION, 'value' => $value))
                : $this->rows->replaceValueIfMatches(array('optionName' => self::GENERATION_OPTION,
                    'currentValue' => $prior, 'replacementValue' => $value), $error);
            $this->checkStorage('advance its mutation generation', $error);
            if ($changed) { return; }
        }
        throw $this->unavailable('advance its mutation generation after concurrent writes');
    }

    /** @return FlightRow */
    public function read(string $key): array {
        $value = $this->rows->valueOf($this->name($key), $error);
        $this->checkStorage('read its record', $error);
        $separator = strpos($value, '|');
        $record = $separator === false ? null : json_decode(substr($value, $separator + 1), true);
        return array('value' => $value, 'record' => is_array($record) ? $record : array());
    }

    /**
     * @param FlightRecord $record
     * @return string The exact claimed bytes, or empty when another owner won.
     */
    public function create(string $key, array $record): string {
        $value = $this->encode($record);
        if (!$this->claimEmptyRow(array('optionName' => $this->name($key), 'value' => $value))) {
            return '';
        }
        return $value;
    }

    /**
     * A direct options read returns empty for both absence and blank corrupt
     * bytes. After a refused insert, only replace an EXACTLY empty value; a
     * concurrent owner with nonempty bytes is never overwritten.
     * @param array{optionName:string,value:string} $claim
     */
    private function claimEmptyRow(array $claim): bool {
        if ($this->rows->claim($claim, $error)) { return true; }
        $this->checkStorage('claim its record', $error);
        $replaced = $this->rows->replaceValueIfMatches(array('optionName' => $claim['optionName'],
            'currentValue' => '', 'replacementValue' => $claim['value']), $error);
        $this->checkStorage('replace its empty record', $error);
        return $replaced;
    }

    /**
     * Replace only the record observed by this owner, never a successor's.
     * @param FlightRow $prior
     * @param FlightRecord $record
     * @return string The replacement bytes, or empty when no replacement was published.
     */
    public function replace(string $key, array $prior, array $record): string {
        $value = $this->encode($record);
        $name = $this->name($key);
        $oversized = false;
        $canSend = ($record['state'] ?? null) === 'complete'
            ? static function ($wpdb, string $table, string $sql) use (&$oversized): bool {
                // Include the options table so routing drop-ins select its writer's dataset.
                $limit = ABJ404_Solution_ExactInteger::read(
                    ABJ404_Solution_DatabaseDriverCallFallback::readPrimaryVar(
                        $wpdb, 'SELECT @@SESSION.max_allowed_packet FROM `' . $table . '` LIMIT 1'), 1);
                if ($limit === null || ($wpdb->last_error ?? '') !== '') {
                    return true;
                }
                // WordPress strips its placeholder escape before sending the SQL. COM_QUERY adds one command byte.
                $statement = is_object($wpdb) && method_exists($wpdb, 'remove_placeholder_escape')
                    ? $wpdb->remove_placeholder_escape($sql) : $sql;
                $oversized = strlen($statement) + 1 > $limit;
                return !$oversized;
            }
            : null;
        if (!$this->rows->replaceValueIfMatches(array(
            'optionName' => $name, 'currentValue' => $prior['value'],
            'replacementValue' => $value,
        ), $error, $canSend)) {
            $this->checkStorage('replace its record', $error);
            if ($oversized) {
                // The built response can be returned. Release only this pending owner so a later reader can rebuild.
                $this->rows->releaseIfValueIs(array('optionName' => $name, 'value' => $prior['value']));
            }
            return '';
        }
        return $value;
    }

    /**
     * Delete one expired batch. Rechecking expiry in the DELETE protects a
     * flight renewed by another request. A failed batch leaves cleanup pending.
     * @return array{deleted:int,errors:int,removed:int,complete:bool,progressed:bool,failure:string,batch_size:int,elapsed_time:float,timed_out:bool}
     */
    public function cleanupExpired(ABJ404_Solution_DatabaseCore $dbCore, int $now, int $batchSize = 1000): array {
        global $wpdb;
        $table = $wpdb->options;
        if (preg_match('/^[A-Za-z0-9_]+$/D', $table) !== 1) {
            throw $this->unavailable('resolve its cleanup table');
        }
        $session = new ABJ404_Solution_CleanupQuerySession($dbCore);
        $releasedSession = !(new ReflectionClass($session))->hasMethod('slowestSeconds');
        $timeout = ABJ404_Solution_StatementTimeout::safetyNet();
        $session->begin(array('batch_size' => $batchSize, 'timeout' => $releasedSession ? $timeout->seconds() : $timeout));
        $result = $session->query(
            'DELETE FROM `' . $table . '` WHERE option_name LIKE %s AND option_name REGEXP %s'
            . " AND option_value REGEXP '^[0-9]+[|]'"
            . " AND CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) < %d LIMIT %d",
            array('query_params' => array($wpdb->esc_like(self::PREFIX) . '%',
                '^' . self::PREFIX . '[0-9a-f]{64}$', $now, $batchSize)),
            'delete expired table flights'
        );
        $deleted = $session->affectedRows($result);
        $failure = $session->failure();
        return array('deleted' => $deleted, 'errors' => $failure === '' ? 0 : 1, 'removed' => $deleted,
            'complete' => $failure === '' && $deleted < $batchSize, 'progressed' => $deleted > 0,
            'failure' => $failure, 'batch_size' => $batchSize,
            'elapsed_time' => $releasedSession ? self::elapsedSeconds($result) : $session->slowestSeconds(),
            'timed_out' => $session->timedOut());
    }

    /**
     * How long the one cleanup statement took, read from its own answer.
     *
     * KD-565: the cleanup query session class is one the 4.4.2 retention service (loaded before a plugin update swapped the
     * files) may already hold in memory. That session reads its begin() timeout only as int seconds, which cleanupExpired()
     * hands it as the safety net's seconds, and it has no slowestSeconds(), so the one statement's own elapsed_time stands
     * in for it (the current session keeps the maximum of the same field over its statements).
     *
     * Delete with 4.4.2 update support: delete this method and the $releasedSession branches in cleanupExpired().
     *
     * @param array<string,mixed> $result
     */
    private static function elapsedSeconds(array $result): float {
        $elapsed = $result['elapsed_time'] ?? null;
        return is_int($elapsed) || is_float($elapsed) ? (float)$elapsed : 0.0;
    }

    private function name(string $key): string {
        if (preg_match('/^[0-9a-f]{64}$/D', $key) !== 1) {
            throw new ABJ404_Solution_ViewQueryFailureException('Invalid table flight identity.', array(
                'code' => 'TABLE_FLIGHT_IDENTITY', 'hint' => 'Retry with the complete authorized table request.'));
        }
        return self::PREFIX . $key;
    }

    /** @param FlightRecord $record */
    private function encode(array $record): string {
        if (!is_numeric($record['expires_at'] ?? null)) {
            throw $this->unavailable('encode an invalid expiry');
        }
        $value = wp_json_encode($record);
        if (!is_string($value) || $value === '') {
            $exception = new ABJ404_Solution_ViewQueryFailureException('Could not encode the table flight.', array(
                'code' => 'TABLE_FLIGHT_ENCODING', 'hint' => 'Check the JSON encoding error: ' . json_last_error_msg()));
            throw $exception;
        }
        return (int)$record['expires_at'] . '|' . $value;
    }

    /** Storage failure differs from a healthy CAS loss; never retry it blindly. */
    private function checkStorage(string $operation, string $error): void {
        if ($error !== '') {
            $exception = $this->unavailable($operation, $error);
            throw $exception;
        }
    }

    private function unavailable(string $operation, string $error = ''): ABJ404_Solution_ViewQueryFailureException {
        return new ABJ404_Solution_ViewQueryFailureException('Table flight storage could not ' . $operation . '.', array(
            'code' => 'TABLE_FLIGHT_STORAGE', 'hint' => 'Check the WordPress options table.',
            'database_error' => $error));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AdminTableFlightRepository::class);
}
