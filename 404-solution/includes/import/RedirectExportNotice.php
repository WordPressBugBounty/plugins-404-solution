<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The one-shot notice that tells the person who downloaded a redirect export that the file is shorter
 * than their list (some redirects cannot be written in that format) or that the export did not happen.
 *
 * It is feedback about one person's action, not the health of the database, so it has a store of its own:
 * a transient per user (the person who exported, and nobody else), kept for an hour, deleted when it is
 * read for display so it shows exactly once. The download ends the request, so the browser stays on the
 * Tools tab and the notice is shown on the plugin screen the person loads next; the one renderer is
 * ABJ_404_Solution_ReviewFeedback::echoDashboardNotification().
 *
 * It never uses the database-health slot ('abj404_plugin_db_notice'): that slot holds a single state shared
 * by every administrator, is shown again on every plugin tab until it expires, and a second writer would
 * overwrite a real database problem.
 *
 * The message carries a count or an error code and message, never redirect data. WP-CLI prints its own
 * warnings and does not use this class.
 */
class ABJ_404_Solution_RedirectExportNotice {

    /** A notice that tells the person the file is incomplete (rendered as a native warning). */
    public const SEVERITY_WARNING = 'warning';

    /** A notice that tells the person the export did not happen (rendered as a native error). */
    public const SEVERITY_ERROR = 'error';

    /** An unseen notice is dropped after an hour: the person who exported has long since moved on. */
    private const TTL_SECONDS = 3600;

    /**
     * Keep a notice for the current user to show on the plugin screen they load next. A later notice for the
     * same user replaces an unseen earlier one.
     *
     * @param string $message What happened, in words for the person who exported: no redirect data.
     * @param string $severity One of the SEVERITY_ constants.
     * @return bool True when the store holds the notice; false when the host refused the write.
     */
    public static function record(string $message, string $severity): bool {
        return ABJ_404_Solution_TransientStore::store(
            self::keyForCurrentUser(),
            array('message' => $message, 'severity' => $severity),
            self::TTL_SECONDS
        );
    }

    /**
     * Return the current user's notice and delete it, so it is shown once. A stored value that is not a
     * message with a severity is deleted and treated as no notice.
     *
     * @return array{message:string,severity:string}|null Null when there is nothing to show.
     */
    public static function take(): ?array {
        $key = self::keyForCurrentUser();
        $stored = get_transient($key);
        if ($stored === false) {
            return null;
        }
        delete_transient($key);
        if (!is_array($stored) || !isset($stored['message'], $stored['severity'])
                || !is_string($stored['message']) || $stored['message'] === '' || !is_string($stored['severity'])) {
            return null;
        }
        return array('message' => $stored['message'], 'severity' => $stored['severity']);
    }

    /**
     * @return string The transient key for the signed-in user.
     */
    private static function keyForCurrentUser(): string {
        return 'abj404_export_notice_' . (int)get_current_user_id();
    }
}
