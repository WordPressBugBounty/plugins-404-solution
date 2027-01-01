<?php
/** Byte-exact option-row operations ported from 404 Solution's compare-and-swap. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

final class OptionRow
{
    private const NATIVE_FLOOR_PACKET_BYTES = 1048576;

    private string $name;
    private OptionRowStatements $database;
    private bool $noAutoload;
    /** @var (callable(string, DatabaseError): PackageError)|null */
    private $failure;

    /** @internal Access an option through Database::optionRow(). */
    public function __construct(string $name, OptionRowStatements $database, bool $noAutoload = false, ?callable $failure = null)
    {
        $this->name = $name;
        $this->database = $database;
        $this->noAutoload = $noAutoload;
        $this->failure = $failure;
    }

    /**
     * Read connection-encoded bytes, bypassing WordPress's negative and per-request option caches.
     * Check exact before comparing option_value with an expected value. The fingerprint covers the stored bytes.
     *
     * @return array{option_value: string, fingerprint: string, exact: bool}|null
     */
    public function read(): ?array
    {
        try {
            [$db, $table] = $this->connection('read');
            $charset = OptionValueLiteral::connectionCharset($db);
            $comparison = ServerVersion::optionComparisonCharset($this->database->version(false));
            $value = 'CONVERT(option_value USING ' . $charset . ')';
            $sql = 'SELECT CAST(' . $value . ' AS BINARY) AS option_value, HEX(option_value) AS fingerprint,'
                . ' CAST(CONVERT(' . $value . ' USING ' . $comparison . ') AS BINARY)'
                . ' = CAST(CONVERT(option_value USING ' . $comparison . ') AS BINARY) AS exact'
                . ' FROM ' . $table . ' WHERE option_name = %s LIMIT 1';
            $row = $this->database->readOptionRow($db->prepare($sql, $this->name));
            if ($row !== null) {
                $row['exact'] = ServerInteger::exact($row['exact'] ?? null) === '1';
            }
            return $row;
        } catch (DatabaseError $error) {
            // Built before the throw because WPCS cannot escape a Throwable argument; its text is escaped (docs/exception-escaping.md).
            $translated = $this->translate('read', $error);
            throw $translated;
        }
    }

    /** The current site's options table, validated for use inside a SQL statement. */
    public function tableName(): string
    {
        return $this->connection('table')[1];
    }

    /**
     * Insert if absent, replace an observed value, or delete an observed value.
     *
     * @param string|null $expectedFingerprint Hex of the original stored bytes, or null for absence.
     * @param string|null $value New serialized option, or null to delete.
     * @return bool Whether this mutation won the compare-and-swap.
     */
    public function swap(?string $expectedFingerprint, ?string $value): bool
    {
        $this->database->requireStandalone('optionRow.swap');
        if ($expectedFingerprint === null && $value === null) {
            return $this->read() === null;
        }
        $submitted = false;
        try {
            [$db, $table] = $this->connection('write');
            $sql = $this->prepareSwap($db, $table, $expectedFingerprint, $value);
            $submitted = true;
            // A cluster node answers the loser of two concurrent writes of one row with a deadlock error and applies
            // nothing: certification is the compare-and-swap there, so that answer is a lost race, not a failure.
            $result = $this->database->writeOptionRow($sql, $table);
        } catch (DatabaseError $error) {
            if ($error->kind === DatabaseError::DEADLOCK) {
                return false;
            }
            // A statement refused for its size was never sent, so no cached value can be stale.
            if ($submitted && $error->getCode() !== OptionPacket::REFUSED) {
                $this->invalidateAfterFailure();
            }
            // Built before the throw because WPCS cannot escape a Throwable argument; its text is escaped (docs/exception-escaping.md).
            $translated = $this->translate('write', $error);
            throw $translated;
        }
        if ($result->affected !== 0) {
            $this->invalidateCache();
        }
        return $result->affected === 1;
    }

    /**
     * Apply a rerunnable update to current bytes and retry a lost race.
     *
     * @param callable(?string): ?string $change
     * @return string|null The committed bytes, or null for absence.
     */
    public function update(callable $change, int $attempts = 5): ?string
    {
        $this->database->requireStandalone('optionRow.update');
        if ($attempts < 1) {
            throw new PackageError('DATABASE_OPTION_INVALID', 'optionRow.update.attempts',
                'The option update needs at least one attempt.', 'Supply a positive attempt count.');
        }
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $row = $this->read();
            if ($row !== null && !$row['exact']) {
                $option = htmlspecialchars($this->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
                $unrepresentable = new PackageError('DATABASE_OPTION_UNREPRESENTABLE', 'optionRow.update',
                    'The value of option ' . $option . ' cannot be represented in the connection character set.',
                    'Align the WordPress database connection character set with the options column.');
                throw $unrepresentable;
            }
            $current = $row['option_value'] ?? null;
            $next = $change($current);
            if ($next === $current || $this->swap($row['fingerprint'] ?? null, $next)) {
                return $next;
            }
        }
        throw DatabaseError::unclassified(
            'optionRow.update',
            'DATABASE_OPTION_CONTENDED',
            'The option changed during every update attempt.',
            'Retry the option update after the competing writer finishes.'
        );
    }

    /** @return array{0: object, 1: string} */
    private function connection(string $operation): array
    {
        $name = 'optionRow.' . $operation;
        $db = WpdbConnection::current($name);
        $table = $db->options ?? null;
        if (!is_string($table) || preg_match('~\A[A-Za-z0-9_]+\z~', $table) !== 1) {
            $error = DatabaseError::unclassified(
                $name,
                'DATABASE_OPTIONS_TABLE_INVALID',
                'WordPress has no valid options table for the current site.',
                'Check the table prefix and any database drop-in (wp-content/db.php) that sets $wpdb->options.'
            );
            throw $error;
        }
        return [$db, $table];
    }

    private function prepareSwap(object $db, string $table, ?string $expected, ?string $value): string
    {
        // The hexadecimal image is ASCII, so column and connection charsets cannot
        // turn different persisted bytes into a match or a false conflict.
        $guard = ' WHERE option_name = %s AND HEX(option_value) = ';
        if ($value === null) {
            return $db->prepare('DELETE FROM ' . $table . $guard . '%s', $this->name, $expected);
        }
        [$literal, $argument] = OptionValueLiteral::build($db, $value, ['table' => $table, 'column' => 'option_value']);
        if ($expected === null) {
            return $db->prepare(
                "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, {$literal}, 'no')",
                $this->name,
                $argument
            );
        }
        $update = 'UPDATE ' . $table . ' SET option_value = ';
        $tail = ($this->noAutoload ? ", autoload = 'no'" : '') . $guard;
        $prepared = $db->prepare($update . $literal . $tail . '%s', $argument, $this->name, $expected);
        // COM_QUERY adds one byte. Compact canonical ASCII fingerprints when the stock floor may refuse the packet.
        if (strlen($prepared) + 1 < self::NATIVE_FLOOR_PACKET_BYTES || strlen($expected) % 2 !== 0
            || strspn($expected, '0123456789ABCDEF') !== strlen($expected)) {
            return $prepared;
        }
        $bytes = hex2bin($expected);
        if ($bytes === false || preg_match('/[^\x00-\x7f]/', $bytes) !== 0) {
            return $prepared;
        }
        $tail .= 'HEX(_binary %s)';
        $compact = $db->prepare($update . $literal . $tail, $argument, $this->name, $bytes);
        $length = intdiv(strlen($value), 2);
        if (strlen($compact) + 1 < self::NATIVE_FLOOR_PACKET_BYTES || $literal !== '%s' || $length === 0) {
            return $compact;
        }

        // A claim changes the serialized fields around the report. Reuse an identical region of the guarded row
        // to keep a second copy of the large report body out of the packet.
        $middle = intdiv($length, 2);
        $offset = strpos($bytes, substr($value, $middle, $length));
        if ($offset === false) {
            return $compact;
        }
        // Slice the stored bytes, then interpret them in the connection charset just like the adjacent literals.
        $splice = 'CONCAT(%s, CAST(SUBSTRING(CAST(option_value AS BINARY), %d, %d) AS CHAR), %s)';
        $spliced = $db->prepare($update . $splice . $tail,
            substr($value, 0, $middle), $offset + 1, $length, substr($value, $middle + $length), $this->name, $bytes);
        return strlen($spliced) + 1 < self::NATIVE_FLOOR_PACKET_BYTES ? $spliced : $compact;
    }

    private function translate(string $operation, DatabaseError $error): PackageError
    {
        return $this->failure === null ? $error : ($this->failure)($operation, $error);
    }

    private function invalidateAfterFailure(): void
    {
        try {
            // A connection loss can leave the write outcome unknown.
            $this->invalidateCache();
        } catch (Throwable $error) {
            Diagnostic::write(new PackageError('DATABASE_OPTION_CACHE_FAILED', 'optionRow',
                'Could not invalidate the option cache after a failed write.', 'Check the object cache.', $error));
        }
    }

    private function invalidateCache(): void
    {
        \wp_cache_delete($this->name, 'options');
        \wp_cache_delete('notoptions', 'options');
        $all = \wp_cache_get('alloptions', 'options');
        if (is_array($all) && array_key_exists($this->name, $all)) {
            \wp_cache_delete('alloptions', 'options');
        }
    }
}
