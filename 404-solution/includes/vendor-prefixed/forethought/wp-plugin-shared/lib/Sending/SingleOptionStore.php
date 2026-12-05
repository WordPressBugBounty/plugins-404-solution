<?php
/** Atomic persistence for one non-autoloaded outbox option. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\DatabaseError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\OptionRow;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** Preserve the existing option envelope and retry a mutation against fresh bytes. */
final class SingleOptionStore
{
    private const MAX_ATTEMPTS = 5;

    private OptionRow $row;
    private string $name;

    /** Bind the plugin's option on the current WordPress site. */
    public function __construct(string $name)
    {
        $this->name = $name;
        $this->row = new OptionRow($name, new Runner(), true, static fn (string $operation, DatabaseError $error): PackageError => new PackageError(
            'SENDING_OPTION_DATABASE_FAILED',
            'sending.option.' . $operation,
            'The outbox option operation failed.',
            'Check write access and capacity for the current WordPress options table.',
            $error
        ));
    }

    /** The owned option name used by the uninstall inventory. */
    public function name(): string
    {
        return $this->name;
    }

    /** Read one current option value without relying on WordPress's per-request cache. */
    public function read(): array
    {
        return $this->decode($this->row->read());
    }

    /**
     * Mutate the option by reference and return the result of the winning decision.
     *
     * The callback may run again after a competing write and must not do I/O.
     *
     * @template T
     * @param callable(array &$value): T $change
     * @return T
     */
    public function mutate(callable $change)
    {
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $row = $this->row->read();
            $before = $this->decode($row);
            $after = $before;
            $result = $change($after);
            if ($after === $before) {
                return $result;
            }
            $after['items'] = array_values($after['items']);
            if ($this->row->swap($row['fingerprint'] ?? null, serialize($after))) {
                return $result;
            }
        }
        throw new PackageError(
            'SENDING_OPTION_CONFLICT',
            'sending.option.mutate',
            'The outbox option changed during each write attempt.',
            'Retry the outbox operation.'
        );
    }

    private function decode(?array $row): array
    {
        if ($row === null) {
            return ['schema_version' => 1, 'items' => []];
        }
        $raw = $row['option_value'];
        $value = strpos($raw, 'a:') === 0 ? @unserialize($raw, ['allowed_classes' => false]) : null;
        if (!is_array($value) || !is_array($value['items'] ?? null)) {
            throw new PackageError(
                'SENDING_OPTION_INVALID',
                'sending.option.items',
                'The existing outbox option does not contain an items array.',
                'Check the configured option name and stored outbox value.'
            );
        }
        return $value;
    }
}
