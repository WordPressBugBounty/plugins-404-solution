<?php
/** Build the PackageError each uninstall step reports, so no step needs another step's class to fail. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class UninstallFailure
{
    /** Construct a diagnostic with only the operation key and cause type/code. */
    public static function of(string $code, string $key, ?Throwable $cause = null): PackageError
    {
        if ($cause instanceof PackageError && $cause->key !== $key) {
            $key = strpos($cause->key, $key . '.') === 0 ? $cause->key : $key . '.' . $cause->key;
        }
        return new PackageError($code, $key, 'An uninstall operation failed.', 'Check the named operation before retrying uninstall.', $cause);
    }

    /** A WordPress storage operation (options, tables, posts, user meta, cron) that could not be cleared safely. */
    public static function storageRefused(string $key, string $causeCode = ''): PackageError
    {
        $code = $causeCode === '' ? 'UNINSTALL_DELETE_FAILED' : $causeCode;
        return new PackageError($code, \esc_html($key), 'WordPress storage could not be cleared safely.',
            'Check the stored item and write access before retrying uninstall.');
    }

    /** An owned uploads or log path that could not be cleared safely. */
    public static function fileRefused(string $key, ?Throwable $cause = null): PackageError
    {
        return new PackageError('UNINSTALL_FILE_REFUSED', $key, 'An uninstall path could not be cleared safely.',
            'Check the owned uploads and log paths and their permissions.', $cause);
    }
}
