<?php

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capability;

/**
 * Capability-safe boundary for the pcntl signal functions.
 *
 * Hosts can remove the individual functions through disable_functions and
 * shared hosting or non-CLI builds can omit the pcntl extension entirely.
 * The caller checks supportsAlarm() once before enabling async dispatch,
 * installing the handler, and arming or disarming the alarm. This keeps a
 * post-response budget from failing halfway through the signal protocol.
 */
final class PcntlSignals
{
    /** Functions this boundary owns; consumed by the disable-functions lint. */
    private const OWNED_FUNCTIONS = [
        'pcntl_alarm',
        'pcntl_async_signals',
        'pcntl_signal',
    ];

    /** @return array<int, string> Functions whose direct use this boundary owns. */
    public static function ownedFunctions(): array
    {
        return self::OWNED_FUNCTIONS;
    }

    /**
     * Whether every function the post-response signal budget needs exists.
     *
     * Arming an alarm whose handler could not be installed would leave a
     * SIGALRM with the default disposition, which terminates the process.
     */
    public static function supportsAlarm(): bool
    {
        foreach (self::OWNED_FUNCTIONS as $function) {
            if (!\function_exists($function)) {
                return false;
            }
        }
        return true;
    }

    /** Enable asynchronous dispatch and return the previous setting, or false when unavailable. */
    public static function enableAsyncSignals(): bool
    {
        return \function_exists('pcntl_async_signals')
            && \pcntl_async_signals(true);
    }

    /** Install one signal handler when supported. */
    public static function installSignalHandler(int $signal, callable $handler): bool
    {
        return \function_exists('pcntl_signal')
            && \pcntl_signal($signal, $handler);
    }

    /** Set or clear the process alarm; zero means unavailable or no prior alarm. */
    public static function alarm(int $seconds): int
    {
        if (!\function_exists('pcntl_alarm')) {
            return 0;
        }
        return \pcntl_alarm($seconds);
    }
}
