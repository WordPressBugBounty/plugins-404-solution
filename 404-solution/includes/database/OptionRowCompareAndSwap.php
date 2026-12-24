<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Lock-free, bounded compare-and-swap on a single WordPress options row, for
 * state that several concurrent requests append to or clear.
 *
 * get_option() followed by update_option() cannot do this on a site with no
 * persistent object cache (the default): WordPress serves the read from a
 * per-request cache and primes that cache with whatever it just wrote, so two
 * racing requests each read a value that no longer exists in the database and
 * the last writer silently discards the other's change. See
 * ABJ404_Solution_ExclusiveOptionRow for the full account. The only thing that
 * arbitrates is the database, so this class reads the stored value with direct
 * SQL, computes the new value from exactly that read, and writes it with a
 * statement conditional on the row still holding what was read:
 *
 *   UPDATE {wp_options} SET option_value = new WHERE option_name = n AND <the row still holds old>
 *
 * The guard (ABJ404_Solution_StoredValueMatch) compares bytes, including case
 * and trailing spaces, independently of the options table collation and of the
 * connection charset. Zero affected rows means another request changed the row
 * in between, so the
 * whole read-compute-write is repeated on the fresh value, at most
 * MAX_ATTEMPTS times. A row that does not exist yet is created with
 * INSERT IGNORE (autoload 'no'), which UNIQUE(option_name) satisfies exactly
 * once; a duplicate is a lost race and retried like any other.
 *
 * It never blocks and never throws, because its callers run in fatal and
 * shutdown handlers: after the attempts are spent the update is dropped and one
 * durable WARN names the option and the attempt count. All SQL goes through the
 * DatabaseCore query layer (ABJ404_Solution_DatabaseQueryInterface), the way
 * ABJ404_Solution_SameSiteRequestRegistry reaches wp_options.
 *
 * The action SEAM_ACTION fires between the read and the write. It is a real
 * extension point (observe or annotate a swap), and it is how the suite injects
 * a competing write at the exact moment the race window is open.
 * @phpstan-import-type QueryOptions from ABJ404_Solution_DatabaseQueryInterface
 */
final class ABJ404_Solution_OptionRowCompareAndSwap {

    /** Read-compute-write repetitions before an update is dropped. */
    const MAX_ATTEMPTS = 3;

    /**
     * Fires immediately before a conditional write. Arguments: the option name
     * (string) and the 1-based attempt number (int).
     */
    const SEAM_ACTION = 'abj404_option_row_before_swap';

    /** The new value was written. */
    const RESULT_SWAPPED = 'swapped';

    /** The compute step declined to change the row (it returned null or the same value). */
    const RESULT_UNCHANGED = 'unchanged';

    /** Every attempt lost the race; the update was dropped and logged. */
    const RESULT_CONTENDED = 'contended';

    /** The database layer could not read or write the row; queryAndGetResults logged why. */
    const RESULT_UNAVAILABLE = 'unavailable';

    /**
     * Replace the row's value with one computed from its current value.
     *
     * @param array{optionName: string, compute: callable(string|null): (string|null), onFailure?:callable(string):void} $swap
     *   optionName: the wp_options row. compute: receives the value read from
     *   the database (null when the row does not exist) and returns the value
     *   to store, or null to leave the row alone. It runs once per attempt, so
     *   it must be side-effect free.
     * @return string one of the RESULT_* constants.
     */
    public static function update(array $swap): string {
        $optionName = $swap['optionName'];
        $onFailure = $swap['onFailure'] ?? null;
        $dbCore = self::dbCore();
        if ($dbCore === null) {
            self::notifyFailure($onFailure, 'the database layer is unavailable', $optionName);
            self::warn('the database layer is unavailable', $optionName);
            return self::RESULT_UNAVAILABLE;
        }
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $row = self::readRow($dbCore, $optionName, $onFailure);
            if ($row['status'] === 'failed') {
                return self::RESULT_UNAVAILABLE;
            }
            $current = $row['status'] === 'found' ? $row['value'] : null;
            $next = call_user_func($swap['compute'], $current);
            if (!is_string($next) || $next === $current) {
                return self::RESULT_UNCHANGED;
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- SEAM_ACTION is the literal abj404_option_row_before_swap.
            do_action(self::SEAM_ACTION, $optionName, $attempt);
            $written = $current === null
                ? self::insertIfAbsent($dbCore, $optionName, $next, $onFailure)
                : self::replaceIfUnchanged($dbCore, $optionName, $current, $next, $onFailure);
            if ($written === null) {
                // A failed/ambiguous mutation may have reached the server before
                // its result envelope was lost. Do not claim success, but do not
                // leave a stale WordPress option cache pointing at the old value.
                ABJ404_Solution_OptionCacheInvalidator::site($optionName);
                return self::RESULT_UNAVAILABLE;
            }
            if ($written) {
                ABJ404_Solution_OptionCacheInvalidator::site($optionName);
                return self::RESULT_SWAPPED;
            }
        }
        self::warn('another request changed it on each of ' . self::MAX_ATTEMPTS . ' attempts, so this update was dropped',
            $optionName);
        return self::RESULT_CONTENDED;
    }

