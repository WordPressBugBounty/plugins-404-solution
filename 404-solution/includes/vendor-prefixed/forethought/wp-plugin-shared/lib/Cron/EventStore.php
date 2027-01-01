<?php
/** WordPress cron storage and write verification on the WordPress 5.0 floor. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** @internal */
final class EventStore
{
    /** Read the in-request cron array, or refresh it before a cross-request comparison. */
    public static function snapshot(bool $fresh = false): array
    {
        if ($fresh) {
            self::refresh();
        }
        return (array) \_get_cron_array();
    }

    /** Read the next exact event through the core API. */
    public static function next(string $hook, array $args = []): ?int
    {
        $next = \wp_next_scheduled($hook, $args);
        return is_int($next) && $next > 0 ? $next : null;
    }

    /**
     * Read exact positive seconds from a schedule registry value.
     * @param mixed $value
     */
    public static function intervalSeconds($value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_float($value)) {
            // The first value above PHP_INT_MAX is exactly representable as a float.
            return $value >= 1 && $value < -(float) PHP_INT_MIN && floor($value) === $value ? (int) $value : null;
        }
        if (!is_string($value) || !is_numeric($value)
            || preg_match('/\A\+?([0-9]*)(?:\.([0-9]*))?(?:[eE]([+-]?[0-9]+))?\z/', trim($value), $parts) !== 1) {
            return null;
        }
        // Work on the decimal digits before PHP can round a fraction to a whole float.
        $fraction = $parts[2] ?? '';
        $digits = ltrim($parts[1] . $fraction, '0');
        $significant = rtrim($digits, '0');
        $zeroes = (int) ($parts[3] ?? 0) - strlen($fraction) + strlen($digits) - strlen($significant);
        if ($significant === '' || $zeroes < 0 || $zeroes > strlen((string) PHP_INT_MAX) - strlen($significant)) {
            return null;
        }
        $seconds = filter_var($significant . str_repeat('0', $zeroes), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $seconds === false ? null : $seconds;
    }

    /** Read every stored occurrence of a hook, or an exact argument tuple when specified. */
    public static function occurrences(array $snapshot, string $hook, ?array $args): iterable
    {
        $key = $args === null ? null : self::argsKey($args);
        foreach ($snapshot as $timestamp => $hooks) {
            $entries = $hooks[$hook] ?? null;
            if (!is_int($timestamp) || $timestamp < 1 || !is_array($entries)) {
                continue;
            }
            foreach ($key === null ? $entries : array_intersect_key($entries, [$key => true]) as $storedKey => $stored) {
                if (!is_array($stored['args'] ?? null)) {
                    continue;
                }
                yield [
                    'hook' => $hook, 'timestamp' => $timestamp, 'args' => $stored['args'], 'key' => $storedKey,
                    'schedule' => $stored['schedule'] ?? false,
                ];
            }
        }
    }

    /** Use WordPress's exact argument identity, including keys and types. */
    public static function argsKey(array $args): string
    {
        return md5(serialize($args));
    }

    /** Refresh before reading an occurrence after acquiring its owner's lock. */
    public static function exact(array $event): ?array
    {
        $snapshot = self::snapshot(true);
        foreach (self::occurrences([$event['timestamp'] => $snapshot[$event['timestamp']] ?? []], $event['hook'], $event['args']) as $stored) {
            return $stored;
        }
        return null;
    }

    /**
     * Write a recurring occurrence through the plugin's call and confirm its timestamp, argument tuple and recurrence.
     *
     * Only a request that began before the plugin was updated omits $write: it holds an earlier release's caller, whose
     * declared hook this method scheduled itself.
     */
    public static function scheduleRecurring(int $when, string $schedule, string $hook, array $args, ?callable $write = null): bool
    {
        // WordPress before 5.7 ignores the wp_error argument, so the fresh readback still decides success.
        $result = $write === null ? \wp_schedule_event($when, $schedule, $hook, $args, true) : $write($when, $args, $schedule);
        $stored = self::snapshot(true)[$when][$hook][self::argsKey($args)] ?? null;
        if (($stored['schedule'] ?? null) === $schedule) {
            return true;
        }
        return self::failedWrite($result, 'wp_schedule_event', $hook);
    }

    /**
     * Write a single wake and confirm a pending occurrence; core can collapse duplicate singles.
     *
     * Only a request that began before the plugin was updated omits $write, as in scheduleRecurring().
     */
    public static function scheduleSingle(int $when, string $hook, array $args = [], ?callable $write = null): bool
    {
        self::refresh();
        $result = $write === null ? \wp_schedule_single_event($when, $hook, $args, true) : $write($when, $args, null);
        self::refresh();
        if (self::next($hook, $args) !== null) {
            return true;
        }
        return self::failedWrite($result, 'wp_schedule_single_event', $hook);
    }

    /** Remove a single exact occurrence and confirm its absence. */
    public static function unschedule(array $event): bool
    {
        $result = \wp_unschedule_event($event['timestamp'], $event['hook'], $event['args'], true);
        if (self::exact($event) === null) {
            return true;
        }
        return self::failedWrite($result, 'wp_unschedule_event', $event['hook']);
    }

    /** Preserve core's schedule phase before removing a due recurring occurrence. */
    public static function consume(array $event, int $now): bool
    {
        if (is_string($event['schedule']) && $event['schedule'] !== '') {
            $result = \wp_reschedule_event($event['timestamp'], $event['schedule'], $event['hook'], $event['args'], true);
            $snapshot = self::snapshot(true);
            foreach (self::occurrences($snapshot, $event['hook'], $event['args']) as $stored) {
                if ($stored['timestamp'] > $now && $stored['schedule'] === $event['schedule']) {
                    return self::unschedule($event);
                }
            }
            return self::failedWrite($result, 'wp_reschedule_event', $event['hook']);
        }
        return self::unschedule($event);
    }

    /**
     * Report an available WordPress cause after failed readback and return false.
     * @param bool|\WP_Error|null $result
     */
    private static function failedWrite($result, string $operation, string $hook): bool
    {
        if ($result instanceof \WP_Error) {
            $code = (string) $result->get_error_code();
            $cause = ['cause' => 'WP_Error', 'causeCode' => $code];
            // Developer logs use fixed English text. Cron filters can supply arbitrary error messages.
            if ($code === 'could_not_set') {
                $cause['causeMessage'] = 'The cron event list could not be saved.';
            }
            Diagnostic::write(new PackageError('CRON_WRITE_FAILED', $operation . '.' . $hook,
                'The cron write could not be verified.', 'Check the WordPress cron option.'), $cause);
        }
        return false;
    }

    private static function refresh(): void
    {
        // Core can store cron in the alloptions blob, an individual key, or notoptions when absent.
        \wp_cache_delete('alloptions', 'options');
        \wp_cache_delete('cron', 'options');
        \wp_cache_delete('notoptions', 'options');
    }
}
