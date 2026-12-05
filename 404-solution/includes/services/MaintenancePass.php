<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Validates durable maintenance pass records and applies successful phase outcomes.
 * The drain controls persistence, running phases, and when work is due.
 * @phpstan-import-type LogRetentionPlan from ABJ_404_Solution_RedirectsRetentionPolicy
 * @phpstan-type NGramTermCursor array{type:'category'|'tag'|'complete',after_id:non-negative-int}
 * @phpstan-type MaintenancePass array{version:1,type:'maintenance',id:non-empty-string,
 * created_at:int,updated_at:int,deleted_at:int|null,deadline:int,runs:non-negative-int,
 * phase:string,removed:array<array-key,non-negative-int>,log_plan:LogRetentionPlan|null,manual:bool,
 * duplicate_scan?:array{after_id:non-negative-int,max_id:non-negative-int},last_completed_at?:int|null,
 * log_batch_size?:int<1,1000>,ngram_term_cursor?:NGramTermCursor,retry_after?:non-negative-int}
 */
final class ABJ_404_Solution_MaintenancePass {
    /**
     * @param array<array-key,mixed> $pass
     * @param array<string,mixed> $stages The existing ordered stage map.
     * @phpstan-assert-if-true =MaintenancePass $pass
     */
    public static function isValid(array $pass, array $stages): bool {
        if (!self::validRetryAfter($pass)) { return false; }
        if (!self::validPassHeader($pass, $stages) || !is_array($pass['removed'] ?? null)) { return false; }
        if (!self::validRemovedCounts($pass['removed'])) { return false; }
        if (!self::validPhaseCursors($pass)) { return false; }
        return (!array_key_exists('log_batch_size', $pass) || (is_int($pass['log_batch_size'])
                && $pass['log_batch_size'] >= 1 && $pass['log_batch_size'] <= 1000))
            && (!isset($pass['last_completed_at']) || (is_int($pass['last_completed_at']) && $pass['last_completed_at'] >= 0))
            && array_key_exists('log_plan', $pass)
            && ABJ_404_Solution_RedirectsRetentionPolicy::storedSizePlanIsValid($pass['log_plan'])
            && (($pass['phase'] === 'complete') === ($pass['deleted_at'] !== null));
    }

    /** @param array<array-key,mixed> $pass */
    private static function validPhaseCursors(array $pass): bool {
        if (array_key_exists('duplicate_scan', $pass) && !self::validDuplicateScan($pass['duplicate_scan'])) {
            return false;
        }
        return !array_key_exists('ngram_term_cursor', $pass) || self::validNGramTermCursor($pass['ngram_term_cursor']);
    }

    /**
     * An absent cursor is an older pass; a present malformed cursor must never restart destructive work.
     * @param mixed $scan
     * @phpstan-assert-if-true array{after_id:non-negative-int,max_id:non-negative-int} $scan
     */
    private static function validDuplicateScan($scan): bool {
        return is_array($scan) && is_int($scan['after_id'] ?? null) && is_int($scan['max_id'] ?? null)
            && $scan['after_id'] >= 0 && $scan['max_id'] >= $scan['after_id'];
    }

    /**
     * Older passes have no term cursor; a present cursor must be readable before any work.
     * @param mixed $cursor
     * @phpstan-assert-if-true NGramTermCursor $cursor
     */
    private static function validNGramTermCursor($cursor): bool {
        return is_array($cursor) && in_array($cursor['type'] ?? null, ['category', 'tag', 'complete'], true)
            && is_int($cursor['after_id'] ?? null) && $cursor['after_id'] >= 0;
    }

    /** @param array<array-key,mixed> $pass Older passes may omit the failure cooldown. */
    private static function validRetryAfter(array $pass): bool {
        return !array_key_exists('retry_after', $pass)
            || (is_int($pass['retry_after']) && $pass['retry_after'] >= 0);
    }

    /** @param array<array-key,mixed> $removed */
    private static function validRemovedCounts(array $removed): bool {
        foreach ($removed as $count) {
            if (!is_int($count) || $count < 0) { return false; }
        }
        return true;
    }

    /**
     * Check identity and lifecycle independently of payloads.
     * @param array<array-key,mixed> $pass
     * @param array<string,mixed> $stages
     */
    private static function validPassHeader(array $pass, array $stages): bool {
        foreach (['created_at', 'updated_at', 'deadline', 'runs'] as $key) {
            if (!is_int($pass[$key] ?? null)) { return false; }
        }
        return ($pass['version'] ?? null) === 1 && ($pass['type'] ?? null) === 'maintenance'
            && is_string($pass['id'] ?? null) && $pass['id'] !== ''
            && array_key_exists('deleted_at', $pass) && ($pass['deleted_at'] === null || is_int($pass['deleted_at']))
            && $pass['runs'] >= 0
            && is_string($pass['phase'] ?? null) && ($pass['phase'] === 'complete' || isset($stages[$pass['phase']]))
            && is_bool($pass['manual'] ?? null);
    }

    /**
     * Validate and apply a successful phase's progress before its durable checkpoint.
     * @param MaintenancePass $pass
     * @param array{complete:bool,removed?:mixed,duplicate_scan?:mixed,ngram_term_cursor?:mixed} $outcome
     * @param array<string,mixed> $stages The existing ordered stage map.
     * @param callable():int $now Completion time, read only after the final phase.
     * @return array{pass:MaintenancePass,removed:non-negative-int}
     */
    public static function applyOutcome(array $pass, array $outcome, array $stages, callable $now): array {
        $removed = ABJ_404_Solution_ExactInteger::read($outcome['removed'] ?? 0, 0);
        if ($removed === null || $removed < 0) { throw new UnexpectedValueException('Maintenance phase reported an invalid removed count.'); }
        if (array_key_exists('duplicate_scan', $outcome)) {
            if ($pass['phase'] !== 'duplicates' || !self::validDuplicateScan($outcome['duplicate_scan'])) {
                throw new UnexpectedValueException('Maintenance duplicate phase returned an invalid scan checkpoint.');
            }
            $pass['duplicate_scan'] = $outcome['duplicate_scan'];
        }
        if (array_key_exists('ngram_term_cursor', $outcome)) {
            if ($pass['phase'] !== 'ngram_sync' || !self::validNGramTermCursor($outcome['ngram_term_cursor'])) {
                throw new UnexpectedValueException('Maintenance ngram phase returned an invalid term checkpoint.');
            }
            $pass['ngram_term_cursor'] = $outcome['ngram_term_cursor'];
        }
        $pass['removed'][$pass['phase']] = ($pass['removed'][$pass['phase']] ?? 0) + $removed;
        if ($outcome['complete']) { $pass = self::advance($pass, $stages, $now); }
        return ['pass' => $pass, 'removed' => $removed];
    }

    /**
     * @param MaintenancePass $pass
     * @param array<string,mixed> $stages
     * @param callable():int $now
     * @return MaintenancePass
     */
    private static function advance(array $pass, array $stages, callable $now): array {
        $phases = array_keys($stages);
        $index = array_search($pass['phase'], $phases, true);
        $pass['phase'] = $phases[$index + 1] ?? 'complete';
        if ($pass['phase'] === 'complete') {
            $pass['deleted_at'] = $now();
            $pass['last_completed_at'] = $pass['deleted_at'];
        }
        return $pass;
    }
}
