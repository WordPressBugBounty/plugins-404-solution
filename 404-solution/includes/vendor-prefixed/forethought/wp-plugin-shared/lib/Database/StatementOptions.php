<?php
/** Interpret the operation options supported by the database API. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** @internal */
final class StatementOptions
{
    /** @var list<string> */
    public array $expect;
    public bool $idempotent;
    /** Whether an INSERT the driver refused as out of sync, and so never sent, is sent once more. */
    public bool $replayOutOfSync;
    public bool $ddl;
    public bool $primary;
    public bool $join;
    public bool $wordpress;
    /** Whether this statement's own failure is reported. Off, the failure, its recovery and its notices are unchanged. */
    public bool $logErrors;
    /** Whether a missing or damaged table is left as it is; its failure is still reported. */
    public bool $skipRepair;
    public ?string $isolation = null;
    public ?int $seconds;
    public ?int $optionLockSeconds = null;
    /** @var callable|null */
    public $fallback = null;

    /** Read and validate one options bag, including its nested timeout keys. */
    public function __construct(string $operation, array $values, ?int $safetyNet = null)
    {
        $keys = ['expect'];
        if ($operation === 'read') {
            $keys = array_merge($keys, ['timeout', 'primary', 'logErrors', 'skipRepair']);
        } elseif ($operation === 'write') {
            $keys = array_merge($keys, ['idempotent', 'replayOutOfSync', 'ddl', 'timeout', 'logErrors', 'skipRepair']);
        } elseif ($operation === 'call') {
            $keys = array_merge($keys, ['idempotent', 'ddl', 'timeout']);
        } elseif ($operation === 'transaction') {
            $keys = array_merge($keys, ['join', 'wordpress', 'isolation']);
        }
        if ($operation === 'write' && array_key_exists('fallback', $values)) {
            self::invalid('fallback', 'A write cannot use a fallback.');
        }
        self::keys($values, $keys, $operation);
        $this->expect = self::kinds(self::default($values, 'expect', []));
        $this->idempotent = $operation === 'read' || self::flag($values, 'idempotent');
        $this->replayOutOfSync = self::flag($values, 'replayOutOfSync');
        $this->ddl = self::flag($values, 'ddl');
        $this->primary = self::flag($values, 'primary');
        $this->join = self::flag($values, 'join');
        $this->wordpress = self::flag($values, 'wordpress');
        $this->logErrors = self::flag($values, 'logErrors', true);
        $this->skipRepair = self::flag($values, 'skipRepair');
        if (array_key_exists('isolation', $values)) {
            if ($values['isolation'] !== 'serializable' || $this->join) {
                self::invalid('isolation', 'Use serializable only when starting a transaction without join.');
            }
            $this->isolation = $values['isolation'];
        }
        $this->seconds = $safetyNet;
        if (array_key_exists('timeout', $values)) {
            if ($operation === 'call') {
                self::invalid('timeout', 'An opaque WordPress call cannot set a statement timeout.');
            }
            $this->timeout($values['timeout'], $operation === 'read');
        }
    }

    /** @param mixed $seconds */
    public static function validSeconds($seconds): bool
    {
        // The MySQL hint takes an unsigned 32-bit millisecond value.
        return is_int($seconds) && $seconds > 0 && $seconds <= min(intdiv(PHP_INT_MAX, 1000), 4294967);
    }

    /** @param mixed $value */
    private function timeout($value, bool $read): void
    {
        if (!is_array($value)) {
            self::invalid('timeout', 'Supply a timeout options array.');
        }
        self::keys($value, ['seconds', 'fallback', 'purpose'], 'timeout');
        $seconds = $value['seconds'] ?? null;
        $diagnostic = ($value['purpose'] ?? null) === 'diagnostic';
        if (!$read) {
            if (!is_int($seconds) || $seconds <= 0 || !$diagnostic || array_key_exists('fallback', $value)) {
                self::invalid('timeout', 'Supply positive whole seconds and a diagnostic purpose for a write.');
            }
            $this->seconds = $seconds;
            return;
        }
        $fallback = $value['fallback'] ?? null;
        if (!self::validSeconds($seconds) || (array_key_exists('fallback', $value) && !is_callable($fallback))
            || (array_key_exists('purpose', $value) && (!$diagnostic || $fallback !== null))
            || (!$diagnostic && $fallback === null)) {
            self::invalid('timeout', 'Supply positive seconds and either a fallback callable or a diagnostic purpose.');
        }
        $this->seconds = $seconds;
        $this->fallback = $fallback;
    }

    /** @param mixed $value @return list<string> */
    private static function kinds($value): array
    {
        if (!is_array($value) || array_values($value) !== $value) {
            self::invalid('expect', 'Supply a list of database error kinds.');
        }
        foreach ($value as $kind) {
            if (!is_string($kind) || !ErrorClassifier::hasKind($kind)) {
                self::invalid('expect', 'Use DatabaseError kind constants.');
            }
        }
        return $value;
    }

    private static function flag(array $values, string $key, bool $default = false): bool
    {
        $value = self::default($values, $key, $default);
        if (!is_bool($value)) {
            self::invalid($key, 'Supply a boolean.');
        }
        return $value;
    }

    /** @param mixed $default @return mixed */
    private static function default(array $values, string $key, $default)
    {
        return array_key_exists($key, $values) ? $values[$key] : $default;
    }

    private static function keys(array $values, array $allowed, string $path): void
    {
        foreach (array_diff_key($values, array_flip($allowed)) as $key => $value) {
            $unknown = new PackageError('DATABASE_OPTION_UNKNOWN', $path . '.' . $key, 'Database option is unrecognized.', 'Remove the unknown option.');
            throw $unknown;
        }
    }

    /**
     * Reject an invalid option value or combination.
     *
     * @param string $hint Fixed developer text.
     */
    public static function invalid(string $key, string $hint): void
    {
        $invalid = new PackageError('DATABASE_OPTION_INVALID', $key, 'Database option is invalid.', $hint);
        throw $invalid;
    }
}
