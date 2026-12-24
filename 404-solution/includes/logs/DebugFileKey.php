<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The rule for the suffix a debug log file is named by: a basename-safe token.
 *
 * It is a class of its own, not a method on LoggingStateStore, because that store shipped before this rule did: a
 * request that began on 4.4.2 or 4.4.3 keeps that release's store in memory after an update and would be asked for a
 * method it does not declare. This class is always the new one. Delete with 4.4.3 update support.
 */
final class ABJ404_Solution_DebugFileKey {

    /**
     * Whether a stored value is a debug-file suffix the log file may be named by.
     *
     * @param mixed $key
     * @return bool
     */
    public static function isUsable($key): bool {
        return is_string($key) && preg_match('/\A[A-Za-z0-9._-]+\z/', $key) === 1;
    }
}
