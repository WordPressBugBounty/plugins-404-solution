<?php
/** An option-row lease and its byte-exact ownership fence. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\OptionRow;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\ServerInteger;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

final class Lease
{
    private Runner $database;
    private Capture $capture;
    private OptionRow $row;
    private string $name;
    private string $optionName;
    private string $token;
    private string $value;
    private int $expires;

    private function __construct(Runner $database, Capture $capture, OptionRow $row, string $name, string $optionName, string $token)
    {
        $this->database = $database;
        $this->capture = $capture;
        $this->row = $row;
        $this->name = $name;
        $this->optionName = $optionName;
        $this->token = $token;
    }

    /** @internal Claim the observed row once, with a fresh token unless continuing the current holder. */
    public static function take(
        Runner $database, Capture $capture, string $name, string $optionName, int $ttlSeconds, ?string $token, callable $unreadable
    ): ?self {
        self::validateTtl($name, $ttlSeconds);
        if ($token !== null && !self::validToken($token)) {
            throw new PackageError('LOCK_OPTION_INVALID', \esc_html($name), 'The lease token is invalid.',
                'Pass the 32 lowercase hex characters from Lease::token(), or omit the token.');
        }
        $database->requireStandalone('lease.acquire');
        $now = self::clock($database, $name);
        $row = $database->optionRow($optionName);
        $stored = $row->read();
        $record = self::decode($stored['option_value'] ?? null);
        if ($stored !== null && $record === null) {
            $unreadable();
        }
        $continuing = $token !== null && $token === ($record['token'] ?? null);
        if ($record !== null && !$continuing && $record['expires'] > $now) {
            return null;
        }
        $lease = new self($database, $capture, $row, $name, $optionName, $continuing ? $token : bin2hex(random_bytes(16)));
        $taken = $continuing ? ($record['taken'] ?? $now) : $now;
        return $lease->persist($stored, $taken, $now + $ttlSeconds) ? $lease : null;
    }

    /** Return this holder's identity for continuation across requests. */
    public function token(): string
    {
        return $this->token;
    }

    /** Return expiry in Unix seconds on the database clock. */
    public function expiresAt(): int
    {
        return $this->expires;
    }

    /** Extend this holder's lease or report that it was lost. */
    public function renew(int $ttlSeconds): bool
    {
        self::validateTtl($this->name, $ttlSeconds);
        $this->database->requireStandalone('lease.renew');
        $now = self::clock($this->database, $this->name);
        $stored = $this->row->read();
        $record = self::decode($stored['option_value'] ?? null);
        if ($stored === null || ($record['token'] ?? null) !== $this->token
            || !$this->persist($stored, $record['taken'] ?? $now, $now + $ttlSeconds)) {
            $this->reportLost('renew');
            return false;
        }
        return true;
    }

    /** Return whether the fingerprint-guarded delete won for this holder. */
    public function release(): bool
    {
        $this->database->requireStandalone('lease.release');
        $stored = $this->row->read();
        $record = self::decode($stored['option_value'] ?? null);
        if ($stored === null || ($record['token'] ?? null) !== $this->token || !$this->row->swap($stored['fingerprint'], null)) {
            $this->reportLost('release');
            return false;
        }
        return true;
    }

    /** SQL condition on a joined options row that still belongs to this live lease. */
    public function predicate(string $alias): string
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $alias) !== 1) {
            throw new PackageError('LOCK_OPTION_INVALID', \esc_html($this->name), 'The lease table alias is invalid.',
                'Pass a SQL alias made of letters, digits and underscores, starting with a letter or underscore.');
        }
        return "`{$alias}`.option_name = '{$this->optionName}' AND " . self::sameBytes("`{$alias}`.option_value", $this->value)
            . " AND UNIX_TIMESTAMP() < {$this->expires}";
    }

    /**
     * SQL condition, for the WHERE clause of any write, that holds only while this lease is live and still the holder's.
     *
     * It needs no join, so it also fences a write to the options table itself: the lease row is read through a derived
     * table, which MySQL materializes (the LIMIT forbids merging) instead of refusing a subquery on the updated table.
     */
    public function condition(): string
    {
        $table = $this->row->tableName();
        return "((SELECT COUNT(*) FROM (SELECT option_value FROM `{$table}` WHERE option_name = '{$this->optionName}' LIMIT 1) AS lease_fence"
            . ' WHERE ' . self::sameBytes('lease_fence.option_value', $this->value) . ') = 1'
            . " AND UNIX_TIMESTAMP() < {$this->expires})";
    }

    /** Whether the stored row is still this holder's and has not expired, read fresh on the database clock. */
    public function isLive(): bool
    {
        $now = self::clock($this->database, $this->name);
        $record = self::decode($this->row->read()['option_value'] ?? null);
        return $record !== null && $record['token'] === $this->token && $record['expires'] > $now;
    }

    /** @param array{option_value: string, fingerprint: string}|null $stored */
    private function persist(?array $stored, int $taken, int $expires): bool
    {
        // The encoder receives only ASCII hex and integers, so the JSON can also be used in a SQL literal.
        $value = \wp_json_encode(['v' => 1, 'token' => $this->token, 'expires' => $expires, 'taken' => $taken]);
        if ($value === false) {
            throw new PackageError('LOCK_UNAVAILABLE', \esc_html($this->name), 'Could not encode the lease record.',
                'Check the WordPress JSON encoder.');
        }
        // An unchanged UPDATE reports zero changed rows even when the fingerprint matches.
        if (($stored['option_value'] ?? null) !== $value && !$this->row->swap($stored['fingerprint'] ?? null, $value)) {
            return false;
        }
        $this->value = $value;
        $this->expires = $expires;
        return true;
    }

    /** @return array{token: string, expires: int, taken: int|null}|null */
    private static function decode(?string $value): ?array
    {
        $record = $value === null ? null : json_decode($value, true);
        if (!is_array($record) || !is_string($record['token'] ?? null) || !self::validToken($record['token'])
            || !is_int($record['expires'] ?? null) || $record['expires'] < 1) {
            return null;
        }
        $taken = $record['taken'] ?? null;
        return ['token' => $record['token'], 'expires' => $record['expires'], 'taken' => is_int($taken) && $taken > 0 ? $taken : null];
    }

    /**
     * Compare all stored bytes with the literal. The literal is the record persist() wrote: ASCII hex and integers, whose bytes
     * are the same in every character set a WordPress options column can have, so a binary comparison needs no character set
     * conversion, no collation, and runs on a server that has no utf8mb4 (MySQL before 5.5.3, MariaDB 5.1).
     */
    private static function sameBytes(string $column, string $literal): string
    {
        return "CAST({$column} AS BINARY) = CAST('{$literal}' AS BINARY)";
    }

    private static function validToken(string $token): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $token) === 1;
    }

    private static function clock(Runner $database, string $name): int
    {
        $row = $database->row('lease.clock', 'SELECT UNIX_TIMESTAMP() AS clock_seconds', ['primary' => true]);
        // Only MySQL's own integer is the clock: a cast would read a boolean true as second 1 and a float as its floor.
        // The round trip refuses digits past PHP's integer range, which (int) would clamp.
        $now = ServerInteger::exact($row['clock_seconds'] ?? null);
        if ($now === null || $now === '0' || (string) (int) $now !== $now) {
            throw new PackageError('LOCK_UNAVAILABLE', \esc_html($name), 'The database did not return a lease clock.',
                'Check the primary database connection and its clock.');
        }
        return (int) $now;
    }

    private static function validateTtl(string $name, int $seconds): void
    {
        if ($seconds < 1 || $seconds > 3600) {
            throw new PackageError('LOCK_OPTION_INVALID', \esc_html($name), 'The lease duration is out of range.',
                'Supply a TTL of 1 to 3600 whole seconds.');
        }
    }

    private function reportLost(string $operation): void
    {
        $this->capture->report('LOCK_LEASE_LOST', ['name' => $this->name, 'operation' => $operation]);
    }
}
