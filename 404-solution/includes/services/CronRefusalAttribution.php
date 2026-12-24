<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Names the code that refused a WordPress cron write.
 *
 * WordPress lets any plugin veto a cron write through a filter, and reports the veto as a bare
 * `WP_Error('schedule_event_false', 'A plugin disallowed this event.')` that says nothing about who
 * did it. The refusal is a fact about the host, so the only way a reader of the log line can act
 * on it is to know which plugin to look at (production report 982: abj404_gsc_fetch_cron refused
 * on a site with nineteen active plugins). The callbacks attached to the refusing filter at the
 * moment of the refusal are that answer, and this class turns them into one short sentence.
 *
 * Names only: each callback's function or Class::method name and the slug of the plugin,
 * mu-plugin or theme that declares it ({@see ABJ404_Solution_HookCallbackRoster}, which resolves
 * the owner from the file's location and never reports the path). No absolute path, no argument,
 * nothing else from the site is read.
 */
final class ABJ404_Solution_CronRefusalAttribution {

    /** The filters core's cron primitives consult, keyed by the WP_Error code core answers with. */
    private const REFUSING_FILTERS = array(
        'schedule_event_false' => 'schedule_event',
        'pre_schedule_event_false' => 'pre_schedule_event',
        'pre_reschedule_event_false' => 'pre_reschedule_event',
        'pre_unschedule_event_false' => 'pre_unschedule_event',
        'pre_unschedule_hook_false' => 'pre_unschedule_hook',
        'pre_clear_scheduled_hook_false' => 'pre_clear_scheduled_hook',
    );

    /** How many callbacks are named before the rest are only counted. */
    private const MAX_NAMED = 10;

    /**
     * The sentence naming who is on the filter behind a WP_Error code, or '' when the code is not
     * one a filter produces (a database refusal or a duplicate has no callback to blame).
     */
    public static function describe(string $wpErrorCode): string {
        if (!isset(self::REFUSING_FILTERS[$wpErrorCode])) {
            return '';
        }
        $filter = self::REFUSING_FILTERS[$wpErrorCode];
        try {
            $entries = ABJ404_Solution_HookCallbackRoster::forHook($filter);
            if ($entries === null) {
                return $filter . ' callbacks: unreadable (WordPress hook registry absent)';
            }
            if ($entries === array()) {
                return $filter . ' callbacks: none registered';
            }
            $named = array();
            foreach (ABJ404_Solution_HookCallbackRoster::describeEntriesWithOrigins($entries, self::MAX_NAMED) as $entry) {
                $callback = $entry['callback'] ?? null;
                $origin = $entry['origin'] ?? null;
                $named[] = (is_string($callback) ? $callback : 'unnamed callback') . ' (' . (is_string($origin) ? $origin : 'unknown origin') . ')';
            }
            $more = count($entries) - count($named);
            return $filter . ' callbacks: ' . implode(', ', $named) . ($more > 0 ? ' and ' . $more . ' more' : '');
        } catch (Throwable $e) {
            return $filter . ' callbacks: unreadable (' . get_class($e) . ', code ' . $e->getCode() . ': ' . $e->getMessage() . ')';
        }
    }
}
