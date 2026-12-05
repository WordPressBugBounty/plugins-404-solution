<?php
/** Byte-exact option-row operations ported from 404 Solution's compare-and-swap. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

final class OptionRow
{
    private string $name;
    private Runner $database;
    private bool $noAutoload;
    /** @var (callable(string, DatabaseError): PackageError)|null */
    private $failure;

    /** @internal Access an option through Database::optionRow(). */
    public function __construct(string $name, Runner $database, bool $noAutoload = false, ?callable $failure = null)
    {
        $this->name = $name;
        $this->database = $database;
        $this->noAutoload = $noAutoload;
        $this->failure = $failure;
    }

    /**
     * Read fresh bytes, bypassing WordPress's negative and per-request option caches.
     *
     * @return array{option_value: string, fingerprint: string}|null
     */
    public function read(): ?array
    {
        try {
            [$db, $table] = $this->connection('read');
            $sql = 'SELECT option_value, HEX(option_value) AS fingerprint FROM ' . $table
                . ' WHERE option_name = %s LIMIT 1';
            return $this->database->row('optionRow.read', $db->prepare($sql, $this->name));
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
            $result = $this->database->write('optionRow.swap', $sql, ['expect' => [DatabaseError::DEADLOCK]]);
        } catch (DatabaseError $error) {
            if ($error->kind === DatabaseError::DEADLOCK) {
                return false;
            }
            if ($submitted) {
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
            // The operation key is fixed. esc_html() can read the charset from the options table.
            $error = ErrorClassifier::classify($name, 'WordPress has no valid options table for the current site.');
            throw $error;
        }
        return [$db, $table];
    }

    private function prepareSwap(object $db, string $table, ?string $expected, ?string $value): string
    {
        // The hexadecimal image is ASCII, so column and connection charsets cannot
        // turn different persisted bytes into a match or a false conflict.
        $guard = ' WHERE option_name = %s AND HEX(option_value) = %s';
        if ($value === null) {
            return $db->prepare('DELETE FROM ' . $table . $guard, $this->name, $expected);
        }
        [$literal, $argument] = OptionValueLiteral::build($db, $value, ['table' => $table, 'column' => 'option_value']);
        if ($expected === null) {
            return $db->prepare(
                "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, {$literal}, 'no')",
                $this->name,
                $argument
            );
        }
        $autoload = $this->noAutoload ? ", autoload = 'no'" : '';
        $sql = 'UPDATE ' . $table . ' SET option_value = ' . $literal . $autoload . $guard;
        return $db->prepare($sql, $argument, $this->name, $expected);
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
