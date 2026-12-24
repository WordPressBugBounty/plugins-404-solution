<?php
/** Decide when a failing statement can be repaired and which notice to show. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError as Kind;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use Throwable;

/** @internal */
final class Recovery
{
    private const HOUR = 3600;
    private const DAY = 86400;
    private const HOST_NOTICES = [Kind::READ_ONLY, Kind::DISK_FULL, Kind::QUOTA, Kind::ACCESS_DENIED];
    /** @internal Prefix for the hashed table repair cooldowns. */
    public const REPAIR_PREFIX = 'repair_';
    private const RECOVER_PREFIX = 'recover_';

    private DatabaseSection $config;
    private RecoveryCooldowns $cooldowns;
    private NoticeBoard $notices;
    private SessionLimits $limits;
    private Log $log;

    /** Use the plugin's recovery callbacks and the job's existing sinks. */
    public function __construct(
        DatabaseSection $config, RecoveryCooldowns $cooldowns, NoticeBoard $notices, SessionLimits $limits, Log $log
    ) {
        $this->config = $config;
        $this->cooldowns = $cooldowns;
        $this->notices = $notices;
        $this->limits = $limits;
        $this->log = $log;
    }

    /** Match a base or numbered site prefix plus one of the plugin's table prefixes. */
    public function owns(object $db, DatabaseError $error): bool
    {
        $base = $db->base_prefix ?? $db->prefix ?? '';
        if (!is_string($base) || $base === '' || $error->table === null
            || !$error->belongsToSchema((string) ($db->dbname ?? ''))) {
            return false;
        }
        $physicalBase = RuntimeConfig::physicalTablePrefix($this->config->tablePrefix, $base);
        foreach ($this->config->ownedTables as $prefix) {
            $pattern = '/^' . preg_quote($physicalBase, '/') . '(?:[0-9]+_)?' . preg_quote($prefix, '/') . '[A-Za-z0-9_]*$/D';
            if (preg_match($pattern, $error->table) === 1) {
                return true;
            }
        }
        return false;
    }

    /** Attempt recovery once and return whether the original operation can be retried. */
    public function attempt(object $db, DatabaseError $error): bool
    {
        try {
            if ($error->kind === Kind::TABLE_DAMAGED) {
                return $this->repair($db, $error);
            }
            $callback = $this->config->recover[$error->kind] ?? null;
            if ($callback === null || ($error->table !== null && !$this->owns($db, $error))) {
                return false;
            }
            // Probe first, so a table that is not missing never uses up the hour.
            if (($error->kind === Kind::MISSING_TABLE && !$this->absent($db, $error))
                || !$this->cooldowns->claim(self::RECOVER_PREFIX . $error->kind, self::HOUR)) {
                return false;
            }
            if ($callback($error) !== true) {
                $this->failed($error);
                return false;
            }
            return $error->kind !== Kind::COLLATION_MISMATCH;
        } catch (Throwable $failure) {
            $this->failed($error, $failure);
            return false;
        }
    }

    /** @internal List the recovery cooldowns and derive repair cooldowns from physical table names. */
    public static function stateKeys(array $tables): array
    {
        $kinds = [Kind::MISSING_TABLE, Kind::DISK_FULL, Kind::COLLATION_MISMATCH];
        return array_merge(
            array_map(static fn (string $kind): string => self::RECOVER_PREFIX . $kind, $kinds),
            array_map([self::class, 'repairKey'], $tables)
        );
    }

    private static function repairKey(string $table): string
    {
        return self::REPAIR_PREFIX . hash('sha256', $table);
    }

    /** Record only conditions an administrator can act on. */
    public function notice(object $db, DatabaseError $error): void
    {
        if (in_array($error->kind, self::HOST_NOTICES, true)) {
            $this->notices->record($error->kind, $error);
        } elseif ($error->kind === Kind::TABLE_DAMAGED) {
            $suffix = stripos($error->table ?? '', '#sql') === 0 ? 'temporary' : ($this->owns($db, $error) ? 'own' : 'foreign');
            $this->notices->record('table_damaged_' . $suffix, $error);
        } elseif ($error->kind === Kind::MISSING_TABLE && $this->owns($db, $error)) {
            $this->notices->record('missing_table_own', $error);
        }
    }

    private function repair(object $db, DatabaseError $error): bool
    {
        if (!$this->owns($db, $error) || !$this->cooldowns->claim(self::repairKey((string) $error->table), self::DAY)) {
            return false;
        }
        $sql = $db->prepare(
            'SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $error->table
        );
        $rows = WpdbConnection::query($db, 'database.repair.engine', $sql)['rows'];
        $engine = strtolower((string) ($rows[0]['engine'] ?? ''));
        if (!in_array($engine, ['myisam', 'aria', 'archive', 'csv'], true)) {
            return false;
        }
        $sql = 'REPAIR TABLE `' . $error->table . '`';
        $result = $this->limits->capMetadataWait($db, null, 'REPAIR',
            static fn (): array => WpdbConnection::query($db, 'database.repair', $sql));
        foreach ($result['rows'] as $row) {
            if (($row['Msg_type'] ?? null) === 'status' && ($row['Msg_text'] ?? null) === 'OK') {
                $this->notices->clearRepair($error);
                return true;
            }
        }
        $this->failed($error);
        return false;
    }

    private function absent(object $db, DatabaseError $error): bool
    {
        if (!$this->owns($db, $error)) {
            return false;
        }
        $sql = $db->prepare('SHOW TABLES LIKE %s', $db->esc_like($error->table));
        return $this->limits->capMetadataWait($db, null, 'SHOW',
            static fn (): bool => WpdbConnection::query($db, 'database.recover.table_exists', $sql)['rows'] === []);
    }

    private function failed(DatabaseError $error, ?Throwable $failure = null): void
    {
        try {
            $this->log->write('warning', 'database.recovery_failed', [
                'statement' => $error->key, 'kind' => $error->kind, 'table' => $error->table,
                'driver_code' => $error->driverCode, 'recovery_code' => $failure === null ? null : $failure->getCode(),
            ]);
        } catch (Throwable $sinkError) {
            \ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic::write(new \ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError(
                'DATABASE_RECOVERY_REPORT_FAILED', 'database.recover', 'Could not log a database recovery failure.',
                'Check the configured log sink.', $sinkError
            ));
        }
    }
}
