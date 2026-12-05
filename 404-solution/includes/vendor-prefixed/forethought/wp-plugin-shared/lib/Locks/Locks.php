<?php
/** Named exclusion in one request and across requests. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Locks;

interface Locks
{
    /**
     * Run the body while this session holds the named lock for the current site. On a Galera or Percona XtraDB Cluster
     * server, where a named lock cannot exclude, the hold is a lease row and `ttl` (1 to 3600 seconds) sets its lifetime.
     *
     * @template T
     * @param callable(Lock): T $body
     * @param array{wait?: int, reentrant?: bool, ttl?: int} $options
     * @return Held<T>
     */
    public function hold(string $name, callable $body, array $options = []): Held;

    /** Take a lease or renew it with the current holder's token. Null means busy. */
    public function lease(string $name, int $ttlSeconds, ?string $token = null): ?Lease;
}
