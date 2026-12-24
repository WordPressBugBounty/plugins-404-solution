<?php
/** Keep recovery state available during an outage of the backing option store. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\DeclaredName;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/**
 * Every key lives in the one transient the plugin declares and writes, each with its own expiry.
 *
 * @internal
 */
final class TransientState
{
    private string $name;
    /** @var callable(array, int): mixed */
    private $writer;
    private array $values = [];

    /** Use only the name and the write configured by the consuming plugin. */
    public function __construct(string $name, callable $writer)
    {
        $this->name = $name;
        $this->writer = $writer;
    }

    /** @return mixed */
    public function read(string $key, bool $load = true)
    {
        $scope = $this->scopeKey($key);
        if (!array_key_exists($scope, $this->values)) {
            if (!$load) {
                return false;
            }
            $this->values[$scope] = $this->run('read', fn () => $this->stored()[$key]['value'] ?? false);
        }
        return $this->values[$scope];
    }

    /** @param mixed $value */
    public function write(string $key, $value, int $ttl): void
    {
        $this->values[$this->scopeKey($key)] = $value;
        $this->run('write', function () use ($key, $value, $ttl): void {
            $this->save([$key => ['value' => $value, 'until' => time() + $ttl]] + $this->stored());
        });
    }

    /** Remove persistent and request-local state. */
    public function clear(string $key): void
    {
        $this->values[$this->scopeKey($key)] = false;
        $this->run('clear', function () use ($key): void {
            $entries = array_diff_key($this->stored(), [$key => true]);
            if ($entries === []) {
                \delete_transient($this->name);
                return;
            }
            $this->save($entries);
        });
    }

    /** The unexpired entries of the stored transient. */
    private function stored(): array
    {
        $record = \get_transient($this->name);
        $now = time();
        return array_filter(is_array($record) ? $record : [], static fn ($entry): bool =>
            is_array($entry) && is_int($entry['until'] ?? null) && $entry['until'] > $now);
    }

    /** Keep the transient until its longest-lived entry expires. */
    private function save(array $entries): void
    {
        ($this->writer)($entries, max(1, max(array_column($entries, 'until')) - time()));
        DeclaredName::stored(\get_transient($this->name), $entries, 'database.writeState');
    }

    private function scopeKey(string $key): string
    {
        global $wpdb;
        return (string) ($wpdb->prefix ?? '') . ':' . $key;
    }

    /** @return mixed */
    private function run(string $operation, callable $callback)
    {
        try {
            $name = 'database.state.' . $operation;
            return WpdbConnection::scope(WpdbConnection::current($name), $name, $callback);
        } catch (Throwable $error) {
            Diagnostic::write(new PackageError('DATABASE_STATE_FAILED', 'database.state.' . $operation,
                'Could not persist database recovery state.', 'Check availability of the WordPress option or object cache store.', $error));
            return false;
        }
    }
}
