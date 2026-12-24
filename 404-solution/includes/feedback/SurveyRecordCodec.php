<?php
/**
 * Fix the uninstall report's wire bytes at the right moment for each answer.
 *
 * Delivery replays context['payload_json'] on every attempt and refuses a
 * report whose projection changes between attempts (SENDING_PAYLOAD_CHANGED),
 * so the payload is fixed once and then stored. When it is fixed depends on the
 * opt-in:
 * - Technical details unticked: nothing site-specific is collected, so the
 *   payload is frozen as the answer is stored (encode()).
 * - Technical details ticked: the support-log excerpt must be read on the first
 *   drain after the click, not at the click. encode() stores only the answers
 *   (as ASCII JSON, which also fits a three-byte UTF-8 options table) and the
 *   package calls prepare() on the first drain, which builds the payload and
 *   returns the record in its stored shape. The package freezes that record in
 *   its claim, so retries and the first-failure email reuse the same bytes.
 * Reading a record back is the package default.
 */

declare(strict_types=1);

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending\PreparingRecordCodec;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending\ReportRecordCodec;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

final class ABJ404_Solution_SurveyRecordCodec implements PreparingRecordCodec {

    private ReportRecordCodec $stored;

    public function __construct() {
        $this->stored = new ReportRecordCodec();
    }

    /**
     * Store the report: frozen now when unticked, as answers to prepare on the first drain when ticked.
     *
     * @param array<string, mixed> $delivery
     * @return array<string, mixed>
     * @throws ABJ404_Solution_FeedbackReportError If the payload cannot be built or fails the schema.
     */
    public function encode(Report $report, array $delivery): array {
        return $this->stored->encode(self::withFrozenPayload($report), $delivery);
    }

    /**
     * @param array<string, mixed> $record
     */
    public function decode(array $record): Report {
        return $this->stored->decode($record);
    }

    /**
     * @param array<string, mixed> $record
     */
    public function isUserInitiated(array $record): bool {
        return $this->stored->isUserInitiated($record);
    }

    /**
     * Build the ticked report's payload on its first drain.
     *
     * Returns the record unchanged when it already holds its payload (an unticked
     * report, a record the earlier codec froze, or a retry). Changes only report
     * fields, has no durable effect, and does not throw when the log is unreadable
     * (SupportLogExcerpt::resolve returns the reason instead).
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     * @throws ABJ404_Solution_FeedbackReportError If the payload fails the schema.
     */
    public function prepare(array $record): array {
        $report = $this->stored->decode($record);
        $answersJson = $report->context['answers_json'] ?? null;
        if (isset($report->context['payload_json']) || !is_string($answersJson)) {
            return $record;
        }
        $answers = json_decode($answersJson, true);
        if (!is_array($answers)) {
            return $record;
        }
        $prepared = ABJ404_Solution_FeedbackSubmitter::prepare('uninstall', ABJ404_Solution_SurveyProjector::payload($answers));
        $context = array('payload_json' => $prepared->context['payload_json']);
        $freshReport = Report::create(array_replace($report->toArray(), array('context' => $context)));
        return array_replace($record, $this->stored->encode($freshReport, array()));
    }

    /**
     * Encoding the same report twice keeps the first payload: the bytes a
     * person agreed to send are the bytes that are sent.
     */
    private static function withFrozenPayload(Report $report): Report {
        $context = $report->context;
        $existing = $context['payload_json'] ?? null;
        if (is_string($existing) && $existing !== '') {
            return $report;
        }
        if (($context['include_technical_details'] ?? false) === true) {
            // Collected on the first drain (see prepare()). The answers are stored encoded:
            // raw answers can hold four-byte characters an old options table cannot keep.
            return Report::create(array_replace($report->toArray(), array(
                'context' => array('answers_json' => wp_json_encode($context)),
            )));
        }
        $payload = ABJ404_Solution_SurveyProjector::payload($context);
        $frozen = ABJ404_Solution_FeedbackSubmitter::prepare('uninstall', $payload)->context['payload_json'];

        // The encoded body also works on three-byte UTF-8 options tables.
        // Raw answers can contain four-byte characters and duplicate the body.
        return Report::create(array_replace($report->toArray(), array('context' => array('payload_json' => $frozen))));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SurveyRecordCodec::class);
}
