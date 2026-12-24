<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Controller for the plugin's own admin surface of time-limit deaths: decides
 * when the quiet notice shows and builds the Tools card, reading the records
 * from ABJ404_Solution_TimeLimitFatalStore and rendering them through
 * ABJ404_Solution_TimeLimitReportView.
 *
 * The notice follows the plugin's admin-notice rules
 * (docs/ui-aesthetic/UI_AESTHETIC.md, CLAUDE.md): only on the plugin's own
 * page, only for plugin admins, never on other wp-admin screens, never by
 * email. It shows while a record exists that is newer than the last time the
 * report was opened, and not on the Tools tab, which shows the card itself.
 * Opening the card is what marks the records seen.
 */
final class ABJ404_Solution_TimeLimitAdminReport {

    /**
     * Hook the notice on admin requests. One add_action; the notice reads
     * the store only on the plugin's own page.
     *
     * @return void
     */
    public static function register(): void {
        if (function_exists('is_admin') && is_admin()) {
            // An admin page view carries no request id, so the empty id makes this
            // bracket persist nothing; it exists because the diagnostics-wide
            // guard (DecisiveRecordManifestTest) requires every hook mutation
            // here to run inside traceBoundary().
            (new ABJ404_Solution_HookInstrumentationLifecycleTracer('', 'time_limit_admin_report'))->traceBoundary(
                ABJ404_Solution_HookInstrumentationLifecycleTracer::PHASE_REGISTRATION, 'admin_notices', static function (): void {
                    ABJ404_Solution_GuardedHooks::addAction('admin_notices', array(self::class, 'echoNotice'));
                });
        }
    }

    /**
     * admin_notices callback.
     *
     * @return void
     */
    public static function echoNotice(): void {
        if (!defined('ABJ404_PP') || !abj404_current_user_is_plugin_admin()) {
            return;
        }
        $query = RequestInput::query();
        if ($query->line('page') !== ABJ404_PP || $query->line('subpage') === 'abj404_tools') {
            return;
        }
        if (!ABJ404_Solution_TimeLimitFatalStore::hasUnseen()) {
            return;
        }
        ABJ404_Solution_TemplateOutput::emit(ABJ404_Solution_TimeLimitReportView::notice(
            '?page=' . ABJ404_PP . '&subpage=abj404_tools#' . ABJ404_Solution_TimeLimitReportView::ANCHOR));
    }

    /**
     * The Tools card, or null when there is no record (the card then does
     * not exist). Building it marks the records seen.
     *
     * @param int $now epoch seconds.
     * @return array{html: string, unseen: bool}|null unseen: whether it held
     *   a record the admin had not seen (the card opens expanded then).
     */
    public static function toolsCard(int $now): ?array {
        $entries = ABJ404_Solution_TimeLimitFatalStore::read();
        if ($entries === array()) {
            return null;
        }
        $unseen = ABJ404_Solution_TimeLimitFatalStore::hasUnseen();
        $html = ABJ404_Solution_TimeLimitReportView::card($entries, ABJ404_Solution_TimeLimitFatalStore::readSlowCallbacks());
        if ($unseen) {
            ABJ404_Solution_TimeLimitFatalStore::markSeen($now);
        }
        return array('html' => $html, 'unseen' => $unseen);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_TimeLimitAdminReport::class);
}
