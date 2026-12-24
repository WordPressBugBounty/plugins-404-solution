<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Upgrade-only stand-in for the 4.4.2 SIGALRM boundary, which the current release no longer has.
 *
 * A request that booted on 4.4.2 keeps its loaded classes while an update swaps the plugin files, and the released post-response worker budget asks it right after a response was sent whether a signal budget exists.
 * Without this class that request ended on `Class "ABJ404_Solution_PcntlSignalAdapter" not found`. It answers every call the
 * released code makes the way a request that must simply finish needs: it reports that no signal budget exists, so the released budget records "unavailable" and arms no alarm (the current release arms its own deadline on the next request). Nothing in the current release uses it.
 * Delete with 4.4.2 update support: delete this file and its classmap entry (PluginUpdateReleasedRetiredClassesTest goes with the 4.4.2 fixtures).
 */
final class ABJ404_Solution_PcntlSignalAdapter {

    /** @return array<int, string> No function is owned any more. */
    public static function ownedFunctions(): array {
        return array();
    }

    /** @return bool Never: the released budget then arms nothing. */
    public static function supportsSignalBudget(): bool {
        return false;
    }

    /** @return bool */
    public static function enableAsyncSignals(): bool {
        return false;
    }

    /**
     * @param int $signal
     * @param callable $handler
     * @return bool
     */
    public static function installSignalHandler(int $signal, callable $handler): bool {
        return false;
    }

    /**
     * @param int $seconds
     * @return int No alarm was set or was pending.
     */
    public static function alarm(int $seconds): int {
        return 0;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PcntlSignalAdapter::class);
}
