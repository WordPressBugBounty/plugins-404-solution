<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Lock;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Connection-owned serialization of one site's redirect graph.
 *
 * Source locks cannot protect reciprocal edges with different sources. This
 * lock covers the whole graph, including the empty graph, without requiring
 * InnoDB, a schema migration, or a transaction that could commit a caller's
 * transaction. The SQL ownership predicate fences reconnect/retry writes.
 * The named lock itself (acquisition, same-name borrowing, checked release) belongs to the shared runtime's locks job;
 * the lock name is scoped to the current database and table prefix, so another site of a network has its own graph.
 * // allow-no-test-found: exercised through real REST requests in RestApiRedirectRefusedWriteTest
 */
final class ABJ404_Solution_RedirectGraphLock {
    /** @var string Logical name of the shared lock for the redirect graph. */
    private const NAME = 'redirect-graph';
    private const LOST = 'Redirect graph lock lost: database connection changed during admission or mutation.';
    /** @var self|null The graph owner installed for the active callback. */
    private static $activeOwner = null;
    /** @var array{owner: self, marker: ?string}|null Session proof for the active import batch. */
    private static $importSession = null;
    /** @var string */
    private $table;
    /** @var string Prepared SQL expression for the name held by 4.4.x. */
    private $releasedName;
    /** @var string|null The SQL fence while withOwnership() runs its operation; null before and after. */
    private $predicate = null;

    /** @param string $table Physical redirects table used to scope the released lock. */
    public function __construct(string $table) {
        global $wpdb;
        // DAO-bypass-approved: prepare the released name on the active connection.
        $name = $wpdb->prepare(
            "CONCAT('abj404:graph:', LEFT(SHA2(CONCAT(DATABASE(), ':', %s), 256), 48))", $table
        );
        if (!is_string($name) || $name === '') {
            throw new ABJ404_Solution_StatementPreparationException('the redirect graph lock name');
        }
        $this->table = $table;
        $this->releasedName = $name;
    }

    /**
     * Released surface (4.4.2 callers acquire and release in two calls). A request that began on the released code and
     * reaches this class after the update replaced its file gets a refusal, which every caller already handles as a
     * failed mutation, instead of an undefined method.
     *
     * @return string Always a refusal message.
     */
    public function acquire(): string {
        return 'Redirect graph lock unavailable: this request began on an earlier plugin release; retry the change.';
    }

    /** Released surface: a refused acquisition holds nothing, so there is nothing to release. */
    public function release(): string {
        return '';
    }

    /** The root acquisition for the current callback, including during a borrow. */
    public static function activeOwner(): ?self {
        return self::$activeOwner;
    }

    /** Outside withOwnership() nothing is owned, so the predicate refuses every write. */
    public function ownershipPredicate(): string {
        return $this->predicate ?? '1 = 0';
    }

    public function isOwned(): bool {
        return $this->predicate !== null && self::predicateIsOwned($this->ownershipPredicate());
    }

    /** Confirm ownership on the primary that will perform a guarded write. */
    public static function predicateIsOwned(string $predicate): bool {
        global $wpdb;
        if (!is_object($wpdb)) {
            return false;
        }
        // DAO-bypass-approved: observe ownership on the connection that will perform the mutation.
        $answer = ABJ404_Solution_DatabaseDriverCallFallback::readPrimaryVar($wpdb, 'SELECT ' . $predicate);
        return ($answer === 1 || $answer === '1') && ($wpdb->last_error ?? '') === '';
    }

    /** Enable conditional CSV inserts only on the owned primary session. @param callable():void $operation */
    public static function withImportSession(string $table, callable $operation): void {
        global $wpdb;
        $outer = self::$importSession;
        if ($outer !== null) {
            // Nested imports use ordinary admission and must leave the outer database marker intact.
            self::$importSession = array('owner' => $outer['owner'], 'marker' => null);
            try {
                $operation();
            } finally {
                self::$importSession = $outer;
            }
            return;
        }
        $owner = self::$activeOwner;
        if ($owner === null || $owner->table !== $table || !is_object($wpdb)) {
            $operation();
            return;
        }

        $token = "'" . bin2hex(random_bytes(16)) . "'";
        $marker = '@abj404_import_batch = ' . $token;
        $confirmed = ABJ404_Solution_DatabaseDriverCallFallback::preservingResult($wpdb, static function () use ($wpdb, $owner, $marker): bool {
            $printer = ABJ404_Solution_DatabaseDriverCall::suppressPrinter($wpdb, true);
            try {
                // DAO-bypass-approved: keep the bookkeeping marker on the connection holding graph ownership.
                $set = ABJ404_Solution_DatabaseDriverCall::query($wpdb, 'SET ' . $marker);
                return ($set === 0 || $set === true) && ($wpdb->last_error ?? '') === ''
                    && self::predicateIsOwned('(' . $owner->ownershipPredicate() . ' AND ' . $marker . ')')
                    && is_object($wpdb->dbh ?? $wpdb->pdo ?? null);
            } finally {
                ABJ404_Solution_DatabaseDriverCall::restorePrinter($wpdb, $printer);
            }
        });
        if (!$confirmed) {
            $operation();
            return;
        }

        self::$importSession = array('owner' => $owner, 'marker' => $marker);
        try {
            $operation();
        } finally {
            // A replacement session cannot satisfy the marker, even if a lease survived the reconnect.
            // The synchronous caller can no longer emit SQL with this value after the callback exits.
            self::$importSession = null;
        }
    }

