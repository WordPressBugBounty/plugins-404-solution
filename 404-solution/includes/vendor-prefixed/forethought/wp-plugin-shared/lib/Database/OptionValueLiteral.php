<?php
/** Prepared SQL expressions for option bytes on a WordPress connection. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use SplObjectStorage;

final class OptionValueLiteral
{
    /**
     * Return a SQL expression and its single prepare argument.
     *
     * Supply a target column for assignments. Omit it for comparison operands
     * and apply the statement's existing comparison encoding to the expression.
     *
     * @param array{table: string, column: string}|null $target
     * @return array{0: string, 1: string}
     */
    public static function build(object $db, string $value, ?array $target = null): array
    {
        if (preg_match('/[^\x00-\x7f]/', $value) === 0) {
            return ['%s', $value];
        }
        $charset = self::connectionCharset($db);
        if ($target !== null) {
            self::validateAssignment($db, $target['table'], $target['column'], $value);
        }
        // Keep the SQL ASCII for wpdb's table-level check and let the server
        // interpret the original bytes in the same charset as a plain literal.
        return ['CONVERT(UNHEX(%s) USING ' . $charset . ')', bin2hex($value)];
    }

    /** @internal Return the validated charset for SQL that converts to or from connection bytes. */
    public static function connectionCharset(object $db): string
    {
        $charset = $db->charset ?? '';
        if (!$charset) {
            // Separate wpdb instances can have different default encodings.
            static $fallbacks;
            $fallbacks ??= new SplObjectStorage();
            if (!isset($fallbacks[$db])) {
                $fallbacks[$db] = WpdbConnection::scope(
                    $db,
                    'optionValue.connectionCharset',
                    static fn () => $db->get_var('SELECT @@character_set_connection')
                );
            }
            $charset = $fallbacks[$db];
        }
        if (!is_string($charset) || preg_match('/\A[a-z0-9_]+\z/', $charset) !== 1) {
            throw new PackageError('OPTION_CONNECTION_CHARSET_INVALID', 'optionValue.connectionCharset',
                'The database connection did not report a valid character set name.',
                'Check the WordPress database connection character set.');
        }
        return $charset;
    }

    private static function validateAssignment(object $db, string $table, string $column, string $value): void
    {
        // WordPress may run a conversion query containing the value during validation.
        $previous = $db->suppress_errors(true);
        try {
            $validated = MysqliReports::withoutErrorWarnings(
                static fn () => $db->strip_invalid_text_for_column($table, $column, $value)
            );
            if ($validated === $value) {
                return;
            }
            $charset = MysqliReports::withoutErrorWarnings(static fn () => $db->get_col_charset($table, $column));
        } finally {
            $db->suppress_errors($previous);
        }
        $message = sprintf('WordPress refused a %d-byte value for %s.%s (column charset: %s).',
            strlen($value), $table, $column, is_string($charset) ? $charset : 'unknown');
        $refused = new PackageError('OPTION_VALUE_CHARSET_REFUSED', 'optionValue.assignment',
            htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false),
            'Use a value representable in the option column character set.');
        throw $refused;
    }
}
