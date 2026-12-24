<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The one-shot notice that tells the person who downloaded a redirect export that the file is shorter
 * than their list (some redirects cannot be written in that format) or that the export did not happen.
 *
 * The notice is scoped to the exporting user on their site. The cache keeps it for up to an hour and deletes
 * it when read for display. A failed export returns to the Tools screen in the same request. Keep its error
 * in memory if the cache cannot confirm the write. A completed download ends the request, so its warning
 * appears the next time the user loads a plugin screen. Both use ABJ404_Solution_ReviewFeedback::echoDashboardNotification().
 *
 * It never uses the database-health slot ('abj404_plugin_db_notice'): that slot holds a single state shared
 * by every administrator, is shown again on every plugin tab until it expires, and a second writer would
 * overwrite a real database problem.
 *
 * The message carries a count or an error code and message, never redirect data. WP-CLI prints its own
 * warnings and does not use this class.
 */
class ABJ404_Solution_RedirectExportNotice {

    /** A notice that tells the person the file is incomplete (rendered as a native warning). */
    public const SEVERITY_WARNING = ABJ404_Solution_OneShotNoticeStore::SEVERITY_WARNING;

    /** A notice that tells the person the export did not happen (rendered as a native error). */
    public const SEVERITY_ERROR = ABJ404_Solution_OneShotNoticeStore::SEVERITY_ERROR;

    /** An unseen notice is dropped after an hour: the person who exported has long since moved on. */
    private const TTL_SECONDS = 3600;

    /** @var array<string, array{message:string,severity:string}> Errors waiting for this request's admin_notices. */
    private static array $requestErrors = array();

    /**
     * Keep a notice for the current user to show on the plugin screen they load next. A later notice for the
     * same user replaces an unseen earlier one.
     *
     * @param string $message What happened, in words for the person who exported: no redirect data.
     * @param string $severity One of the SEVERITY_ constants.
     * @return bool True when the cache confirms the notice. An unconfirmed error can still be shown in this request.
     */
    public static function record(string $message, string $severity): bool {
        $key = self::keyForCurrentUser();
        $requestKey = get_current_blog_id() . ':' . $key;
        $stored = ABJ404_Solution_OneShotNoticeStore::keep($key, $message, $severity, self::TTL_SECONDS);
        if ($stored) {
            unset(self::$requestErrors[$requestKey]);
        } elseif ($severity === self::SEVERITY_ERROR && $message !== '') {
            self::$requestErrors[$requestKey] = array('message' => $message, 'severity' => $severity);
        }
        return $stored;
    }

    /**
     * Return the current user's notice and delete it, so it is shown once. A stored value that is not a
     * message with a severity is deleted and treated as no notice.
     *
     * @return array{message:string,severity:string}|null Null when there is nothing to show.
     */
    public static function take(): ?array {
        $key = self::keyForCurrentUser();
        $requestKey = get_current_blog_id() . ':' . $key;
        if (isset(self::$requestErrors[$requestKey])) {
            $notice = self::$requestErrors[$requestKey];
            unset(self::$requestErrors[$requestKey]);
            return $notice;
        }
        return ABJ404_Solution_OneShotNoticeStore::take($key);
    }

    /**
     * @return string The cache key for the signed-in user on the current site.
     */
    private static function keyForCurrentUser(): string {
        return 'abj404_export_notice_' . (int)get_current_user_id();
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectExportNotice::class);
}
