<?php
/** Capture the mail outcome for the support report this request is sending. */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class ABJ_404_Solution_FeedbackDeliveryOutcome {

    private static ?string $reportId = null;
    private static ?bool $emailOk = null;

    /** Watch one report starting immediately before its synchronous dispatch. */
    public static function watch(string $reportId): void {
        self::$reportId = $reportId;
        self::$emailOk = null;
    }

    /** Record first that mail started and then whether WordPress confirmed it. */
    public static function record(string $reportId, bool $emailOk): void {
        if (self::$reportId === $reportId) {
            self::$emailOk = $emailOk;
        }
    }

    /** Return null for no mail attempt, and clear the watch in all cases. */
    public static function take(): ?bool {
        $emailOk = self::$emailOk;
        self::$reportId = null;
        self::$emailOk = null;
        return $emailOk;
    }
}
