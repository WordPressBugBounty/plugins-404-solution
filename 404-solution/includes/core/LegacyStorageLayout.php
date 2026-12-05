<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The pre-4.x on-disk layout: where legacy diagnostics lived and which file
 * names were the plugin's own.
 *
 * Pure policy with no filesystem access, so migration and uninstall can share
 * one answer to "is this ours" and one answer to "where did it live". The names
 * are literals on purpose: they record what OLD releases wrote, so a later
 * rename of a current file must not change what is recognised as legacy.
 */
final class ABJ_404_Solution_LegacyStorageLayout {

    public const BEACON = 'abj404_crash_beacon.json';
    public const FALLBACK = 'abj404_debug_fallback.txt';
    public const GUARDS = array('.htaccess', 'index.html');
    private const EPHEMERAL = array(
        'abj404_ajax_checkpoints.jsonl', 'abj404_ajax_checkpoints.old.jsonl', 'abj404_ajax_checkpoints.lock',
        'abj404_ajax_stage_trace.jsonl', 'abj404_ajax_stage_trace.old.jsonl', 'abj404_ajax_stage_trace.lock',
        'abj404_ajax_active_operations.jsonl', 'abj404_ajax_active_operations.lock',
        'abj404_ajax_active_operations.jsonl.compact.tmp', 'abj404_ajax_shutdown_inventory.marker',
        'abj404_debug.zip', 'abj404_debug_sent_line.txt', 'export.csv', 'export-redirection.csv',
        'sync_mode_file.txt', 'sync_mode_options.txt',
    );
    private const DEBUG_LOG = '/\Aabj404_debug(?:_[a-zA-Z0-9][a-zA-Z0-9.-]*)?(?:_old)?\.txt(?:_old\.txt)?\z/';
    private const OWNER_FILE = '/\ASYNC_FILE_[a-zA-Z0-9_.-]+\.txt(?:\.guard)?\z/';

    /** Verify the uploads boundary before a destructive operation. */
    public static function uploadsDirectory(): ?string {
        $uploads = wp_upload_dir(null, false);
        $base = $uploads['basedir'] ?? null;
        if (!is_string($base) || $base === '' || strpos($base, "\0") !== false || !empty($uploads['error'])) {
            return null;
        }
        $absolute = DIRECTORY_SEPARATOR === '\\'
            ? preg_match('~\A(?:[a-zA-Z]:[/\\\\]|[/\\\\]{2}[^/\\\\]+[/\\\\][^/\\\\]+)~', $base) === 1
            : $base[0] === '/';
        return $absolute ? ABJ_404_Solution_UploadsDirectory::path($base) : null;
    }

    /** The sibling directory older releases used instead of the current uploads directory. */
    public static function previousUploadsDirectory(string $directory): string {
        return dirname(rtrim($directory, '/\\')) . DIRECTORY_SEPARATOR . 'temp_abj404_solution' . DIRECTORY_SEPARATOR;
    }

    /** Resolve the same logical plugin directory the old fallback used. */
    public static function pluginDirectory(): string {
        if (defined('ABJ404_FILE') && defined('WP_PLUGIN_DIR') && WP_PLUGIN_DIR !== ''
                && function_exists('plugin_basename')) {
            $basename = plugin_basename(ABJ404_FILE);
            if (is_string($basename) && preg_match('~\A(?:[^/\\\\\x00]+/)+[^/\\\\\x00]+\z~', $basename) === 1
                    && !preg_match('~(?:\A|/)\.{1,2}(?:/|\z)~', $basename)) {
                return rtrim(WP_PLUGIN_DIR, '/\\') . DIRECTORY_SEPARATOR . dirname($basename) . DIRECTORY_SEPARATOR;
            }
        }
        return defined('ABJ404_PATH') ? rtrim(ABJ404_PATH, '/\\') . DIRECTORY_SEPARATOR : '';
    }

    /** Whether an old release created a file with this name (migration parts included). */
    public static function isOwnedFile(string $name): bool {
        return self::isDebugLog($name) || self::isMigrationPart($name)
            || in_array($name, self::EPHEMERAL, true) || $name === self::BEACON || $name === self::FALLBACK
            || self::isSyncOwnerFile($name)
            || preg_match('/\Aabj404_ajax_trace_[a-zA-Z0-9_.-]+\.pending\.jsonl\z/', $name) === 1
            || preg_match('/\Aabj404_checkpoint_selftest_[a-zA-Z0-9_.-]+\z/', $name) === 1
            || preg_match('/\Aabj404_export_(?:native_)?[0-9]+\.csv\z/', $name) === 1
            || preg_match('/\Aabj404-pressure-[a-f0-9]{32}\z/', $name) === 1
            || preg_match('/\Aabj-checkpoint-intent-[a-j]{64}\.(?:(?:old\.)?jsonl|lock)\z/', $name) === 1;
    }

    /** A debug log or its archive, never the fallback or the sent-line marker. */
    public static function isDebugLog(string $name): bool {
        return $name !== self::FALLBACK && $name !== 'abj404_debug_sent_line.txt'
            && preg_match(self::DEBUG_LOG, $name) === 1;
    }

    /** An interrupted migration copy of a debug log. */
    public static function isMigrationPart(string $name): bool {
        return substr($name, -5) === '.part' && self::isDebugLog(substr($name, 0, -5));
    }

    /** A plugin folder file the migration takes, rather than a file in the uploads directories. */
    public static function isTakenFromPluginFolder(string $name): bool {
        return $name === self::FALLBACK || self::isDebugLog($name);
    }

    /**
     * The name the migration gives a plugin folder file when it takes it. The previous release appends to those files
     * without any lock, so the migration renames one before it reads a byte: a name is atomic where read-then-delete is
     * not, and whatever the previous release writes afterwards lands in a new file under the old name. The number is
     * how many bytes of the file have already been handed on, so a repeated pass starts after them.
     */
    public static function takenName(string $name, int $transferred = 0): string {
        return $transferred > 0 ? $name . '.claim-' . $transferred : $name . '.claim';
    }

    /**
     * Read a name made by takenName().
     *
     * @return array{name: string, transferred: int}|null The original name, and the bytes already handed on.
     */
    public static function takenFile(string $name): ?array {
        if (preg_match('/\A(.+)\.claim(?:-([0-9]{1,18}))?\z/', $name, $found) !== 1
                || !self::isTakenFromPluginFolder($found[1])) {
            return null;
        }
        return array('name' => $found[1], 'transferred' => (int)($found[2] ?? 0));
    }

    /** A file-mode synchronizer owner file, or the guard beside one. */
    public static function isSyncOwnerFile(string $name): bool {
        return preg_match(self::OWNER_FILE, $name) === 1;
    }
}
