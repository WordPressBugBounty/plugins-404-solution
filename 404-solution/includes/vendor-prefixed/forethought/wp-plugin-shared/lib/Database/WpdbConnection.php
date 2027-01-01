<?php
/** Observe WordPress's statement envelope immediately after each operation. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use mysqli;
use mysqli_sql_exception;
use Throwable;

/** @internal */
final class WpdbConnection
{
    /**
     * Use the current site, including after switch_to_blog(), with no result queued on its handle.
     *
     * Every checked operation takes its handle here before any WordPress or native call, so this is the one place that
     * can clear a multi-result statement another plugin abandoned. wpdb::flush() would spin on it: next_result() fails
     * while more_results() stays true with the current packet unread, and the error-only recovery never runs.
     *
     * @throws DatabaseError OUT_OF_SYNC when the queue cannot be drained, before the operation sends anything.
     */
    public static function current(string $name): object
    {
        global $wpdb;
        if (!is_object($wpdb)) {
            $missing = DatabaseError::unclassified(
                $name,
                'DATABASE_NO_CONNECTION',
                'WordPress has no database connection.',
                'Run this operation after WordPress has set up its global $wpdb.'
            );
            throw $missing;
        }
        PendingResults::settle($wpdb, $name);
        return $wpdb;
    }

    /**
     * The name a statement runner loaded before an update drains its handle by. That runner stays in memory for the
     * rest of its request and loads this file from the new release, so removing the name fails its retry and leaves
     * wpdb::flush() spinning on the results still queued.
     */
    public static function drain(object $db): bool
    {
        return PendingResults::drain($db);
    }

    /** Route this request's reads to the writer when a database drop-in supports it. */
    public static function preferPrimary(object $db): void
    {
        if (method_exists($db, 'send_reads_to_primaries')) {
            $db->send_reads_to_primaries();
        } elseif (method_exists($db, 'send_reads_to_masters')) {
            $db->send_reads_to_masters();
        }
    }

    /**
     * Run checked SQL through wpdb and snapshot output before another statement can overwrite it.
     *
     * @param bool $quiet Whether to silence the PHP warning for a failure the caller handles or asked not to report.
     * @return array{rows: list<array<string, mixed>>, write: WriteResult, confirmed: bool} `confirmed` only when the answer proves stored rows.
     */
    public static function query(object $db, string $name, string $sql, bool $quiet = false): array
    {
        // WordPress 5.0 can emit a native mysqli warning even with its SQL printer suppressed.
        $accepted = self::scope($db, $name, static fn () => $quiet ? @$db->query($sql) : $db->query($sql));
        if ($accepted === false) {
            if (RoutingDropIn::handles($db) && !RoutingDropIn::connected($db)) {
                // The drop-in returns false and records nothing when the link it routed to will not open.
                $lost = ErrorClassifier::classify($name, 'Lost connection: the database drop-in could not connect.');
                throw $lost;
            }
            // Core can refuse a statement without updating either error signal.
            $refused = DatabaseError::unclassified(
                $name,
                'DATABASE_STATEMENT_REFUSED',
                'WordPress refused the database statement.',
                'Check the connection, any query filter and the database drop-in (wp-content/db.php).'
            );
            throw $refused;
        }
        $rows = self::rows($db->last_result ?? [], $name);
        $affected = self::field($db, 'rows_affected');
        return [
            'rows' => $rows,
            'write' => new WriteResult(
                is_scalar($affected) ? (int) $affected : 0,
                preg_match('/^\s*(?:INSERT|REPLACE)\b/i', $sql) === 1 ? (int) ($db->insert_id ?? 0) : 0,
                $rows
            ),
            'confirmed' => self::confirmed($accepted, $db, $affected),
        ];
    }

