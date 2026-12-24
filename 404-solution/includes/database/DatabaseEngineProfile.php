<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/../core/DatabaseDriverCall.php';
require_once __DIR__ . '/../core/DatabaseDriverCallFallback.php';
require_once __DIR__ . '/../core/PhpErrorLogFallback.php';

/**
 * SQL capabilities of the connected MySQL or MariaDB server (KD-626).
 * The WordPress utf8mb4 capability check accounts for both server and client support.
 */
final class ABJ404_Solution_DatabaseEngineProfile {

    /** MariaDB prefixes its handshake banner with this MySQL-compatibility version, ahead of its own. */
    private const MARIADB_BANNER_PREFIX = '5.5.5-';

    /** @var WeakReference<object>|null Connection that needed SELECT VERSION(). */
    private static $identityConnection = null;
    /** @var string Answer from that connection, including an empty answer on failure. */
    private static $identity = '';

    /** @var bool */
    private $isMariaDb;
    /** @var string Dotted numeric version of the engine itself, empty when unknown. */
    private $version;

    private function __construct(bool $isMariaDb, string $version) {
        $this->isMariaDb = $isMariaDb;
        $this->version = $version;
    }

    /**
     * Read the profile from a version banner, such as `5.0.96`, `8.0.35-0ubuntu1` or `5.5.5-10.11.20-MariaDB`.
     *
     * @param string $banner The server's identity string: wpdb::db_server_info(), or SELECT VERSION().
     */
    public static function fromServerIdentity(string $banner): self {
        $isMariaDb = stripos($banner, 'mariadb') !== false;
        $text = trim($banner);
        if ($isMariaDb && strpos($text, self::MARIADB_BANNER_PREFIX) === 0) {
            $text = substr($text, strlen(self::MARIADB_BANNER_PREFIX));
        }
        return new self($isMariaDb, self::leadingVersion($text));
    }

    /**
     * The leading dotted number of a banner, up to four components, or '' when it does not start with a digit.
     *
     * Read by hand, not with preg_*: a host with a very low pcre.backtrack_limit makes every pattern fail, which
     * would turn a known MariaDB 5.1 into "version unknown". Unknown counts as having every capability, so the
     * statement-deadline wrapper that MariaDB before 10.1.2 refuses (error 1193) would go out with each query.
     */
    private static function leadingVersion(string $text): string {
        $components = array();
        $offset = 0;
        while (count($components) < 4) {
            $digits = strspn($text, '0123456789', $offset);
            if ($digits === 0) {
                break;
            }
            $components[] = substr($text, $offset, $digits);
            $offset += $digits;
            if (!isset($text[$offset]) || $text[$offset] !== '.') {
                break;
            }
            $offset++;
        }
        return implode('.', $components);
    }

    /**
     * The profile of the server behind a wpdb.
     *
     * WordPress 5.5 added db_server_info(). Older WordPress versions and
     * compatible drop-ins can answer SELECT VERSION(). wpdb::db_version()
     * keeps only the leading number of the banner, which can be 5.5.5 on MariaDB.
     *
     * @param mixed $wpdb Typically the global $wpdb.
     * @param (callable(string, callable(): self): self)|null $trace Wraps detection in the caller's trace.
     * @param ABJ404_Solution_Logging|null $logger
     */
    public static function forConnection($wpdb, ?callable $trace = null,
            $logger = null): self {
        if (!is_object($wpdb)) {
            return self::fromServerIdentity('');
        }
        if (method_exists($wpdb, 'db_server_info')) {
            $source = 'wpdb_server_info';
            $detect = static fn(): self => self::fromServerIdentity((string)($wpdb->db_server_info() ?? ''));
        } else {
            $source = 'select_version';
            $detect = static fn(): self => self::fromServerIdentity(self::selectVersion($wpdb, $logger));
        }
        try {
            return $trace === null ? $detect() : $trace($source, $detect);
        } catch (Throwable $e) {
            $message = 'DB engine detection failed. Source: ' . $source . '.';
            if ($logger !== null) {
                $logger->warnCaught($message, $e);
            } else {
                abj404_logPhpFallback('early-boot', $message . ' ' . $e->getMessage());
            }
            return self::fromServerIdentity('');
        }
    }

