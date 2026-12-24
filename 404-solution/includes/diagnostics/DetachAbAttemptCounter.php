<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Persists the attempt ordinal for one detach A/B workload scope. */
final class ABJ404_Solution_DetachAbAttemptCounter {

    /** No slot could be reserved. Callers answer inert rather than guessing one. */
    const NO_SLOT = -1;

    /** Lifetime of a scope's attempt window. */
    const DEFAULT_TTL_SECONDS = 3600;

    /** Return the zero-based slot reserved by this request, or NO_SLOT. */
    public static function reserveNextSlot(ABJ404_Solution_DetachAbScope $scope): int {
        if ($scope->isSessionless()) {
            return self::NO_SLOT;
        }

        $key = $scope->transientKey();
        $count = ABJ404_Solution_DetachAbResolutionTracer::traceTransientOperation(
            'increment_cache_counter',
            $key,
            static function () use ($key): ?int {
                $legacyCount = ABJ404_Solution_ExactInteger::readOr(get_transient($key), 0, 0);
                $initialCount = $legacyCount === PHP_INT_MAX ? 1 : $legacyCount + 1;
                return ABJ404_Solution_ExpiringKeyStore::increment($key, self::DEFAULT_TTL_SECONDS, $initialCount);
            }
        );
        return $count === null ? self::NO_SLOT : $count - 1;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DetachAbAttemptCounter::class);
}
