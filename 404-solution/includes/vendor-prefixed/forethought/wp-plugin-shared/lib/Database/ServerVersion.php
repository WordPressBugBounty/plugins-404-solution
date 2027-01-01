<?php
/** Read the database server's version and what the version allows. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use mysqli;
use WeakReference;

/** @internal */
final class ServerVersion
{
    private ?WeakReference $versionDb = null;
    private string $serverVersion = '';

    /** @internal Use native server info first, with one version read per wpdb object as fallback. */
    public function read(object $db, ?NativeSession $transaction = null): string
    {
        if (($db->dbh ?? null) instanceof mysqli || ($this->versionDb !== null && $this->versionDb->get() === $db)) {
            return $this->known($db);
        }
        $this->versionDb = WeakReference::create($db);
        $this->serverVersion = '';
        try {
            $sql = 'SELECT VERSION() AS server_version';
            $result = $transaction === null ? WpdbConnection::query($db, 'database.version', $sql)
                : $transaction->query('database.version', $sql);
            $this->serverVersion = (string) ($result['rows'][0]['server_version'] ?? '');
        } catch (DatabaseError $error) {
            Diagnostic::write($error);
        }
        return $this->serverVersion;
    }

    /** @internal The version the open handle or an earlier read gives, or '' when only a statement could tell. */
    public function known(object $db): string
    {
        $handle = $db->dbh ?? null;
        if ($handle instanceof mysqli) {
            try {
                // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_get_server_info -- wpdb::db_version() strips the MariaDB suffix this check reads, and wpdb::db_server_info() exists only from WordPress 5.5, above the 5.0 floor
                return mysqli_get_server_info($handle);
            } catch (\Error $closed) {
                // allow-silent-catch: a closed handle has no version to give, so the answer is the earlier read below
            }
        }
        return $this->versionDb !== null && $this->versionDb->get() === $db ? $this->serverVersion : '';
    }

    /** Use the wider comparison charset whenever the server supports it, including with a narrower client. */
    public static function optionComparisonCharset(string $version): string
    {
        $mariaDb = self::mariaDbRelease($version);
        if ($mariaDb !== null) {
            return version_compare($mariaDb, '5.5.20', '<') ? 'utf8' : 'utf8mb4';
        }
        preg_match('/^\d+\.\d+\.\d+/', $version, $release);
        return isset($release[0]) && version_compare($release[0], '5.5.3', '<') ? 'utf8' : 'utf8mb4';
    }

    /** The MariaDB release number inside a version string, or null for any other server. */
    public static function mariaDbRelease(string $version): ?string
    {
        if (stripos($version, 'MariaDB') === false) {
            return null;
        }
        preg_match('/^(?:5\.5\.5-)?(\d+\.\d+\.\d+)/', $version, $release);
        return $release[1] ?? '0';
    }
}
