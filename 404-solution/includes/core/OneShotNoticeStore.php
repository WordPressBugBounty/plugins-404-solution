<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Keeps a notice that must be shown once on the plugin's own screen and then be gone: the store behind every
 * "this just happened" notice that is not the health of the database.
 *
 * The database-health notice (transient 'abj404_plugin_db_notice', rendered by abj404_show_plugin_db_notice())
 * is one shared state that stays until the condition clears, so a notice about a single event must never be
 * written there: it would overwrite a real database problem, be shown again on every tab until it expires,
 * and be drawn by a renderer that knows only database types. A notice about an event lives under a key of its
 * own (one per person when it is feedback about that person's action, one per site when it is about the site),
 * is deleted when it is read for display, and is drawn by ABJ404_Solution_ReviewFeedback.
 *
 * The notice is a message and a severity, in words for a person: no redirect data, no secrets.
 */
final class ABJ404_Solution_OneShotNoticeStore {

    /** Site-scoped notice that the diagnostic identity has been re-established. */
    public const SITE_IDENTITY_NOTICE_KEY = 'abj404_diagnostic_identity_notice';

    /** A notice that says something is incomplete or has recovered (rendered as a native warning). */
    public const SEVERITY_WARNING = 'warning';

    /** A notice that says something did not happen (rendered as a native error). */
    public const SEVERITY_ERROR = 'error';

    /**
     * Keep a notice under $key until it is shown or $ttlSeconds pass. A later notice under the same key
     * replaces an unseen earlier one.
     *
     * @param string $key Transient key, already namespaced and scoped (per user or per site) by the caller.
     * @param string $message What happened, already translated.
     * @param string $severity One of the SEVERITY_ constants.
     * @param int $ttlSeconds How long an unseen notice is kept.
     * @return bool True when the write is confirmed, even if a reader has already claimed the notice.
     */
    public static function keep(string $key, string $message, string $severity, int $ttlSeconds): bool {
        return ABJ404_Solution_ExpiringKeyStore::set(
            $key,
            array('message' => $message, 'severity' => $severity),
            $ttlSeconds
        );
    }

    /**
     * Whether a notice is waiting under $key (it is not consumed).
     *
     * @param string $key Transient key.
     * @return bool
     */
    public static function isWaiting(string $key): bool {
        return ABJ404_Solution_ExpiringKeyStore::get($key) !== null;
    }

    /**
     * Return the notice under $key and delete it, so it is shown once. A stored value that is not a message
     * with a severity is deleted and treated as no notice.
     *
     * @param string $key Transient key.
     * @return array{message:string,severity:string}|null Null when there is nothing to show.
     */
    public static function take(string $key): ?array {
        $stored = ABJ404_Solution_ExpiringKeyStore::take($key);
        if (!is_array($stored) || !isset($stored['message'], $stored['severity'])
                || !is_string($stored['message']) || $stored['message'] === '' || !is_string($stored['severity'])) {
            return null;
        }
        return array('message' => $stored['message'], 'severity' => $stored['severity']);
    }
}
