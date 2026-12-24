<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Site-scoped, expiring values backed by the existing cache table. Census
 * rows share its key space and have their own retention and handoff.
 */
final class ABJ404_Solution_ExpiringKeyStore {

    public const PURGE_BATCH_SIZE = 500;
    public const CENSUS_IN_FLIGHT = 'rqi:';
    public const CENSUS_PENDING = 'rqp:';
    public const CENSUS_RETIRED = 'rqd:';
    /** Signed BIGINT maximum, usable in SQL on both 32-bit and 64-bit PHP. */
    public const CENSUS_EXPIRY = '9223372036854775807';

    /** @return mixed Null when the value is absent, expired, or unreadable. */
    public static function get(string $name) {
        $db = self::db();
        $payload = $db === null ? null : self::readPayload($db, self::key($name));
        if (is_string($payload)) {
            return json_decode($payload, true);
        }
        // A pre-update request could have written only the WordPress transient.
        // Read it under the original name and let WordPress enforce its expiry.
        $legacy = get_transient($name);
        return $legacy === false ? null : $legacy;
    }

    /**
     * Store a value. Another reader may already have claimed a confirmed write.
     * @param mixed $value A JSON-encodable value.
     */
    public static function set(string $name, $value, int $ttl): bool {
        $db = self::db();
        $payload = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
        if ($db === null || $payload === false) {
            return false;
        }
        $key = self::key($name);
        $now = ABJ404_Solution_ServiceLocator::clock()->now();
        $result = $db->queryAndGetResults(
            'INSERT INTO {wp_abj404_view_cache} (cache_key, payload, payload_bytes, refreshed_at, expires_at, updated_at) '
            . 'VALUES (%s, %s, %d, %d, %d, %d) ON DUPLICATE KEY UPDATE '
            . 'payload = VALUES(payload), payload_bytes = VALUES(payload_bytes), refreshed_at = VALUES(refreshed_at), '
            . 'expires_at = VALUES(expires_at), updated_at = VALUES(updated_at)',
            array(
                'query_params' => array($key, $payload, strlen($payload), $now, $now + $ttl, $now),
                // The payload can contain a one-time OAuth signing secret.
                'log_errors' => false,
                'log_too_slow' => false,
            )
        );
        if (ABJ404_Solution_DatabaseMutationResultValidator::confirms($result)) {
            $storedPayload = self::readPayload($db, $key);
            $affected = $result['query_rows_affected'] ?? null;
            // A reader can claim a changed row before the confirmation read.
            if ($storedPayload === $payload || ($storedPayload === null && is_int($affected) && $affected > 0)) {
                return true;
            }
        }
        $logger = ABJ404_Solution_ServiceLocator::optional('logging');
        if ($logger !== null) {
            $logger->warn('Could not confirm an expiring cache write.');
        }
        return false;
    }

    /**
     * Claim the current value for one reader. A confirmed cache miss can still use a pre-upgrade transient.
     * @param string|null $expected When provided, claim only this previously verified string value.
     * @return mixed Null when there is no value this reader can claim.
     */
    public static function take(string $name, ?string $expected = null) {
        $db = self::db();
        if ($db === null) {
            return null;
        }
        $key = self::key($name);
        $payload = self::readPayload($db, $key);
        if ($payload === false) {
            return null;
        }
        if ($payload === null) {
            $legacy = get_transient($name);
            if ($legacy === false || ($expected !== null && $legacy !== $expected)) {
                return null;
            }
            return delete_transient($name) ? $legacy : null;
        }

        $value = json_decode($payload, true);
        if ($expected !== null && $value !== $expected) {
            return null;
        }
        // Retire the superseded transient before exposing a cache miss to another reader.
        if (get_transient($name) !== false && !delete_transient($name)) {
            return null;
        }
        $result = $db->queryAndGetResults(
            'DELETE FROM {wp_abj404_view_cache} WHERE cache_key = %s AND expires_at > %d AND '
            . ABJ404_Solution_StoredValueMatch::equals('payload', '%s'),
            array(
                'query_params' => array($key, ABJ404_Solution_ServiceLocator::clock()->now(), $payload),
                // The payload can contain a one-time OAuth signing secret.
                'log_errors' => false,
                'log_too_slow' => false,
            )
        );
        if (!ABJ404_Solution_DatabaseMutationResultValidator::confirms($result)) {
            $logger = ABJ404_Solution_ServiceLocator::optional('logging');
            if ($logger !== null) {
                $logger->warn('Could not confirm an expiring cache claim.');
            }
            return null;
        }
        return ($result['query_rows_affected'] ?? null) === 1 ? $value : null;
    }

