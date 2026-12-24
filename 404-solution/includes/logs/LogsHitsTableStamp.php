<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The marker a pass stamps into the published logs-hits table's COMMENT.
 *
 * Two formats exist, and a reader never trusts one it does not know:
 *   - v1 `elapsed|max_log_id|v1:generation`, written by 4.4.1 and earlier;
 *   - v2 `elapsed|max_log_id|full_pass_epoch|v2:generation`, written from now on.
 * The second component is the rollup's watermark in both, so older readers that
 * only split on `|` keep working. Their generation check wants the comment to END
 * with `|v1:<generation>`, so a v2 table never matches an older process's
 * generation and that process simply runs its own full pass.
 *
 * The third v2 component is the epoch at which the last FULL pass published. A
 * tail pass keeps it, so the clock that schedules the next full reconcile is only
 * ever advanced by a full pass. A comment that is absent, malformed or carries a
 * version this code does not know decodes to null, which the pass planner treats
 * as a legacy table (a full pass).
 */
final class ABJ404_Solution_LogsHitsTableStamp {

    /** Pure format owner: no state, no database. */
    private function __construct() {
    }

    /**
     * @param int|float $elapsed Seconds the pass spent; informational only.
     * @return string The v2 comment.
     */
    public static function encode($elapsed, int $maxLogId, int $fullPassEpoch, string $generation): string {
        return $elapsed . '|' . $maxLogId . '|' . $fullPassEpoch . '|v2:' . $generation;
    }

    /**
     * @return array{version:int,max_log_id:int,full_pass_epoch:int|null,generation:string}|null
     */
    public static function decode(string $comment): ?array {
        // MySQL 5.0 to 5.1 answer an InnoDB table's comment with "; InnoDB free: N kB" appended: the engine's own
        // text, not part of the stamp, and a stamp that cannot be read back is never recognised as published.
        $comment = (string)preg_replace('/; InnoDB free: \d+ kB$/D', '', $comment);
        $parts = explode('|', $comment);
        $tag = array();
        if (count($parts) < 3 || preg_match('/^v([12]):([0-9a-f]{16})$/D', (string)end($parts), $tag) !== 1
            || !ctype_digit($parts[1])) {
            return null;
        }
        $version = (int)$tag[1];
        $epoch = null;
        if ($version === 2) {
            if (count($parts) !== 4 || !ctype_digit($parts[2]) || (int)$parts[2] <= 0) {
                return null;
            }
            $epoch = (int)$parts[2];
        } elseif (count($parts) !== 3) {
            return null;
        }
        return array('version' => $version, 'max_log_id' => (int)$parts[1],
            'full_pass_epoch' => $epoch, 'generation' => $tag[2]);
    }

    /** Whether the comment was stamped by this generation, in either format. */
    public static function matchesGeneration(string $comment, string $generation): bool {
        $stamp = self::decode($comment);
        return $stamp !== null && $stamp['generation'] === $generation;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_LogsHitsTableStamp::class);
}
