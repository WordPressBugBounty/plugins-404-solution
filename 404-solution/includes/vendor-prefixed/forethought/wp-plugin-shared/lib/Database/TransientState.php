<?php
/** Keep recovery state available during an outage of the backing option store. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class TransientState
{
    private string $prefix;
    private array $values = [];

    /** Use only the names configured by the consuming plugin. */
    public function __construct(string $prefix)
    {
        $this->prefix = $prefix;
    }

    /** @internal Derive exact transient names from the job's state key and current table inventory. */
    public static function uninstallNames(string $prefix, array $tables): array
    {
        $keys = array_merge(NoticeBoard::stateKeys(), Recovery::stateKeys($tables), [StatementLimits::UNSUPPORTED]);
        return array_map(static fn (string $key): string => $prefix . $key, $keys);
    }

    /** @return mixed */
    public function read(string $key)
    {
        $scope = $this->scopeKey($key);
        if (!array_key_exists($scope, $this->values)) {
            $this->values[$scope] = $this->run('read', fn () => \get_transient($this->prefix . $key));
        }
        return $this->values[$scope];
    }

    /** @param mixed $value */
    public function write(string $key, $value, int $ttl): void
    {
        $this->values[$this->scopeKey($key)] = $value;
        $this->run('write', fn () => \set_transient($this->prefix . $key, $value, $ttl));
    }

    /** Remove persistent and request-local state. */
    public function clear(string $key): void
    {
        $this->values[$this->scopeKey($key)] = false;
        $this->run('clear', fn () => \delete_transient($this->prefix . $key));
    }

    /** Reserve one attempt per request and TTL window. */
    public function claim(string $key, int $ttl): bool
    {
        if ($this->read($key) !== false) {
            return false;
        }
        $this->write($key, true, $ttl);
        return true;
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