    public static function importPredicateFor(string $table): ?string {
        $scope = self::$importSession;
        if ($scope === null || $scope['marker'] === null || $scope['owner'] !== self::$activeOwner
            || $scope['owner']->table !== $table) {
            return null;
        }
        return '(' . $scope['owner']->ownershipPredicate() . ' AND ' . $scope['marker'] . ')';
    }

    /**
     * Run one mutation while this connection owns the graph lock.
     *
     * A nested borrow keeps the rules cached under the outer lock. A fresh acquisition discards cached rules because
     * another writer may have changed them before this scope gained ownership.
     *
     * @template T of int|string
     * @param callable(): T $operation
     * @param array{onFailure: callable(string): T, onReleaseFailure?: callable(string): void} $failureHandlers
     *        `onFailure` answers a lock that was not acquired or was lost. `onReleaseFailure` is accepted for callers
     *        of the earlier release and is not called: the locks job reports a release it could not confirm itself.
     * @return T
     */
    public function withOwnership(callable $operation, array $failureHandlers) {
        global $wpdb;
        $owner = self::$activeOwner;
        if ($owner !== null && $owner->table === $this->table && $owner->isOwned()) {
            // The live fence covers this write, including the previous release's lock name when present.
            $value = $this->runOwned($owner, $owner->ownershipPredicate(), $operation);
            return $value ?? $failureHandlers['onFailure'](self::LOST);
        }
        $options = array();
        $databaseGuard = '';
        if (ABJ404_Solution_DatabaseEngineProfile::forConnection($wpdb ?? null)->hasSha2()) {
            $options['previous'] = $this->releasedName;
        } else {
            // The released name is unavailable without SHA2. Its live DATABASE() check still matters for writes.
            $database = ABJ404_Solution_DatabaseDriverCallFallback::readPrimaryVar($wpdb, 'SELECT DATABASE()');
            if (!is_string($database) || $database === '' || ($wpdb->last_error ?? '') !== '') {
                return $failureHandlers['onFailure']('Redirect graph lock unavailable: could not read the selected database.');
            }
            $databaseGuard = 'BINARY DATABASE() = BINARY 0x' . bin2hex($database) . ' AND ';
        }
        // The operation's answer is an int or a string, so null from the hold means the ownership was lost.
        $held = ABJ404_Solution_SharedLocks::hold(self::NAME, function (Lock $lock) use ($operation, $databaseGuard) {
            $ownership = $lock->predicate();
            if (!$lock->isBorrowed()) {
                ABJ404_Solution_RedirectRegexCacheStore::clearStatic();
            }
            $predicate = $databaseGuard === '' ? $ownership : '(' . $databaseGuard . $ownership . ')';
            return $this->runOwned($this, $predicate, $operation);
        }, $options);
        if (!$held['ran']) {
            return $failureHandlers['onFailure']('Redirect graph lock unavailable: ' . $held['failure']);
        }
        return $held['value'] ?? $failureHandlers['onFailure'](self::LOST);
    }

    /**
     * @template T of int|string
     * @param callable(): T $operation
     * @return T|null
     */
    private function runOwned(self $owner, string $predicate, callable $operation) {
        $previousOwner = self::$activeOwner;
        $previousPredicate = $this->predicate;
        self::$activeOwner = $owner;
        $this->predicate = $predicate;
        try {
            $value = $operation();
            return $this->isOwned() ? $value : null;
        } finally {
            self::$activeOwner = $previousOwner;
            $this->predicate = $previousPredicate;
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectGraphLock::class);
}
