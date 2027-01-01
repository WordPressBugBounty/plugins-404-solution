<?php
/** A classified database failure whose public fields are safe to report. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

final class DatabaseError extends PackageError
{
    public const CONNECTION_LOST = 'connection_lost';
    public const OUT_OF_SYNC = 'out_of_sync';
    public const DEADLOCK = 'deadlock';
    public const LOCK_WAIT_TIMEOUT = 'lock_wait_timeout';
    public const RECORD_CHANGED = 'record_changed';
    public const TIMEOUT = 'timeout';
    public const READ_ONLY = 'read_only';
    public const DISK_FULL = 'disk_full';
    public const QUOTA = 'quota';
    public const ACCESS_DENIED = 'access_denied';
    public const OUT_OF_MEMORY = 'out_of_memory';
    public const PACKET_TOO_LARGE = 'packet_too_large';
    public const CLUSTER_NOT_READY = 'cluster_not_ready';
    public const TABLE_DAMAGED = 'table_damaged';
    public const MISSING_TABLE = 'missing_table';
    public const COLLATION_MISMATCH = 'collation_mismatch';
    public const DUPLICATE_KEY = 'duplicate_key';
    public const REDUNDANT_SCHEMA_CHANGE = 'redundant_schema_change';
    public const TABLE_ALREADY_EXISTS = 'table_already_exists';
    public const INVALID_DATA = 'invalid_data';
    public const SYNTAX = 'syntax';
    public const UNKNOWN = 'unknown';

    public string $kind;
    public ?int $driverCode;
    public ?string $sqlState;
    public ?string $table;
    public string $summary;
    public bool $infrastructure;
    private ?string $schema;

    /** @internal Construct from classified and redacted driver diagnostics with an optional cause. */
    public function __construct(string $name, string $kind, array $details = [])
    {
        $this->kind = $kind;
        $this->driverCode = $details['driverCode'] ?? null;
        $this->sqlState = $details['sqlState'] ?? null;
        $this->table = $details['table'] ?? null;
        $this->summary = $details['summary'] ?? 'Database error';
        $this->infrastructure = $details['infrastructure'] ?? false;
        $this->schema = $details['schema'] ?? null;
        parent::__construct(
            $details['code'] ?? 'DATABASE_' . strtoupper($kind),
            $name,
            $this->summary,
            $details['hint'] ?? 'Check this named database operation.',
            $details['cause'] ?? null
        );
    }

    /**
     * @internal Build an unclassified failure from fixed developer text, such as a refused or exhausted operation.
     *
     * A named constructor rather than a kind constant argument, so the throw statement carries only the operation name.
     */
    public static function unclassified(string $name, string $code, string $summary, string $hint): self
    {
        return new self($name, self::UNKNOWN, ['code' => $code, 'summary' => $summary, 'hint' => $hint]);
    }

    /**
     * @internal The failure of a rollback, carrying the native cause's classification and the failure that required it.
     */
    public static function rollbackFailed(string $name, ?self $native, \Throwable $primary): self
    {
        $details = [
            'code' => 'DATABASE_ROLLBACK_FAILED',
            'driverCode' => $native->driverCode ?? null,
            'sqlState' => $native->sqlState ?? null,
            'summary' => $native->summary ?? 'Could not roll back the database transaction.',
            'infrastructure' => $native->infrastructure ?? false,
            'cause' => $primary,
        ];
        $kind = $native->kind ?? self::UNKNOWN;
        // PHP can record the helper's arguments, including the native error's own trace.
        $native = null;
        return new self($name, $kind, $details);
    }

    /**
     * @internal A qualified name from another schema cannot authorize recovery here.
     *
     * @param bool $foldCase Whether the server treats names that differ only by case as one name.
     */
    public function belongsToSchema(string $schema, bool $foldCase = false): bool
    {
        return $this->schema === null || $this->schema === $schema
            || ($foldCase && strcasecmp($this->schema, $schema) === 0);
    }
}
