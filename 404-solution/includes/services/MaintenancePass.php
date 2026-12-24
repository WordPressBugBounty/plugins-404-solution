<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Applies phase outcomes to the saved maintenance checkpoint.
 * @phpstan-import-type MaintenancePass from ABJ404_Solution_MaintenanceCheckpoint
 * @phpstan-import-type LogRetentionPlan from ABJ404_Solution_MaintenanceCheckpoint
 */
final class ABJ404_Solution_MaintenancePass {
    public const PUBLIC_INTERVAL_SECONDS = ABJ404_Solution_MaintenanceCheckpoint::PUBLIC_INTERVAL_SECONDS;

    /**
     * @param array<array-key,mixed> $pass
     * @param array<array-key,mixed>|null $releasedStages Upgrade-only, see phaseOrder().
     * @phpstan-assert-if-true =MaintenancePass $pass
     */
    public static function isValid(array $pass, ?array $releasedStages = null): bool {
        return ABJ404_Solution_MaintenanceCheckpoint::isValid($pass, self::phaseOrder($releasedStages));
    }

    /** @param array<array-key,mixed>|null $pass */
    public static function isPublicDue(?array $pass, int $now): bool {
        return ABJ404_Solution_MaintenanceCheckpoint::isPublicDue($pass, $now);
    }

    /**
     * @param mixed $plan
     * @phpstan-assert-if-true =LogRetentionPlan|null $plan
     */
    public static function storedSizePlanIsValid($plan): bool {
        return ABJ404_Solution_MaintenanceCheckpoint::storedSizePlanIsValid($plan);
    }

    /**
     * Upgrade-only: a drain from 4.4.3 that is still running after an update swapped the files passes the stage map it
     * runs phases from, so it is only handed phases listed there.
     * @param array<array-key,mixed>|null $releasedStages
     * @return list<array-key>
     */
    private static function phaseOrder(?array $releasedStages): array {
        return $releasedStages === null ? ABJ404_Solution_MaintenanceCheckpoint::PHASES : array_merge(array_keys($releasedStages), ['complete']);
    }

    /**
     * Validate and apply a successful phase's progress before its durable checkpoint.
     * @param MaintenancePass $pass
     * @param array{complete:bool,removed?:mixed,duplicate_scan?:mixed,ngram_term_cursor?:mixed} $outcome
     * @param (callable():int)|array<array-key,mixed> $now Completion time, read only after the final phase.
     *   Upgrade-only: a 4.4.3 drain passes its stage map here and the clock fourth.
     * @param (callable():int)|null $releasedNow
     * @return array{pass:MaintenancePass,removed:non-negative-int}
     */
    public static function applyOutcome(array $pass, array $outcome, $now, ?callable $releasedNow = null): array {
        // A clock can be an array callable, so the fourth argument is what marks the released shape.
        $releasedStages = $releasedNow !== null && is_array($now) ? $now : null;
        $clock = $releasedNow ?? $now;
        if (!is_callable($clock)) { throw new UnexpectedValueException('Maintenance outcome has no completion clock.'); }
        $removed = ABJ404_Solution_ExactInteger::read($outcome['removed'] ?? 0, 0);
        if ($removed === null || $removed < 0) { throw new UnexpectedValueException('Maintenance phase reported an invalid removed count.'); }
        if (array_key_exists('duplicate_scan', $outcome)) {
            if ($pass['phase'] !== 'duplicates' || !ABJ404_Solution_MaintenanceCheckpoint::validDuplicateScan($outcome['duplicate_scan'])) {
                throw new UnexpectedValueException('Maintenance duplicate phase returned an invalid scan checkpoint.');
            }
            $pass['duplicate_scan'] = $outcome['duplicate_scan'];
        }
        if (array_key_exists('ngram_term_cursor', $outcome)) {
            if ($pass['phase'] !== 'ngram_sync' || !ABJ404_Solution_MaintenanceCheckpoint::validNGramTermCursor($outcome['ngram_term_cursor'])) {
                throw new UnexpectedValueException('Maintenance ngram phase returned an invalid term checkpoint.');
            }
            $pass['ngram_term_cursor'] = $outcome['ngram_term_cursor'];
        }
        $pass['removed'][$pass['phase']] = ($pass['removed'][$pass['phase']] ?? 0) + $removed;
        if ($outcome['complete']) { $pass = self::advance($pass, self::phaseOrder($releasedStages), $clock); }
        return ['pass' => $pass, 'removed' => $removed];
    }

    /**
     * @param MaintenancePass $pass
     * @param list<array-key> $phases
     * @param callable():int $now
     * @return MaintenancePass
     */
    private static function advance(array $pass, array $phases, callable $now): array {
        $index = array_search($pass['phase'], $phases, true);
        $pass['phase'] = (string)($phases[$index + 1] ?? 'complete');
        if ($pass['phase'] === 'complete') {
            $pass['deleted_at'] = $now();
            $pass['last_completed_at'] = $pass['deleted_at'];
        }
        return $pass;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_MaintenancePass::class);
}
