<?php
/** Clear the scheduled cron events a plugin owns and read the cron option back to prove it. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Uninstall;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Database\Runner;

/** @internal */
final class OwnedCron
{
    private Runner $runner;

    public function __construct(Runner $runner)
    {
        $this->runner = $runner;
    }

    /** Clear all scheduled instances of one hook, regardless of argument list. */
    public function delete(string $hook): void
    {
        $key = 'cron.' . $hook;
        $result = $this->runner->call($key, static fn () => \wp_unschedule_hook($hook, true));
        $table = CheckedSql::coreTable('options');
        $raw = $this->runner->value($key, "SELECT option_value FROM $table WHERE option_name = 'cron'", CheckedSql::PRIMARY);
        if ($raw === null) {
            return;
        }
        $causeCode = $result instanceof \WP_Error ? (string) $result->get_error_code() : '';
        $events = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($events)) {
            throw UninstallFailure::storageRefused(\esc_html($key), \esc_html($causeCode));
        }
        foreach ($events as $entry) {
            if (is_array($entry) && array_key_exists($hook, $entry)) {
                throw UninstallFailure::storageRefused(\esc_html($key), \esc_html($causeCode));
            }
        }
    }
}
