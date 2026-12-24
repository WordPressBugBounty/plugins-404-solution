<?php
/** Lazily create and protect the directory holding local logs. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** Port Link Rot Repair's directory guards to a configured local directory. */
final class LogGuard
{
    /** @internal Exact guard names and bytes used by the writer and uninstall. */
    public const PROTECTION = [
        '.htaccess' => "Require all denied\nDeny from all\n",
        'index.html' => '',
    ];

    /** Ensure the log directory exists and both guard files are in place. */
    public static function ensure(string $directory): void
    {
        $ready = LogFilesystem::capture(
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- creates the log directory under the uploads folder once, before any log line can be written, and WP_Filesystem may need FTP credentials a log write cannot ask for
            static fn (): bool => is_dir($directory) || mkdir($directory, 0755, true) || is_dir($directory),
            $warning
        );
        if (!$ready) {
            $error = new PackageError(
                'LOG_DIRECTORY_FAILED',
                'log.directory',
                'The log directory could not be created.',
                'Check the directory and its permissions.',
                $warning
            );
            throw $error;
        }
        foreach (self::PROTECTION as $name => $content) {
            $path = $directory . '/' . $name;
            $protected = LogFilesystem::capture(
                static fn (): bool => is_file($path) || file_put_contents($path, $content, LOCK_EX) === strlen($content),
                $warning
            );
            if (!$protected) {
                $error = new PackageError(
                    'LOG_GUARD_FAILED',
                    \esc_html('log.directory.' . $name),
                    'A protection file could not be written.',
                    'Check the log directory permissions.',
                    $warning
                );
                throw $error;
            }
        }
    }
}
