<?php
/** Validate paths under an owned root: no links, no traversal, nothing outside the root's real location. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

/** @internal */
final class OwnedPaths
{
    /** The real path of an owned root, or null when it does not exist. */
    public static function root(string $path): ?string
    {
        clearstatcache(true, $path);
        if (is_link($path) || basename($path) === '' || in_array(basename($path), ['.', '..'], true)) {
            throw UninstallFailure::fileRefused('files.root');
        }
        if (!file_exists($path)) {
            return null;
        }
        $real = realpath($path);
        $parent = realpath(dirname($path));
        if ($real === false || $parent === false || !is_dir($real)
            || $real !== rtrim($parent, '/\\') . DIRECTORY_SEPARATOR . basename($path)) {
            throw UninstallFailure::fileRefused('files.root');
        }
        return $real;
    }

    /** Check an exact relative list and return the plan: existing files and the directories to try, leaves first. */
    public static function listed(string $root, array $list): array
    {
        $files = [];
        $directories = [];
        foreach ($list as $file) {
            if (!is_string($file)) {
                throw UninstallFailure::fileRefused('files.list');
            }
            $path = self::checked($root, $file);
            if ($path !== null) {
                if (!is_file($path)) {
                    throw UninstallFailure::fileRefused('files.list');
                }
                $files[] = $file;
            }
            for ($dir = dirname($file); $dir !== '.'; $dir = dirname($dir)) {
                $directories[$dir] = true;
            }
        }
        // PHP stores a folder named "2024" as an integer key.
        $directories = array_map('strval', array_keys($directories));
        usort($directories, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $directories[] = '';
        return ['root' => $root, 'files' => array_values(array_unique($files)), 'directories' => $directories];
    }

    /** Enumerate every file and directory under a root, refusing anything that is neither. */
    public static function tree(string $root, string $directory, array &$files, array &$directories): void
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
                throw UninstallFailure::fileRefused('files.entry');
            }
        }
        $directories[] = $directory;
    }

    /** The absolute path of a relative entry under the root, or null when it does not exist. */
    public static function checked(string $root, string $relative): ?string
    {
        $segments = explode('/', $relative);
        if (strpbrk($relative, "\\:\0") !== false || array_intersect($segments, ['', '.', '..']) !== []) {
            throw UninstallFailure::fileRefused('files.path');
        }
        $path = $root;
        foreach ($segments as $segment) {
            $path .= DIRECTORY_SEPARATOR . $segment;
            clearstatcache(true, $path);
            if (is_link($path)) {
                throw UninstallFailure::fileRefused('files.symlink');
            }
        }
        if (!file_exists($path)) {
            return null;
        }
        if (realpath($path) !== $path) {
            throw UninstallFailure::fileRefused('files.path');
        }
        return $path;
    }

    /** The names in a directory, without the dot entries. */
    public static function entries(string $path): array
    {
        $entries = @scandir($path);
        if ($entries === false) {
            throw UninstallFailure::fileRefused('files.directory');
        }
        return array_values(array_diff($entries, ['.', '..']));
    }
}
