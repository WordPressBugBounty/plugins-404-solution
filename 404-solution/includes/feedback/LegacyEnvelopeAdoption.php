<?php
/** Transfer queued feedback from the old transient envelopes to the package. */

declare(strict_types=1);

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\AdoptResult;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledOutbox;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\InvalidReport;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Outbox;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending\ConsentGate;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Sending\ReportRecordCodec;

if (!defined('ABSPATH')) {
    exit;
}

final class ABJ_404_Solution_LegacyEnvelopeAdoption {

    /** Resume the data-only upgrade even after DB_VERSION has been stamped. */
    public static function resume(): void {
        try {
            if (ABJ_404_Solution_PluginAdminAccessPolicy::isRequestForCoreAdminList()
                    || ABJ_404_Solution_DatabaseUpgradeLegacyReports::isComplete()) {
                return;
            }
            self::run();
        } catch (Throwable $failure) {
            ABJ_404_Solution_FeedbackTransportLog::log('warn',
                'abj404_transport: legacy report adoption deferred (' . get_class($failure) . ' code ' . $failure->getCode() . ').');
        }
    }

    /** Preserve and import envelopes individually so each cleanup has a result. */
    public static function run(): void {
        $lock = new ABJ_404_Solution_SiteResourceLock('initialization');
        if (!$lock->acquire()) {
            return;
        }
        try {
            self::transferPending();
        } finally {
            $lock->release();
        }
    }

    private static function transferPending(): void {
        $source = ABJ_404_Solution_DatabaseUpgradeLegacyReports::class;
        $batch = $source::capture();
        if ($batch['envelopes'] === []) {
            if ($batch['sources_exhausted']) {
                $source::finish();
            }
            return;
        }
        $runtime = ABJ_404_Solution_SharedRuntime::get();
        $outbox = $runtime !== null ? $runtime->outbox() : null;
        if ($outbox === null || $outbox instanceof DisabledOutbox) {
            return;
        }
        $totals = new AdoptResult();
        foreach ($batch['envelopes'] as $uuid => $envelope) {
            self::transfer($outbox, $uuid, $envelope, $totals);
        }
        if ($batch['sources_exhausted']) {
            $source::finish();
        }
        ABJ_404_Solution_FeedbackTransportLog::log('info', 'abj404_transport: legacy report adoption ' . wp_json_encode($totals));
    }

    /** @param mixed $envelope The buffered legacy value. */
    private static function transfer(Outbox $outbox, string $uuid, $envelope, AdoptResult $totals): void {
        try {
            [$kind, $record] = self::convert($uuid, $envelope);
        } catch (ABJ_404_Solution_FeedbackReportError | InvalidReport $failure) { // allow-silent-catch: transferPending logs the aggregated rejection codes in AdoptResult
            $totals->reject((string)$failure->getCode());
            self::cleanUp($uuid);
            return;
        }
        $result = $outbox->adopt($kind, [$record]);
        $transferred = $result->imported + $result->skipped_duplicate === 1;
        $totals->imported += $result->imported;
        $totals->skipped_duplicate += $result->skipped_duplicate;
        $totals->dropped_no_consent += $result->dropped_no_consent;
        $totals->rejected += $result->rejected;
        foreach ($result->rejection_codes as $code => $count) {
            $totals->rejection_codes[$code] = ($totals->rejection_codes[$code] ?? 0) + $count;
        }
        if (isset($result->rejection_codes['SENDING_OUTBOX_FULL'])) {
            return;
        }
        if (self::cleanUp($uuid) && $transferred) {
            $outbox->releaseAdopted($kind, $uuid);
        }
    }

    /**
     * @param mixed $envelope
     * @return array{0: string, 1: array<mixed, mixed>}
     */
    private static function convert(string $uuid, $envelope): array {
        if (!is_array($envelope) || !is_string($envelope['type'] ?? null) || !is_array($envelope['payload'] ?? null)) {
            throw new ABJ_404_Solution_FeedbackReportError(
                'legacy_envelope_invalid', 'The legacy report envelope is malformed.', 'Check the legacy queue record shape.'
            );
        }
        $type = $envelope['type'];
        $payload = [];
        foreach ($envelope['payload'] as $key => $value) {
            if (!is_string($key)) {
                throw new ABJ_404_Solution_FeedbackReportError(
                    'legacy_payload_invalid', 'The legacy payload contains a non-string field name.',
                    'Check the legacy queue record shape.'
                );
            }
            $payload[$key] = $value;
        }
        $report = ABJ_404_Solution_FeedbackSubmitter::prepare(
            $type, $payload, $uuid, ['legacy_import' => true]
        );
        $record = (new ReportRecordCodec())->encode($report, [
            'request_id' => $uuid, 'attempts' => 0,
            ConsentGate::USER_ACT => $type === 'uninstall',
        ]);
        return [$report->kind, $record];
    }

    private static function cleanUp(string $uuid): bool {
        if (ABJ_404_Solution_DatabaseUpgradeLegacyReports::remove($uuid)) {
            return true;
        }
        ABJ_404_Solution_FeedbackTransportLog::log('warn', 'abj404_transport: legacy report cleanup deferred (legacy_source_retained)');
        return false;
    }
}
