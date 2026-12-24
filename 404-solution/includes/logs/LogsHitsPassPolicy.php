<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/LogsHitsTableStamp.php';

/**
 * Which kind of pass the logs-hits rollup needs next.
 *
 * The rollup is a derived cache: a FULL pass rebuilds it from the log table and is
 * the source of truth; a TAIL pass folds only the log rows newer than the rollup's
 * watermark into the published table. A full pass is expensive on a large site, so
 * it runs only when it has to: the table is missing, legacy or unreadable, its
 * watermark ran backwards (rows were removed), or the last full pass is
 * {@see self::RECONCILE_SECONDS} old (the daily reconcile that heals what a fold
 * cannot see, such as retention deletes). Everything else is none or a tail, so the
 * work of staying current follows the new rows, never the size of the table.
 */
final class ABJ404_Solution_LogsHitsPassPolicy {

    /** How long a full pass stays trusted before the next one reconciles the rollup. */
    public const RECONCILE_SECONDS = 86400;

    public const FULL = 'full';
    public const TAIL = 'tail';
    public const NONE = 'none';

    private function __construct() {
    }

    /**
     * @param array{version:int,max_log_id:int,full_pass_epoch:int|null,generation:string}|null $stamp
     *        The published table's decoded stamp, or null when it has none this code understands.
     * @param int $currentMax The newest log id.
     * @param int $now The current epoch.
     * @param callable():bool $tailPossible Whether the published table can be folded in place.
     *        Asked only when new rows exist, because it probes the schema.
     * @return string One of the FULL, TAIL and NONE constants.
     */
    public static function choose(?array $stamp, int $currentMax, int $now, callable $tailPossible): string {
        $epoch = $stamp['full_pass_epoch'] ?? null;
        if ($stamp === null || $stamp['version'] !== 2 || $epoch === null) {
            return self::FULL;
        }
        $age = $now - $epoch;
        if ($age < 0 || $age >= self::RECONCILE_SECONDS || $currentMax < $stamp['max_log_id']) {
            return self::FULL;
        }
        if ($currentMax === $stamp['max_log_id']) {
            return self::NONE;
        }
        return $tailPossible() ? self::TAIL : self::FULL;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsHitsPassPolicy::class);
}
