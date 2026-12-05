<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The log writer of a caller that walks the front end's steps to see what they would do and must leave no
 * trace of having walked them ({@see ABJ_404_Solution_RedirectForecast}): every hit it is handed is dropped,
 * and a lookup value is answered with the id that means "none" without storing one.
 */
class ABJ_404_Solution_DiscardingLogWriter implements ABJ_404_Solution_LogWriteInterface {

    /** @inheritDoc */
    public function logRedirectHit(ABJ_404_Solution_RedirectHitLogEntry $entry): void {
    }

    /** @inheritDoc */
    public function queueLogEntry(array $entry): void {
    }

    /** @inheritDoc */
    public function flushLogQueue(): void {
    }

    /** @inheritDoc */
    public function insertLookupValueAndGetID($valueToInsert) {
        return 0;
    }

    /** @inheritDoc */
    public function getLookupIDForUser($userName) {
        return 0;
    }

    /** @inheritDoc */
    public function correctDuplicateLookupValues(): void {
    }

    /** @inheritDoc */
    public static function decompressPipelineTrace(?string $raw): ?array {
        return ABJ_404_Solution_LogsRepository::decompressPipelineTrace($raw);
    }
}
