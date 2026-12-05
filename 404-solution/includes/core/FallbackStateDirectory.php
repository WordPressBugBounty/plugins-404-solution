<?php

if (!defined('ABSPATH')) {
    exit;
}

/** Resolves the legacy fallback path for callers already loaded before a plugin update. */
final class ABJ_404_Solution_FallbackStateDirectory {

    /** Return a prefix that makes legacy file operations fail through their normal error handling. */
    public static function path(): string {
        // A regular file cannot contain the child path that legacy callers append.
        return __FILE__ . DIRECTORY_SEPARATOR;
    }
}
