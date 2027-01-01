<?php
/** Report a named database failure using only redacted metadata. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capture;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class Reporting
{
    private Log $log;
    private Capture $capture;
    private array $logged = [];

    /** Use the existing runtime sinks. */
    public function __construct(Log $log, Capture $capture)
    {
        $this->log = $log;
        $this->capture = $capture;
    }

    /** @return array<string, int|string|null> */
    public static function statement(?string $sql): array
    {
        return [
            'sql_verb' => $sql === null ? 'CALL' : self::verb($sql),
            'sql_length' => $sql === null ? null : strlen($sql),
            'sql_id' => $sql === null ? null : substr(hash('sha256', $sql), 0, 12),
        ];
    }

    /** @internal A pattern fragment for the whitespace and ordinary comments that can precede a statement. */
    public const LEADING = '(?:\s+|/\*(?:.|\n)*?\*/|(?:--(?=\s)|\#)[^\r\n]*[\r\n])*';

    /** Read the leading SQL verb after ordinary comments. */
    public static function verb(string $sql): string
    {
        return preg_match('~^' . self::LEADING . '([A-Z]+)\b~i', $sql, $match) === 1
            ? strtoupper($match[1]) : '';
    }

    /**
     * Record the outcome with its engine, database code and redacted summary.
     *
     * @param string|null $level 'error' captures a failure its kind would only log; any other level is only logged.
     */
    public function record(DatabaseError $error, array $statement, string $version, int $attempt, bool $recovered, ?string $level = null): void
    {
        $local = $level !== 'error'
            && ($level !== null || $error->infrastructure || $error->kind === DatabaseError::REDUNDANT_SCHEMA_CHANGE);
        $key = $error->kind . ':' . $error->key;
        if ($local && isset($this->logged[$key])) {
            return;
        }
        $context = $statement + [
            'statement' => $error->key, 'kind' => $error->kind, 'driver_code' => $error->driverCode,
            'sqlstate' => $error->sqlState, 'table' => $error->table, 'version' => $version,
            'engine' => $version === '' ? null : (stripos($version, 'MariaDB') === false ? 'mysql' : 'mariadb'),
            'attempt' => $attempt, 'recovered' => $recovered, 'summary' => $error->summary,
        ];
        try {
            if ($local) {
                $this->logged[$key] = true;
                $this->log->write($level ?? 'warning', 'database.' . $error->kind, $context);
            } else {
                $this->capture->report((string) $error->getCode(), $context, $error);
            }
        } catch (Throwable $cause) {
            Diagnostic::write(new PackageError('DATABASE_REPORT_FAILED', 'database', 'Could not record a database failure.',
                'Check the configured log and capture sinks.', $cause));
        }
    }
}
