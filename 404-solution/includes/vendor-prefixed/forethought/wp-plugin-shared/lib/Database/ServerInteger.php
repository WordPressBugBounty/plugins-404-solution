<?php
/** Read a database answer that MySQL returns as a non-negative integer, and nothing else. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database;

/**
 * @internal
 *
 * mysqli and PDO return an integer column as a digit string in text mode and as an int with native types. A cast
 * accepts far more: (string) 1.0 and (string) true are both '1', (string) 0.0 is '0', and (int) '7 ' is 7. A decision
 * taken on such an answer (a lock held, busy or released, a lease clock, the rows left after a delete) must refuse it
 * instead, so this reads only the two shapes a MySQL driver produces.
 */
final class ServerInteger
{
    /**
     * The answer as canonical decimal digits, or null when it is not exactly a non-negative integer.
     *
     * Canonical means no sign, padding or leading zero, so comparing the strings compares the integers.
     *
     * @param mixed $answer One column value as WpdbConnection::query() returned it.
     */
    public static function exact($answer): ?string
    {
        if (is_int($answer)) {
            return $answer >= 0 ? (string) $answer : null;
        }
        return is_string($answer) && preg_match('/^(?:0|[1-9][0-9]*)$/D', $answer) === 1 ? $answer : null;
    }
}