    /**
     * Delete the row, but only while it still holds the value the caller read.
     * A row a concurrent request rewrote in the meantime survives.
     *
     * @param array{optionName: string, expectedValue: string} $claim
     * @return bool true when this call removed the row.
     */
    public static function deleteIfValueIs(array $claim): bool {
        $dbCore = self::dbCore();
        if ($dbCore === null) {
            self::warn('the database layer is unavailable', $claim['optionName']);
            return false;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- SEAM_ACTION is the literal abj404_option_row_before_swap.
        do_action(self::SEAM_ACTION, $claim['optionName'], 1);
        $result = self::query($dbCore, $claim['optionName'],
            "DELETE FROM {wp_options} WHERE option_name = %s AND "
                . ABJ404_Solution_StoredValueMatch::equals('option_value', '%s'),
            array('query_params' => array($claim['optionName'], $claim['expectedValue']))
        );
        $deletedCount = self::affectedCount($result);
        if ($deletedCount === null) {
            // DELETE may have committed even when the driver returned false or
            // an incomplete envelope. The caller cannot report deletion, but a
            // cache entry for the old value is no longer safe.
            ABJ404_Solution_OptionCacheInvalidator::site($claim['optionName']);
            return false;
        }
        $deleted = $deletedCount > 0;
        if ($deleted) {
            ABJ404_Solution_OptionCacheInvalidator::site($claim['optionName']);
        }
        return $deleted;
    }

    /**
     * The value stored for the row, read from the database and not from
     * WordPress's option cache.
     *
     * @param string $optionName
     * @return string|null null when the row does not exist or could not be read.
     */
    public static function read(string $optionName): ?string {
        $row = self::readResult($optionName);
        return $row['status'] === 'found' ? $row['value'] : null;
    }

    /**
     * Read without collapsing database failure into an absent row. Admission
     * gates must reject unavailable state rather than substitute healthy defaults.
     *
     * @param string $optionName
     * @return array{status: 'found'|'absent'|'failed', value: string}
     */
    public static function readResult(string $optionName, ?callable $onFailure = null): array {
        $dbCore = self::dbCore();
        if ($dbCore === null) {
            self::notifyFailure($onFailure, 'the database layer is unavailable', $optionName);
            self::warn('the database layer is unavailable', $optionName);
            return array('status' => 'failed', 'value' => '');
        }
        return self::readRow($dbCore, $optionName, $onFailure);
    }

    /**
     * @param ABJ404_Solution_DatabaseQueryInterface $dbCore
     * @param string $optionName
     * @return array{status: 'found'|'absent'|'failed', value: string}
     */
    private static function readRow($dbCore, string $optionName, ?callable $onFailure = null): array {
        $result = self::query($dbCore, $optionName,
            "SELECT option_value FROM {wp_options} WHERE option_name = %s LIMIT 1",
            array('query_params' => array($optionName)), $onFailure
        );
        if (!self::querySucceeded($result)) {
            return array('status' => 'failed', 'value' => '');
        }
        if (!array_key_exists('rows', $result) || !is_array($result['rows'])) {
            self::reportMalformedResult($optionName, 'the successful read returned no rows array', $onFailure);
            return array('status' => 'failed', 'value' => '');
        }
        $rows = $result['rows'];
        if ($rows === array()) {
            return array('status' => 'absent', 'value' => '');
        }
        if (!array_key_exists(0, $rows) || !is_array($rows[0])) {
            self::reportMalformedResult($optionName, 'the successful read returned a malformed row', $onFailure);
            return array('status' => 'failed', 'value' => '');
        }
        // Case-insensitive: MySQL drivers vary the case of returned column names.
        $row = array_change_key_case($rows[0], CASE_LOWER);
        if (!array_key_exists('option_value', $row) || !is_scalar($row['option_value'])) {
            self::reportMalformedResult($optionName, 'the successful read returned no scalar option_value', $onFailure);
            return array('status' => 'failed', 'value' => '');
        }
        $value = $row['option_value'];
        return array('status' => 'found', 'value' => (string)$value);
    }

    /**
     * @param ABJ404_Solution_DatabaseQueryInterface $dbCore
     * @return bool|null true when written, false when the row changed underneath, null on a database error.
     */
    private static function replaceIfUnchanged($dbCore, string $optionName, string $current, string $next, ?callable $onFailure = null): ?bool {
        $result = self::query($dbCore, $optionName,
            "UPDATE {wp_options} SET option_value = %s WHERE option_name = %s AND "
                . ABJ404_Solution_StoredValueMatch::equals('option_value', '%s'),
            array('query_params' => array($next, $optionName, $current)), $onFailure
        );
        return self::affectedOne($result);
    }

    /**
     * @param ABJ404_Solution_DatabaseQueryInterface $dbCore
     * @return bool|null true when created, false when the row appeared underneath, null on a database error.
     */
    private static function insertIfAbsent($dbCore, string $optionName, string $next, ?callable $onFailure = null): ?bool {
        $sql = self::insertStatement($optionName);
        if ($sql === null) {
            $reason = 'the option is undeclared for creation';
            self::notifyFailure($onFailure, $reason, $optionName);
            self::warn($reason, $optionName);
            return null;
        }
        return self::affectedOne(self::query($dbCore, $optionName, $sql,
            array('query_params' => array($next)), $onFailure));
    }

    private static function insertStatement(string $optionName): ?string {
        switch ($optionName) {
            case 'abj404_rebuild_health':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_rebuild_health', %s, 'no')";
            case 'abj404_schema_high_water':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_schema_high_water', %s, 'no')";
            case 'abj404_legacy_report_adoption':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_legacy_report_adoption', %s, 'no')";
            case 'abj404_ajax_failure_evidence':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_ajax_failure_evidence', %s, 'no')";
            case 'abj404_heartbeat_failure_counts':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_heartbeat_failure_counts', %s, 'no')";
            case 'abj404_log_fallback':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_log_fallback', %s, 'no')";
            case 'abj404_stranded_requests':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_stranded_requests', %s, 'no')";
            case 'abj404_request_timelines':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_request_timelines', %s, 'no')";
            case 'abj404_time_limit_fatals':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_time_limit_fatals', %s, 'no')";
            case 'abj404_time_limit_slow_callbacks':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_time_limit_slow_callbacks', %s, 'no')";
            case 'abj404_admin_notification_last_sent':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_admin_notification_last_sent', %s, 'no')";
            case 'abj404_maintenance_pass':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_maintenance_pass', %s, 'no')";
            case 'abj404_settings':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_settings', %s, 'no')";
            case 'abj404_gsc_token':
                return "INSERT IGNORE INTO {wp_options} (option_name, option_value, autoload) "
                    . "VALUES ('abj404_gsc_token', %s, 'no')";
        }
        return null;
    }

    /**
     * SQL availability boundary for fatal/shutdown callers. The ordinary query
     * pipeline deliberately propagates driver exceptions; these callers must
     * preserve the row and report unavailable instead of interrupting shutdown.
     *
     * @param ABJ404_Solution_DatabaseQueryInterface $dbCore
     * @param QueryOptions $options
     * @return array<string, mixed>
     */
    private static function query($dbCore, string $optionName, string $sql, array $options, ?callable $onFailure = null): array {
        try {
            $result = $dbCore->queryAndGetResults($sql, $options);
        } catch (Throwable $e) {
            $error = get_class($e) . ' ' . $e->getCode() . ': ' . $e->getMessage();
            self::notifyFailure($onFailure, $error, $optionName);
            self::warn('the SQL operation failed (' . get_class($e) . ' ' . $e->getCode() . '): ' . $e->getMessage(),
                $optionName);
            return array('last_error' => get_class($e) . ': ' . $e->getMessage(), 'rows' => array(), 'rows_affected' => 0);
        }
        if (!empty($result['last_error'])) {
            $error = $result['last_error'];
            self::notifyFailure($onFailure, is_scalar($error) ? (string)$error : var_export($error, true), $optionName);
        } elseif (!self::querySucceeded($result)) {
            $error = self::resultFailureReason($result);
            self::notifyFailure($onFailure, $error, $optionName);
            self::warn($error, $optionName);
        }
        return $result;
    }

    /** @param array<string, mixed> $result */
    private static function querySucceeded(array $result): bool {
        return array_key_exists('query_succeeded', $result)
            && $result['query_succeeded'] === true
            && array_key_exists('last_error', $result)
            && is_string($result['last_error'])
            && $result['last_error'] === ''
            && (!array_key_exists('timed_out', $result) || $result['timed_out'] === false);
    }

    /** @param array<string, mixed> $result */
    private static function affectedCount(array $result): ?int {
        if (!self::querySucceeded($result) || !array_key_exists('rows_affected', $result)) {
            return null;
        }
        return ABJ404_Solution_ExactInteger::read($result['rows_affected'], 0);
    }

    /** @param array<string, mixed> $result */
    private static function resultFailureReason(array $result): string {
        if (array_key_exists('timed_out', $result) && $result['timed_out'] === true) {
            return 'the SQL operation timed out';
        }
        if (!array_key_exists('query_succeeded', $result)) {
            return 'the SQL result omitted query_succeeded';
        }
        if ($result['query_succeeded'] !== true) {
            return 'the SQL operation was not confirmed successful';
        }
        if (!array_key_exists('last_error', $result) || !is_string($result['last_error'])) {
            return 'the SQL result omitted a valid last_error';
        }
        return 'the SQL result contained invalid metadata';
    }

    private static function reportMalformedResult(string $optionName, string $reason, ?callable $onFailure): void {
        self::notifyFailure($onFailure, $reason, $optionName);
        self::warn($reason, $optionName);
    }

    /** Preserve a refused SQL result before a later query resets wpdb's last_error. */
    private static function notifyFailure(?callable $observer, string $error, string $optionName): void {
        if ($observer === null) { return; }
        try {
            $observer($error);
        } catch (Throwable $e) {
            self::warn('failure observer failed (' . get_class($e) . ' ' . $e->getCode() . '): ' . $e->getMessage()
                . '; original SQL failure: ' . $error, $optionName);
        }
    }

    /**
     * @param array<string, mixed> $result
     * @return bool|null
     */
    private static function affectedOne(array $result): ?bool {
        $affected = self::affectedCount($result);
        if ($affected === null) {
            return null;
        }
        return $affected === 1;
    }

    /**
     * One durable WARN. Never throws: this runs in shutdown and fatal handlers.
     */
    private static function warn(string $why, string $optionName): void {
        $message = 'Could not update the options row "' . $optionName . '": ' . $why . '.';
        try {
            $logger = class_exists('ABJ404_Solution_ServiceLocator', false) ? ABJ404_Solution_ServiceLocator::get('logging') : null;
            if (is_object($logger) && method_exists($logger, 'warn')) {
                $logger->warn($message);
                return;
            }
        } catch (Throwable $e) {
            $message .= ' The logger failed too (' . get_class($e) . ' ' . $e->getCode() . '): ' . $e->getMessage();
        }
        if (function_exists('abj404_logPhpFallback')) {
            abj404_logPhpFallback('option-row-compare-and-swap', $message);
        }
    }

    /**
     * Read straight from the container, as ABJ404_Solution_SameSiteRequestRegistry does.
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
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_OptionRowCompareAndSwap::class);
}
