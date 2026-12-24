<?php
/** Named exclusion in one request and across requests. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks;

interface Locks
{
    /**
     * Run the body while this session holds the named lock for the current site. On a Galera or Percona XtraDB Cluster
     * server, where a named lock cannot exclude, the hold is a lease row and `ttl` (1 to 3600 seconds) sets its lifetime.
     * The body's Lock reports whether the hold borrowed an active scope of the same logical name via isBorrowed().
     *
     * `previous` is for a release that moves here from its own GET_LOCK: during an update a request that booted on the
     * published release still asks only for that release's name. It is an SQL expression yielding that name, prepared by
     * the caller and sent as written, never a bare string. The hold then owns that name too, and busy means either one
     * was held. On a server that keeps one name per session (before MySQL 5.7.5 and MariaDB 10.0.2) it takes `previous`
     * alone, so our other plugins' coarse lock does not exclude this scope there. Remove the option once no published
     * release asks for the name.
     *
     * @template T
     * @param callable(Lock): T $body
     * @param array{wait?: int, reentrant?: bool, ttl?: int, previous?: string} $options
     * @return Held<T>
     */
    public function hold(string $name, callable $body, array $options = []): Held;

    /** Take a lease or renew it with the current holder's token. Null means busy. */
    public function lease(string $name, int $ttlSeconds, ?string $token = null): ?Lease;
}