    public static function delete(string $name): void {
        delete_transient($name);
        $db = self::db();
        if ($db !== null) {
            $db->queryAndGetResults(
                'DELETE FROM {wp_abj404_view_cache} WHERE cache_key = %s',
                array('query_params' => array(self::key($name)))
            );
        }
    }

    /** Return this call's own count. A new window starts at the positive initial count. */
    public static function increment(string $name, int $ttl, int $initialCount = 1): ?int {
        $db = self::db();
        if ($db === null) {
            return null;
        }
        $now = ABJ404_Solution_ServiceLocator::clock()->now();
        $result = $db->queryAndGetResults(
            'INSERT INTO {wp_abj404_view_cache} /* abj404:session-receipt */ '
            . '(cache_key, payload, payload_bytes, refreshed_at, expires_at, updated_at) '
            . 'VALUES (%s, %d, %d, %d, %d, %d) ON DUPLICATE KEY UPDATE '
            . 'payload = LAST_INSERT_ID(CASE WHEN expires_at <= VALUES(refreshed_at) THEN VALUES(payload) '
            . "WHEN payload REGEXP '^[0-9]+$' THEN CAST(payload AS UNSIGNED) + 1 ELSE 1 END), "
            . 'payload_bytes = LENGTH(payload), '
            . 'refreshed_at = IF(expires_at <= VALUES(refreshed_at), VALUES(refreshed_at), refreshed_at), '
            . 'expires_at = IF(expires_at <= VALUES(refreshed_at), VALUES(expires_at), expires_at), '
            . 'updated_at = VALUES(updated_at)',
            array('query_params' => array(self::key($name), $initialCount, strlen((string)$initialCount), $now, $now + $ttl, $now))
        );
        if (!ABJ404_Solution_DatabaseMutationResultValidator::confirms($result)) {
            return null;
        }
        // A fresh row reports its auto-increment id and one affected row. A
        // changed duplicate reports two affected rows and the count assigned
        // via LAST_INSERT_ID, captured before another statement can run.
        $affected = $result['query_rows_affected'] ?? null;
        if ($affected === 1) {
            return $initialCount;
        }
        return $affected === 2 ? ABJ404_Solution_ExactInteger::read($result['insert_id'] ?? null, 1) : null;
    }

    public static function purgeExpired(int $limit = self::PURGE_BATCH_SIZE): int {
        $db = self::db();
        if ($db === null || $limit < 1) {
            return 0;
        }
        $result = $db->queryAndGetResults(
            'DELETE FROM {wp_abj404_view_cache} WHERE expires_at <= %d LIMIT %d',
            array('query_params' => array(ABJ404_Solution_ServiceLocator::clock()->now(), $limit))
        );
        return ABJ404_Solution_DatabaseMutationResultValidator::confirms($result)
            ? ABJ404_Solution_ExactInteger::readOr($result['query_rows_affected'] ?? null, 0, 0) : 0;
    }

    /** @return string|false|null The raw payload, false on read failure, or null on a confirmed miss. */
    private static function readPayload(ABJ404_Solution_DatabaseQueryInterface $db, string $key) {
        // Route this read to the writer as for the database mutation receipt.
        $result = $db->queryAndGetResults(
            '/* 404 Solution: current cache value */ SELECT payload FROM {wp_abj404_view_cache} '
            . 'WHERE cache_key = %s AND expires_at > %d',
            array('query_params' => array($key, ABJ404_Solution_ServiceLocator::clock()->now()))
        );
        $confirmed = ABJ404_Solution_DatabaseReadResultValidator::confirm($result, 'Expiring key read');
        if ($confirmed['last_error'] !== '') {
            return false;
        }
        if ($confirmed['rows'] === array()) {
            return null;
        }
        $row = $confirmed['rows'][0] ?? null;
        if (!is_array($row)) {
            return false;
        }
        $payload = $row['payload'] ?? null;
        return is_string($payload) ? $payload : false;
    }

    private static function key(string $name): string {
        return strlen($name) <= 64 ? $name : md5($name);
    }

    private static function db(): ?ABJ404_Solution_DatabaseQueryInterface {
        $db = ABJ404_Solution_ServiceLocator::optional('db_core');
        return $db instanceof ABJ404_Solution_DatabaseQueryInterface ? $db : null;
    }
}
