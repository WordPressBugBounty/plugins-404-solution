<?php
/** Preflight and remove only validated paths under the plugin's owned roots. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\DrainRecord;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\LogGuard;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\LogFilesystem;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\LogSection;
use Throwable;

/** @internal */
final class OwnedFiles
{
    /** Resolve an uploads folder and its exact file list, or enumerate its entire owned tree. */
    public function uploads(array $config, SiteContext $site): ?array
    {
        $uploads = \wp_get_upload_dir();
        $base = $uploads['basedir'] ?? null;
        if (!is_string($base) || $base === '') {
            throw UninstallFailure::fileRefused('files.uploads');
        }
        $root = OwnedPaths::root(rtrim($base, '/\\') . '/' . $config['root']);
        if ($root === null) {
            return null;
        }
        if ($config['list'] === null) {
            $files = [];
            $directories = [];
            OwnedPaths::tree($root, '', $files, $directories);
            return compact('root', 'files', 'directories');
        }
        try {
            $list = ($config['list'])($site);
        } catch (Throwable $cause) {
            $failure = UninstallFailure::fileRefused('files.list', $cause);
            throw $failure;
        }
        if (!is_array($list) || array_values($list) !== $list) {
            throw UninstallFailure::fileRefused('files.list');
        }
        return OwnedPaths::listed($root, $list);
    }

    /** Resolve current and historical logs in one directory, with conditional guard cleanup. */
    public function log(LogSection $log, ?callable $historicalName): ?array
    {
        try {
            $active = $log->path();
            $archives = $log->archives($active);
        } catch (Throwable $cause) {
            $failure = UninstallFailure::fileRefused('files.log', $cause);
            throw $failure;
        }
        $root = OwnedPaths::root(dirname($active));
        if ($root === null) {
            return null;
        }
        $names = array_map('basename', array_merge([$active, $active . '.lock', DrainRecord::pathFor($active)], $archives));
        $entries = OwnedPaths::entries($root);
        if ($historicalName !== null) {
            $names = array_merge($names, self::historicalLogs($root, array_diff($entries, $names), $historicalName));
        }
        return OwnedPaths::listed($root, $names) + ['logGuards' => true];
    }

    private static function historicalLogs(string $root, array $entries, callable $ownsName): array
    {
        $owned = [];
        foreach ($entries as $name) {
            $path = $root . DIRECTORY_SEPARATOR . $name;
            clearstatcache(true, $path);
            if (isset(LogGuard::PROTECTION[strtolower($name)]) || is_link($path) || !is_file($path)) {
                continue;
            }
            try {
                $matches = $ownsName($name);
            } catch (Throwable $cause) {
                $failure = UninstallFailure::fileRefused('files.log.history', $cause);
                throw $failure;
            }
            if (!is_bool($matches)) {
                throw UninstallFailure::fileRefused('files.log.history');
            }
            if ($matches) {
                $owned[] = $name;
            }
        }
        return $owned;
    }

    /** Remove preflighted files and then their empty directories, from the leaves up. */
    public function erase(?array $plan): void
    {
        if ($plan === null) {
            return;
        }
        $root = OwnedPaths::root($plan['root']);
        if ($root === null) {
            return;
        }
        if ($root !== $plan['root']) {
            throw UninstallFailure::fileRefused('files.root');
        }
        self::eraseFiles($root, $plan['files']);
        if (isset($plan['logGuards'])) {
            self::eraseFiles($root, self::removableLogGuards($root));
        }
        foreach ($plan['directories'] as $directory) {
            $path = $directory === '' ? $root : OwnedPaths::checked($root, $directory);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removes only an empty directory this plugin created, resolved under its own root by OwnedPaths, and uninstall runs without a form to ask for FTP credentials
            if ($path !== null && OwnedPaths::entries($path) === [] && !@rmdir($path)) {
                throw UninstallFailure::fileRefused('files.directory');
            }
        }
    }

    private static function eraseFiles(string $root, array $files): void
    {
        foreach ($files as $file) {
            $path = OwnedPaths::checked($root, $file);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes only a file this plugin created, resolved under its own root by OwnedPaths, and uninstall runs without a form to ask for FTP credentials
            if ($path !== null && (!is_file($path) || !@unlink($path))) {
                throw UninstallFailure::fileRefused('files.delete');
            }
        }
    }

    /** Only remove exact guards when the directory has no other entries to protect. */
    private static function removableLogGuards(string $root): array
    {
        $entries = OwnedPaths::entries($root);
        if (array_diff($entries, array_keys(LogGuard::PROTECTION)) !== []) {
            return [];
        }
        foreach ($entries as $name) {
            $path = $root . DIRECTORY_SEPARATOR . $name;
            clearstatcache(true, $path);
            if (is_link($path) || !is_file($path)) {
                return [];
            }
            $expected = LogGuard::PROTECTION[$name];
            $bytes = LogFilesystem::capture(static fn () => file_get_contents($path, false, null, 0, strlen($expected) + 1), $warning);
            if ($bytes === false || $warning !== null) {
                $failure = UninstallFailure::fileRefused('files.log.guards', $warning);
                throw $failure;
            }
            if ($bytes !== $expected) {
                return [];
            }
        }
        return $entries;
    }
}
