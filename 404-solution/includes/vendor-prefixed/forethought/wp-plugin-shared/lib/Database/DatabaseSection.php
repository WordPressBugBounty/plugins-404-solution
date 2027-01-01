<?php
/** Validate the plugin's database job configuration without invoking its callbacks. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;

/** @internal */
final class DatabaseSection
{
    /** The read execution default, also used as the shared metadata wait limit. */
    public const DEFAULT_SAFETY_NET_SECONDS = 20;

    /** @var list<string> */
    public array $ownedTables;
    public string $tablePrefix;
    public string $stateKey;
    public string $stateTransient;
    /** @var callable(array, int): mixed The plugin's literal write of the state transient. */
    public $writeState;
    public ?int $safetyNetSeconds;
    /** @var array<string, callable(DatabaseError): bool> */
    public array $recover;
    public array $notices;
    /** Whether a missing table that is not the plugin's own is a warning only once WordPress's own table is confirmed absent. */
    public bool $verifyMissingTables;

    /** Validate and retain the database section of runtime-config.php. */
    public function __construct(array $config, string $tablePrefix)
    {
        self::keys($config, ['ownedTables', 'stateKey', 'stateTransient', 'writeState', 'notices'], ['safetyNetSeconds', 'recover', 'verifyMissingTables'], 'database');
        $prefixes = $config['ownedTables'];
        if (!is_array($prefixes) || array_values($prefixes) !== $prefixes) {
            self::invalid('ownedTables', 'Supply a list of table prefixes.');
        }
        foreach ($prefixes as $prefix) {
            if (!is_string($prefix) || preg_match('/^[A-Za-z0-9_]+$/D', $prefix) !== 1) {
                self::invalid('ownedTables', 'Use nonempty prefixes of letters, digits and underscores.');
            }
        }
        $stateKey = $config['stateKey'];
        if (!is_string($stateKey) || preg_match('/^[a-z0-9_]{1,40}$/D', $stateKey) !== 1) {
            self::invalid('stateKey', 'Use 1 to 40 lowercase letters, digits or underscores.');
        }
        $transient = $config['stateTransient'];
        if (!is_string($transient) || strpos($transient, $stateKey) !== 0 || preg_match('/^[a-z0-9_]{1,172}$/D', $transient) !== 1) {
            self::invalid('stateTransient', 'Use a transient name that starts with database.stateKey.');
        }
        if (!is_callable($config['writeState'])) {
            self::invalid('writeState', 'Supply a callable that writes database.stateTransient as a literal.');
        }
        $timeout = array_key_exists('safetyNetSeconds', $config) ? $config['safetyNetSeconds'] : self::DEFAULT_SAFETY_NET_SECONDS;
        if ($timeout !== null && !StatementOptions::validSeconds($timeout)) {
            self::invalid('safetyNetSeconds', 'Supply positive whole seconds or null.');
        }
        $verify = array_key_exists('verifyMissingTables', $config) ? $config['verifyMissingTables'] : false;
        if (!is_bool($verify)) {
            self::invalid('verifyMissingTables', 'Supply true or false.');
        }
        $this->ownedTables = $prefixes;
        $this->tablePrefix = $tablePrefix;
        $this->stateKey = $stateKey;
        $this->stateTransient = $transient;
        $this->writeState = $config['writeState'];
        $this->safetyNetSeconds = $timeout;
        $this->recover = self::recovery(array_key_exists('recover', $config) ? $config['recover'] : []);
        $this->notices = self::notices($config['notices']);
        $this->verifyMissingTables = $verify;
    }

    /**
     * Report a malformed string after the render-time callback runs.
     *
     * @param string $hint Fixed developer text.
     */
    public static function invalid(string $key, string $hint): void
    {
        $invalid = new ConfigError('CONFIG_INVALID_VALUE', 'database.' . $key, 'Database configuration value is invalid.', $hint);
        throw $invalid;
    }

    private static function keys(array $values, array $required, array $optional, string $path): void
    {
        foreach (array_diff_key($values, array_flip(array_merge($required, $optional))) as $key => $value) {
            $unknown = new ConfigError('CONFIG_UNKNOWN_KEY', $path . '.' . $key, 'Database configuration key is unrecognized.', 'Remove the key.');
            throw $unknown;
        }
        foreach ($required as $key) {
            if (!array_key_exists($key, $values)) {
                $missing = new ConfigError('CONFIG_MISSING_KEY', $path . '.' . $key, 'Database configuration key is missing.', 'Supply the required key.');
                throw $missing;
            }
        }
    }

    /** @param mixed $value @return array<string, callable(DatabaseError): bool> */
    private static function recovery($value): array
    {
        if (!is_array($value)) {
            self::invalid('recover', 'Supply a map of recovery callables.');
        }
        foreach ($value as $kind => $callback) {
            if (!in_array($kind, [DatabaseError::MISSING_TABLE, DatabaseError::DISK_FULL, DatabaseError::COLLATION_MISMATCH], true)
                || !is_callable($callback)) {
                self::invalid('recover.' . $kind, 'Supply a callable for missing_table, disk_full or collation_mismatch.');
            }
        }
        return $value;
    }

    /** @param mixed $value */
    private static function notices($value): array
    {
        if (!is_array($value)) {
            self::invalid('notices', 'Supply a notice configuration array.');
        }
        self::keys($value, ['screen', 'capability', 'strings'], [], 'database.notices');
        foreach (['screen', 'strings'] as $name) {
            if (!is_callable($value[$name])) {
                self::invalid('notices.' . $name, 'Supply a callable.');
            }
        }
        if (!is_string($value['capability']) || trim($value['capability']) === '') {
            self::invalid('notices.capability', 'Supply a nonempty capability name.');
        }
        return $value;
    }
}