    /**
     * @param object $wpdb
     * @param ABJ404_Solution_Logging|null $logger
     */
    private static function selectVersion($wpdb, $logger): string {
        if (!is_callable(array($wpdb, 'get_results'))) {
            return '';
        }
        if (self::$identityConnection !== null && self::$identityConnection->get() === $wpdb) {
            return self::$identity;
        }
        // Remember the handle before querying, so a refusal or exception is
        // observed once per connection and the probe cannot call itself.
        self::$identityConnection = WeakReference::create($wpdb);
        self::$identity = '';
        ABJ404_Solution_DatabaseDriverCallFallback::preservingResult($wpdb, static function () use ($wpdb, $logger): void {
            $printer = ABJ404_Solution_DatabaseDriverCall::suppressPrinter($wpdb, true);
            try {
                // DAO-bypass-approved: this read selects the SQL syntax of the query pipeline itself.
                $rows = ABJ404_Solution_DatabaseDriverCall::getResults($wpdb, 'SELECT VERSION()', 'ARRAY_N');
            } finally {
                ABJ404_Solution_DatabaseDriverCall::restorePrinter($wpdb, $printer);
            }
            $version = $rows[0][0] ?? null;
            $error = $wpdb->last_error ?? '';
            if ($error === '' && is_string($version) && $version !== '') {
                self::$identity = $version;
                return;
            }
            $message = 'DB engine detection failed. Source: select_version. Error: '
                . (is_string($error) && $error !== '' ? $error : 'no value returned') . '.';
            if ($logger !== null) {
                $logger->warn($message);
            } else {
                abj404_logPhpFallback('early-boot', $message);
            }
        });
        return self::$identity;
    }

    public function isMariaDb(): bool {
        return $this->isMariaDb;
    }

    /**
     * Whether `lock_wait_timeout` exists, so a metadata-lock wait can be bounded.
     *
     * Without it the operation runs on the server's own behaviour, which is how those servers always ran it.
     */
    public function hasMetadataLockTimeout(): bool {
        return $this->atLeast($this->isMariaDb ? '5.5.20' : '5.5.3');
    }

    /** Whether `SHA2()` exists. It is preferred wherever it does, because the newest MySQL releases have dropped the older digests. */
    public function hasSha2(): bool {
        return $this->atLeast($this->isMariaDb ? '5.5.20' : '5.5.5');
    }

    /** Whether MariaDB supports its deadline wrapper for an individual statement. */
    public function hasStatementDeadlineWrapper(): bool {
        return $this->isMariaDb && $this->atLeast('10.1.2');
    }

    /**
     * Whether WordPress reports that the connection lacks utf8mb4 support.
     * @param mixed $connection Typically the global $wpdb.
     */
    public static function engineLacksUtf8mb4($connection): bool {
        return is_object($connection) && method_exists($connection, 'has_cap') && !$connection->has_cap('utf8mb4');
    }

    /**
     * The charset for cross-table comparisons.
     * Use {@see ABJ404_Solution_DatabaseComparisonCollation::comparisonPair()} when SQL also names a collation.
     * @param mixed $connection The wpdb to ask, or the global $wpdb when null.
     */
    public static function comparisonCharset($connection = null): string {
        global $wpdb;
        return self::engineLacksUtf8mb4($connection ?? $wpdb ?? null) ? 'utf8' : 'utf8mb4';
    }

    /** Whether the engine's version is at least the given dotted version. Unknown counts as at least. */
    private function atLeast(string $minimum): bool {
        return $this->version === '' || version_compare($this->version, $minimum, '>=');
    }
}
