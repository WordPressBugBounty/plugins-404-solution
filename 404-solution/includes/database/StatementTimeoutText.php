<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/StatementTimeout.php';

/**
 * The wording that says a statement ran into its own time limit.
 *
 * It is a class of its own because a request that began on 4.4.x can hold the
 * released StatementTimeout and DatabaseQueryTimeoutManager, which cannot answer
 * this, while it loads current callers.
 */
final class ABJ404_Solution_StatementTimeoutText {

    /** The MySQL optimizer hint that bounds one SELECT, which its error message does not always name. */
    public const MYSQL_HINT = 'MAX_EXECUTION_TIME';

    /** Recognize timeout syntax or the corresponding engine error markers. */
    public static function isNamedIn(string $text): bool {
        return stripos($text, self::MYSQL_HINT) !== false
            || stripos($text, ABJ404_Solution_StatementTimeout::MARIADB_VARIABLE) !== false;
    }

    /**
     * Whether an engine error says the statement was stopped by its own time limit. The one owner of that question,
     * read by the retry policy, the diagnostics and the rebuild health gate, so a background job that shrinks or
     * reschedules its work on a timeout does so on every supported engine.
     *
     * wpdb::last_error is mysqli_error(): the server's message with no error number, so the decision rests on the
     * wording each engine uses (the number is matched too, for a caller that supplies one). The wordings are:
     *   MySQL 5.7.8 to 26.10 (3024): "Query execution was interrupted, maximum statement execution time exceeded"
     *   MariaDB 10.1 to 11 (1969):   "Query execution was interrupted (max_statement_time exceeded)"
     *   MariaDB 13 (1969):           "Query was interrupted: execution time limit N sec exceeded"
     * A bare "Query execution was interrupted" (1317) is a statement some other session or the host killed, with no
     * evidence of a deadline, so it is not a timeout.
     *
     * @param string $errorText The engine's error text.
     * @return bool
     */
    public static function isTimeoutError(string $errorText): bool {
        if ($errorText === '') {
            return false;
        }
        return strpos($errorText, '3024') !== false
            || strpos($errorText, '1969') !== false
            || stripos($errorText, 'maximum statement execution time exceeded') !== false
            || preg_match('/execution time limit\b.{0,40}?\bexceeded/i', $errorText) === 1
            || self::isNamedIn($errorText);
    }
}
