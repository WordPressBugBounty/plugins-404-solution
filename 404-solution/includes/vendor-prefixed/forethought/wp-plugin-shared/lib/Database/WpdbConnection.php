<?php
/** Observe WordPress's statement envelope immediately after each operation. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database;

use mysqli;
use mysqli_sql_exception;
use Throwable;

/** @internal */
final class WpdbConnection
{
    /** Use the current site, including after switch_to_blog(). */
    public static function current(string $name): object
    {
        global $wpdb;
        if (!is_object($wpdb)) {
            throw ErrorClassifier::classify(\esc_html($name), 'WordPress has no database connection.');
        }
        return $wpdb;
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
     * @return array{rows: list<array<string, mixed>>, write: WriteResult}
     */
    public static function query(object $db, string $name, string $sql, bool $expectFailure = false): array
    {
        // WordPress 5.0 can emit a native mysqli warning even with its SQL printer suppressed.
        $accepted = self::scope($db, $name, static fn () => $expectFailure ? @$db->query($sql) : $db->query($sql));
        if ($accepted === false) {
            // Core can refuse a statement without updating either error signal.
            throw ErrorClassifier::classify(\esc_html($name), 'WordPress refused the database statement.');
        }
        return [
            'rows' => self::rows($db->last_result ?? [], $name),
            'write' => new WriteResult(
                (int) ($db->rows_affected ?? 0),
                preg_match('/^\s*(?:INSERT|REPLACE)\b/i', $sql) === 1 ? (int) ($db->insert_id ?? 0) : 0
            ),
        ];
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
            throw self::invalidResult(\esc_html($name), \esc_html('a PHP ' . gettype($result) . ' where the list of rows belongs'));
        }
        $rows = [];
        foreach (array_values($result) as $index => $row) {
            if (!is_object($row) && !is_array($row)) {
                throw self::invalidResult(\esc_html($name), \esc_html('a PHP ' . gettype($row) . ' as row ' . ($index + 1)));
            }
            $row = (array) $row;
            foreach ($row as $column => $value) {
                if ($value !== null && !is_scalar($value)) {
                    throw self::invalidResult(
                        \esc_html($name),
                        \esc_html('a PHP ' . gettype($value) . ' in column ' . $column . ' of row ' . ($index + 1))
                    );
                }
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** Name the refused shape (its PHP type and place, never its contents); the throw site escapes both arguments. */
    private static function invalidResult(string $name, string $shape): DatabaseError
    {
        return DatabaseError::unclassified(
            $name,
            'DATABASE_RESULT_INVALID',
            'The database answered with ' . $shape . ', which no MySQL driver returns.',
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
        try {
            try {
                $result = self::withoutMysqliErrorWarnings($operation);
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
                    $classified = ErrorClassifier::classify(\esc_html($name), $text, (int) $error->getCode(), $state);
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
            $db->suppress_errors($previous);
        }
    }

    /**
     * Prevent non-strict mysqli errors from reaching PHP error handlers before classification.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function withoutMysqliErrorWarnings(callable $operation)
    {
        $driver = class_exists(\mysqli_driver::class, false) ? new \mysqli_driver() : null;
        $mode = $driver->report_mode ?? 0;
        if ($driver === null || ($mode & (MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT)) !== MYSQLI_REPORT_ERROR) {
            return $operation();
        }
        $driver->report_mode = $mode & ~MYSQLI_REPORT_ERROR;
        try {
            return $operation();
        } finally {
            $driver->report_mode = $mode;
        }
    }

    /** Try WordPress's ordinary non-bailing connection recovery. */
    public static function reconnect(object $db): bool
    {
        return (bool) self::scope($db, 'database.reconnect', static fn () => $db->check_connection(false));
    }

    /** Clear pending results before a retry, without handing an unbounded queue to wpdb::flush(). */
    public static function drain(object $db): bool
    {
        return self::withoutMysqliErrorWarnings(static function () use ($db): bool {
            $handle = $db->dbh ?? null;
            if ($handle instanceof mysqli) {
                for ($i = 0; $i < 64 && mysqli_more_results($handle); $i++) {
                    if (!@mysqli_next_result($handle)) {
                        return false;
                    }
                    $result = mysqli_store_result($handle);
                    if ($result instanceof \mysqli_result) {
                        $result->free();
                    }
                }
                if (mysqli_more_results($handle)) {
                    return false;
                }
            }
            $db->flush();
            return true;
        });
    }

    /** @return array{0: ?int, 1: ?string} */
    private static function driver(object $db, string $text): array
    {
        $handle = $db->dbh ?? null;
        try {
            if ($handle instanceof mysqli && $text !== '' && mysqli_error($handle) === $text) {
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
        return (string) $db->last_error;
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
        $text = (string) $db->last_error;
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