    /**
     * Whether wpdb's own answer proves that the statement stored rows: a positive integer, an empty last_error and, on a
     * handle that has the count, a positive integer rows_affected. A drop-in or a broken driver can return anything else
     * without a failure being recorded. The statement then still succeeds, and proves nothing about the storage.
     *
     * @param mixed $accepted
     * @param mixed $affected
     */
    private static function confirmed($accepted, object $db, $affected): bool
    {
        $counted = $affected !== null || array_key_exists('rows_affected', get_object_vars($db));
        return is_int($accepted) && $accepted > 0 && self::field($db, 'last_error') === ''
            && (!$counted || (is_int($affected) && $affected > 0));
    }

    /**
     * Snapshot wpdb's result rows, refusing any shape a PHP cast cannot read.
     *
     * Core's wpdb keeps a list of row objects whose values are strings, ints, floats or NULL. A database drop-in
     * (wp-content/db.php) or a broken driver can leave anything there. Every caller casts or compares these values, and
     * casting an array raises "Array to string conversion" while casting an object throws a plain Error, so such a
     * result is refused here once, for every read. Scalars pass unchanged: what a value means is its caller's judgment.
     *
     * @param mixed $result
     * @return list<array<string, mixed>>
     */
    private static function rows($result, string $name): array
    {
        if (!is_array($result)) {
            $invalid = self::invalidResult($name, 'a PHP ' . gettype($result) . ' where the list of rows belongs');
            throw $invalid;
        }
        $rows = [];
        foreach (array_values($result) as $index => $row) {
            if (!is_object($row) && !is_array($row)) {
                $invalid = self::invalidResult($name, 'a PHP ' . gettype($row) . ' as row ' . ($index + 1));
                throw $invalid;
            }
            $row = (array) $row;
            foreach ($row as $column => $value) {
                if ($value !== null && !is_scalar($value)) {
                    $invalid = self::invalidResult(
                        $name,
                        'a PHP ' . gettype($value) . ' in column ' . $column . ' of row ' . ($index + 1)
                    );
                    throw $invalid;
                }
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** Name the refused shape (its PHP type and place, never its contents). */
    private static function invalidResult(string $name, string $shape): DatabaseError
    {
        return DatabaseError::unclassified(
            $name,
            'DATABASE_RESULT_INVALID',
            'The database answered with ' . htmlspecialchars($shape, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false) . ', which no MySQL driver returns.',
            'Check the database drop-in (wp-content/db.php) or the driver that answered this statement.'
        );
    }

    /**
     * Suppress core's SQL printer and detect a failure even if another query cleared last_error.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function scope(object $db, string $name, callable $operation)
    {
        $before = count(self::errors());
        $stale = self::clearError($db);
        $previous = $db->suppress_errors(true);
        $release = RoutingDropIn::handles($db) ? RoutingDropIn::guard($db, $name) : null;
        try {
            try {
                $result = MysqliReports::withoutErrorWarnings($operation);
            } catch (Throwable $error) {
                if ($error instanceof DatabaseError) {
                    // A nested checked statement already has its own classified failure.
                    throw $error;
                }
                $failure = self::failure($db, $name, $before, $stale);
                if ($failure !== null) {
                    throw $failure;
                }
                if ($error instanceof mysqli_sql_exception) {
                    $text = $error->getMessage();
                    $state = method_exists($error, 'getSqlState') ? $error->getSqlState() : self::driver($db, $text)[1];
                    $classified = ErrorClassifier::classify($name, $text, (int) $error->getCode(), $state);
                    throw $classified;
                }
                throw $error;
            }
            $failure = self::failure($db, $name, $before, $stale);
            if ($failure !== null) {
                throw $failure;
            }
            return $result;
        } finally {
            if ($release !== null) {
                $release();
            }
            $db->suppress_errors($previous);
        }
    }

    /**
     * Try non-bailing connection recovery before $sql, or an opaque WordPress call when null, is sent again.
     * A routing drop-in is asked for the link that statement uses; a call's route is unknown, so it gets a read's.
     */
    public static function reconnect(object $db, ?string $sql = null): bool
    {
        return (bool) self::scope($db, 'database.reconnect', static fn () => RoutingDropIn::handles($db)
            ? RoutingDropIn::reconnect($db, $sql ?? 'SELECT 1')
            : $db->check_connection(false));
    }

    /** @return array{0: ?int, 1: ?string} */
    private static function driver(object $db, string $text): array
    {
        $handle = $db->dbh ?? null;
        try {
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_error -- reads the driver error number, SQLSTATE and message of wpdb's own mysqli handle to classify a lost connection, which wpdb does not expose
            if ($handle instanceof mysqli && $text !== '' && mysqli_error($handle) === $text) {
                // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno,WordPress.DB.RestrictedFunctions.mysql_mysqli_sqlstate -- reads the driver error number, SQLSTATE and message of wpdb's own mysqli handle to classify a lost connection, which wpdb does not expose
                return [mysqli_errno($handle) ?: null, mysqli_sqlstate($handle)];
            }
        } catch (\Error $closed) {
            // A drop-in may expose a closed mysqli handle. The recorded message is still usable.
            return [null, null];
        }
        return [null, null];
    }

    /**
     * Clear last_error so that only this operation's failure can be read back, and name what the handle still reports.
     *
     * The handle is not always core's wpdb. A wrapping database drop-in forwards reads to the connection it wraps
     * through __get and may have no __set. Assigning a field such a handle neither declares nor can set creates a
     * dynamic property: deprecated since PHP 8.2 (an Error in PHP 9), and from then on it shadows __get, so the handle
     * stops reporting the connection's live error and a failure is never seen. This is the one place the runtime
     * writes a wpdb result field; a handle that cannot take the write is left untouched.
     *
     * @return string The error an earlier statement left on a handle that could not be cleared, '' when it is clear.
     */
    private static function clearError(object $db): string
    {
        if (property_exists($db, 'last_error') || method_exists($db, '__set')) {
            $db->last_error = '';
        }
        return self::lastError($db);
    }

    /** What the handle reports as its last error, '' on a handle with none. A value that is not text is a failure without its contents. */
    private static function lastError(object $db): string
    {
        $error = self::field($db, 'last_error');
        return $error === null || is_scalar($error) || (is_object($error) && method_exists($error, '__toString'))
            ? (string) $error : 'WordPress recorded an unreadable database error.';
    }

    /**
     * A wpdb result field as the handle holds it: its own or forwarded through __get, null on a handle with neither.
     *
     * @return mixed
     */
    private static function field(object $db, string $field)
    {
        $own = get_object_vars($db);
        if (array_key_exists($field, $own)) {
            return $own[$field];
        }
        // Core's __get warns about a field something has unset.
        return method_exists($db, '__get') ? @$db->$field : null;
    }

    /**
     * The classified failure of this operation, or null.
     *
     * @param string $stale What clearError() found still on the handle: an earlier statement's error, which is not
     *                      this operation's unless wpdb recorded a new one ($EZSQL_ERROR grew, as it does for every
     *                      failure, including a repeat of the same text).
     */
    private static function failure(object $db, string $name, int $before, string $stale): ?DatabaseError
    {
        $errors = self::errors();
        $text = self::lastError($db);
        if ($text !== '' && $text === $stale && count($errors) <= $before) {
            $text = '';
        }
        [$number, $state] = self::driver($db, $text);
        if ($text === '' && count($errors) > $before) {
            $entry = end($errors);
            $text = (string) ($entry['error_str'] ?? 'WordPress recorded a database error.');
            $text = $text === '' ? 'WordPress recorded a database error.' : $text;
        }
        return $text === '' ? null : ErrorClassifier::classify($name, $text, $number, $state);
    }

    private static function errors(): array
    {
        return is_array($GLOBALS['EZSQL_ERROR'] ?? null) ? $GLOBALS['EZSQL_ERROR'] : [];
    }
}
