<?php
if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Locks\Lock;

require_once __DIR__ . '/../core/DatabaseDriverCall.php';

/**
 * Bounded, connection-owned exclusion for initialization of one site's resources.
 *
 * The named lock itself (acquisition, same-name borrowing, checked release, leaked-lock cleanup) belongs to the shared
 * runtime's locks job; this class adds only what a write to this plugin's rows needs on top of it: the site and database
 * the lock was taken for, so that switch_to_blog() or a changed selected database can never authorize a write to
 * another site's tables.
 */
final class ABJ404_Solution_SiteResourceLock {
    /** @var string Logical name of the shared lock for this resource. */
    private $name;
    /** @var string Prepared SQL expression for the name held by 4.4.x. */
    private $releasedName;
    /** @var Lock|null The shared lock while hold() is running its body; null before and after. */
    private $lock = null;
    /** @var int Site captured when this lock was constructed. */
    private $blogId;
    /** @var string Database table prefix captured when this lock was constructed. */
    private $prefix;
    /** @var string Options table captured when this lock was constructed. */
    private $optionsTable;
    /** @var string Posts table captured when this lock was constructed. */
    private $postsTable;
    /** @var string Database name captured when this lock was constructed. */
    private $databaseName;
    /** @var string Exact binary SQL literal for the captured physical database. */
    private $databaseLiteral;
    /** @var int|null wpdb object identity captured when this lock was constructed. */
    private $wpdbObjectId;
    /** @var object|null The exact wpdb connection that owns this lock. */
    private $wpdbConnection;

    /** @param string $resource Internal resource identity, never user input. */
    public function __construct(string $resource) {
        global $wpdb;
        $this->blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
        $this->prefix = is_object($wpdb) && isset($wpdb->prefix) ? (string) $wpdb->prefix : '';
        $this->optionsTable = is_object($wpdb) && isset($wpdb->options) ? (string) $wpdb->options : '';
        $this->postsTable = is_object($wpdb) && isset($wpdb->posts) ? (string) $wpdb->posts : '';
        if (!is_object($wpdb) || !is_callable(array($wpdb, 'prepare'))) {
            throw new ABJ404_Solution_StatementPreparationException('the site resource lock connection');
        }
        // wpdb::select() changes the physical connection database without
        // updating wpdb::$dbname in the local WordPress core. Capture the
        // server-selected database, not that mutable PHP cache.
        $selectedDatabase = ABJ404_Solution_DatabaseDriverCallFallback::readPrimaryVar($wpdb, 'SELECT DATABASE()');
        $lastError = $wpdb->last_error ?? '';
        if (!is_string($lastError) || $lastError !== '' || !is_string($selectedDatabase)
            || $selectedDatabase === '') {
            throw new ABJ404_Solution_StatementPreparationException('the selected site database');
        }
        $this->databaseName = $selectedDatabase;
        $databaseHex = strtoupper(bin2hex($this->databaseName));
        $this->databaseLiteral = 'BINARY 0x' . $databaseHex;
        $this->wpdbObjectId = spl_object_id($wpdb);
        $this->wpdbConnection = $wpdb;
        $this->name = 'site:' . $resource;
        // UNHEX preserves the database bytes used in the released BINARY literal.
        // DAO-bypass-approved: prepare the released name on the connection that owns the site lock.
        $name = $wpdb->prepare(
            "CONCAT('abj404:site:', LEFT(SHA2(CONCAT(UNHEX(%s), ':', %s, ':', %s), 256), 48))",
            $databaseHex, $this->prefix, $resource
        );
        if (!is_string($name) || $name === '') {
            throw new ABJ404_Solution_StatementPreparationException('the site resource lock name');
        }
        $this->releasedName = $name;
    }

    /**
     * Run the body while this connection holds the site's lock for this resource.
     *
     * The lock is released when the body returns or throws. A nested hold of the same resource on the same connection
     * borrows the outer one, and a borrower that finds the outer lock lost (the connection changed) acquires anew.
     *
     * @template T
     * @template B
     * @param callable(self): T $body Receives this scope, whose ownershipPredicate() fences its guarded writes.
     * @param callable(): B $onBusy Answers when the lock was busy or could not be taken; the body did not run.
     * @return T|B
     */
    public function hold(callable $body, callable $onBusy) {
        global $wpdb;
        if (!is_object($wpdb) || $this->wpdbConnection === null || spl_object_id($wpdb) !== $this->wpdbObjectId
            || !$this->isForCurrentSite()) {
            return $onBusy();
        }
        // A released request cannot acquire its name on a server that lacks SHA2.
        $options = ABJ404_Solution_DatabaseEngineProfile::forConnection($wpdb)->hasSha2()
            ? array('previous' => $this->releasedName) : array();
        $held = ABJ404_Solution_SharedLocks::hold($this->name, function (Lock $lock) use ($body) {
            $outer = $this->lock;
            $this->lock = $lock;
            try {
                return $body($this);
            } finally {
                $this->lock = $outer;
            }
        }, $options);
        if ($held['ran']) {
            return $held['value'];
        }
        abj404_logPhpFallback('early-boot', 'Site initialization lock unavailable: ' . $held['failure']);
        return $onBusy();
    }

    /**
     * Released surface (4.4.2 callers acquire and release in two calls). A request that began on the released code and
     * reaches this class after the update replaced its file gets a refusal, which every caller already handles as "try
     * again on a later request", instead of an undefined method.
     *
     * @return bool Always false.
     */
    public function acquire(): bool {
        return false;
    }

    /** Released surface: a refused acquisition holds nothing, so there is nothing to release. */
    public function release(): void {
    }

    public function ownershipPredicate(): string {
        // The named lock is connection-owned, but MySQL permits the same
        // connection to select another database. Bind both physical scope and
        // lock ownership so a foreign selected database cannot authorize a
        // mutation even while it still sees the same connection id.
        // Outside hold() nothing is owned, so the predicate refuses every write.
        return $this->lock === null ? '1 = 0'
            : 'BINARY DATABASE() = ' . $this->databaseLiteral . ' AND ' . $this->lock->predicate();
    }

    /**
     * A named lock is connection-owned, but switch_to_blog() repoints this
     * same wpdb object at another site's tables. Keep those scopes distinct.
     */
    public function isForCurrentSite(): bool {
        global $wpdb;
        if (!is_object($wpdb) || $this->wpdbObjectId === null
            || spl_object_id($wpdb) !== $this->wpdbObjectId) {
            return false;
        }
        $blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
        // This is a cheap logical-site fence. The physical database is
        // intentionally not read from cached wpdb::$dbname: wpdb::select()
        // changes the server-selected database without updating that PHP
        // property, and some connection adapters do not expose it at all.
        // isOwned() supplies the authoritative binary DATABASE() predicate.
        return $blogId === $this->blogId
            && (string) ($wpdb->prefix ?? '') === $this->prefix
            && (string) ($wpdb->options ?? '') === $this->optionsTable
            && (string) ($wpdb->posts ?? '') === $this->postsTable;
    }

    public function isOwned(): bool {
        if ($this->lock === null || !$this->isForCurrentSite()) {
            return false;
        }
        $wpdb = $this->wpdbConnection;
        if (!is_object($wpdb)) {
            return false;
        }
        // DAO-bypass-approved: observe ownership on the connection that will perform the mutation.
        $answer = ABJ404_Solution_DatabaseDriverCallFallback::readPrimaryVar($wpdb, 'SELECT ' . $this->ownershipPredicate());
        return $answer === 1 || $answer === '1';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SiteResourceLock::class);
}
