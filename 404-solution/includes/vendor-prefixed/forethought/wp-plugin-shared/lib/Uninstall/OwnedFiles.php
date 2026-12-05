<?php
/** Preflight and remove only validated paths under the plugin's owned roots. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log\DrainRecord;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log\LogGuard;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log\LogFilesystem;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log\LogSection;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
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
            throw self::refused('files.uploads');
        }
        $root = self::root(rtrim($base, '/\\') . '/' . $config['root']);
        if ($root === null) {
            return null;
        }
        if ($config['list'] === null) {
            $files = [];
            $directories = [];
            self::tree($root, '', $files, $directories);
            return compact('root', 'files', 'directories');
        }
        try {
            $list = ($config['list'])($site);
        } catch (Throwable $cause) {
            $failure = self::refused('files.list', $cause);
            throw $failure;
        }
        if (!is_array($list) || array_values($list) !== $list) {
            throw self::refused('files.list');
        }
        return self::listed($root, $list);
    }

    /** Resolve current and historical logs in one directory, with conditional guard cleanup. */
    public function log(LogSection $log, ?callable $historicalName): ?array
    {
        try {
            $active = $log->path();
            $archives = $log->archives($active);
        } catch (Throwable $cause) {
            $failure = self::refused('files.log', $cause);
            throw $failure;
        }
        $root = self::root(dirname($active));
        if ($root === null) {
            return null;
        }
        $names = array_map('basename', array_merge([$active, $active . '.lock', DrainRecord::pathFor($active)], $archives));
        $entries = self::entries($root);
        if ($historicalName !== null) {
            $names = array_merge($names, self::historicalLogs($root, array_diff($entries, $names), $historicalName));
        }
        return self::listed($root, $names) + ['logGuards' => true];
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
                $failure = self::refused('files.log.history', $cause);
                throw $failure;
            }
            if (!is_bool($matches)) {
                throw self::refused('files.log.history');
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
        $root = self::root($plan['root']);
        if ($root === null) {
            return;
        }
        if ($root !== $plan['root']) {
            throw self::refused('files.root');
        }
        self::eraseFiles($root, $plan['files']);
        if (isset($plan['logGuards'])) {
            self::eraseFiles($root, self::removableLogGuards($root));
        }
        foreach ($plan['directories'] as $directory) {
            $path = $directory === '' ? $root : self::checked($root, $directory);
            if ($path !== null && self::entries($path) === [] && !@rmdir($path)) {
                throw self::refused('files.directory');
            }
        }
    }

    private static function eraseFiles(string $root, array $files): void
    {
        foreach ($files as $file) {
            $path = self::checked($root, $file);
            if ($path !== null && (!is_file($path) || !@unlink($path))) {
                throw self::refused('files.delete');
            }
        }
    }

    /** Only remove exact guards when the directory has no other entries to protect. */
    private static function removableLogGuards(string $root): array
    {
        $entries = self::entries($root);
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
                $failure = self::refused('files.log.guards', $warning);
                throw $failure;
            }
            if ($bytes !== $expected) {
                return [];
            }
        }
        return $entries;
    }

    private static function root(string $path): ?string
    {
        clearstatcache(true, $path);
        if (is_link($path) || basename($path) === '' || in_array(basename($path), ['.', '..'], true)) {
            throw self::refused('files.root');
        }
        if (!file_exists($path)) {
            return null;
        }
        $real = realpath($path);
        $parent = realpath(dirname($path));
        if ($real === false || $parent === false || !is_dir($real)
            || $real !== rtrim($parent, '/\\') . DIRECTORY_SEPARATOR . basename($path)) {
            throw self::refused('files.root');
        }
        return $real;
    }

    private static function listed(string $root, array $list): array
    {
        $files = [];
        $directories = [];
        foreach ($list as $file) {
            if (!is_string($file)) {
                throw self::refused('files.list');
            }
            $path = self::checked($root, $file);
            if ($path !== null) {
                if (!is_file($path)) {
                    throw self::refused('files.list');
                }
                $files[] = $file;
            }
            for ($dir = dirname($file); $dir !== '.'; $dir = dirname($dir)) {
                $directories[$dir] = true;
            }
        }
        $directories = array_keys($directories);
        usort($directories, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $directories[] = '';
        return ['root' => $root, 'files' => array_values(array_unique($files)), 'directories' => $directories];
    }

    private static function tree(string $root, string $directory, array &$files, array &$directories): void
    {
        $path = $directory === '' ? $root : self::checked($root, $directory);
        if ($path === null) {
            return;
        }
        foreach (self::entries($path) as $name) {
            $relative = $directory === '' ? $name : $directory . '/' . $name;
            $entry = self::checked($root, $relative);
            if ($entry === null) {
                continue;
            }
            if (is_dir($entry)) {
                self::tree($root, $relative, $files, $directories);
            } elseif (is_file($entry)) {
                $files[] = $relative;
            } else {
                throw self::refused('files.entry');
            }
        }
        $directories[] = $directory;
    }

    private static function checked(string $root, string $relative): ?string
    {
        $segments = explode('/', $relative);
        if (strpbrk($relative, "\\:\0") !== false || array_intersect($segments, ['', '.', '..']) !== []) {
            throw self::refused('files.path');
        }
        $path = $root;
        foreach ($segments as $segment) {
            $path .= DIRECTORY_SEPARATOR . $segment;
            clearstatcache(true, $path);
            if (is_link($path)) {
                throw self::refused('files.symlink');
            }
        }
        if (!file_exists($path)) {
            return null;
        }
        if (realpath($path) !== $path) {
            throw self::refused('files.path');
        }
        return $path;
    }

    private static function entries(string $path): array
    {
        $entries = @scandir($path);
        if ($entries === false) {
            throw self::refused('files.directory');
        }
        return array_values(array_diff($entries, ['.', '..']));
    }

    private static function refused(string $key, ?Throwable $cause = null): PackageError
    {
        return new PackageError('UNINSTALL_FILE_REFUSED', $key, 'An uninstall path could not be cleared safely.',
            'Check the owned uploads and log paths and their permissions.', $cause);
    }
}
