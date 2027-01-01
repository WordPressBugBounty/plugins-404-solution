<?php
/** Authenticated WordPress AJAX intake for deactivation feedback. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Survey;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Clock;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\Redactor;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Outbox;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending\SendingSection;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\UserInitiated;
use Throwable;

/** Validate a local choice and submit feedback through the existing outbox. */
final class Submission
{
    private SurveySection $section;
    private RuntimeConfig $config;
    private Outbox $outbox;
    private Log $log;
    private Clock $clock;

    /** Use the runtime's own outbox and log. */
    public function __construct(SurveySection $section, RuntimeConfig $config, Outbox $outbox, Log $log, Clock $clock)
    {
        $this->section = $section;
        $this->config = $config;
        $this->outbox = $outbox;
        $this->log = $log;
        $this->clock = $clock;
    }

    /** Authenticate the choice and return a WordPress JSON result. */
    public function handle(): void
    {
        try {
            $result = $this->process();
        } catch (Throwable $cause) {
            $result = ['code' => self::errorCode($cause)];
        }
        if (isset($result['code'])) {
            \wp_send_json_error($result);
            return;
        }
        \wp_send_json_success($result);
    }

    /**
     * The one place this class takes the POST source: the nonce is verified below in this same function
     * (UserInitiated::fromRequest), and the helpers read from the source they are handed.
     */
    private function process(): array
    {
        $post = RequestInput::post();
        $screen = self::postedText($post, 'screen');
        $capability = $this->section->capability($screen);
        if ($capability === null) {
            throw self::invalid('SURVEY_SCREEN_INVALID', 'screen', 'Use an enabled Plugins screen.');
        }
        $act = UserInitiated::fromRequest($this->section->nonceAction($screen), $capability);
        $intent = self::postedText($post, 'intent');
        if ($intent === 'skip') {
            $this->saveExtras($post, $intent, $screen);
            return ['status' => 'skipped'];
        }
        if ($intent !== 'submit') {
            throw self::invalid('SURVEY_INTENT_INVALID', 'intent', 'Submit or skip the survey.');
        }

        $reasonId = self::postedText($post, 'reason');
        $reason = $this->section->reasons()[$reasonId] ?? null;
        if ($reason === null) {
            throw self::invalid('SURVEY_REASON_INVALID', 'reason', 'Choose one of the configured reasons.');
        }
        $this->saveExtras($post, $intent, $screen);
        return $this->sendFeedback($post, $reasonId, $reason, $act);
    }

    /** A feedback-only failure may still leave through Core once the extras callback has confirmed the choice. */
    private function sendFeedback(RequestSource $post, string $reasonId, array $reason, UserInitiated $act): array
    {
        try {
            $report = $this->report($post, $reasonId, $reason);
            $receipt = $this->outbox->sendNow($report, $act, $this->section->deferAttempt());
        } catch (Throwable $cause) {
            return ['code' => self::errorCode($cause), 'choices_confirmed' => true];
        }
        if ($receipt->status === 'sent' || $receipt->status === 'queued') {
            return ['status' => $receipt->status, 'request_id' => $receipt->id];
        }
        $failure = ['code' => 'SURVEY_DELIVERY_FAILED', 'choices_confirmed' => true];
        $attempt = $receipt->result;
        if ($attempt !== null && $attempt->status > 0) {
            $failure['delivery_code'] = 'HTTP_' . $attempt->status;
        } elseif ($attempt !== null && $attempt->reason !== '') {
            $failure['delivery_code'] = $attempt->reason;
        }
        return $failure;
    }

    private static function errorCode(Throwable $cause): string
    {
        if ($cause instanceof PackageError) {
            return $cause->getCode();
        }
        $error = new PackageError(
            'SURVEY_SUBMISSION_FAILED', 'survey', 'The survey submission failed.',
            'Check the configured callbacks and the outbox diagnostic.', $cause
        );
        Diagnostic::write($error);
        return $error->getCode();
    }

    private function saveExtras(RequestSource $post, string $intent, string $screen): void
    {
        $fields = $this->section->extraFields();
        if ($intent === 'skip' && $fields === []) {
            return;
        }
        $values = [];
        foreach ($fields as $id => $definition) {
            $posted = $post->entry('extras', (string) $id);
            if ($posted !== null) {
                $values[$id] = self::clip($posted, 200);
            }
        }
        $this->section->callback('onExtras')($values, $intent, $screen);
    }

    private function report(RequestSource $post, string $reasonId, array $reason): Report
    {
        $includeTechnical = in_array(self::postedText($post, 'include_technical_details'), ['true', '1'], true);
        $email = $post->email('reply_email') ?? '';
        $details = $post->freeText('details') ?? '';
        $context = [
            'reason' => $reasonId,
            'sub_reasons' => self::subReasons($post, $reason['subReasons']),
            'details' => self::clip($details, 5000),
            'reply_email' => strlen($email) <= 254 ? $email : '',
            'include_technical_details' => $includeTechnical,
        ];
        if ($reason['betterPlugin']) {
            $better = (string) preg_replace('/[\r\n\t ]+/', ' ', $post->freeText('better_plugin') ?? '');
            $context['better_plugin'] = self::clip($better, 200);
        }
        if ($includeTechnical && !SendingSection::preparesOnDrain($this->config, Report::KIND_SURVEY)) {
            // A store codec that prepares on drain collects the technical details at its first drain instead.
            $context['technical'] = $this->technical();
        }
        return Report::create([
            'kind' => Report::KIND_SURVEY, 'fingerprint' => hash('sha256', $this->config->slug() . ':survey:' . $reasonId),
            'occurredAt' => $this->clock->now(), 'count' => 1, 'code' => 'deactivation_survey', 'message' => '',
            'file' => null, 'line' => null, 'frames' => [], 'level' => 'info', 'context' => $context, 'logExcerpt' => [],
        ]);
    }

    /** @param array<string, string> $allowed */
    private static function subReasons(RequestSource $post, array $allowed): array
    {
        $selected = [];
        foreach ($post->lines('sub_reasons') ?? [] as $id) {
            if (isset($allowed[$id])) {
                $selected[$id] = $id;
            }
        }
        return array_values($selected);
    }

    private function technical(): array
    {
        $redactor = new Redactor();
        $tail = [];
        foreach ($this->log->tail(20) as $entry) {
            $tail[] = self::clip($redactor->redact($entry->raw), 1000);
        }
        return [
            'schema_version' => 1,
            'versions' => [
                $this->config->slug() => $this->config->version(), 'wordpress' => \get_bloginfo('version'), 'php' => PHP_VERSION,
            ],
            'log_tail' => $tail,
        ];
    }

    private static function postedText(RequestSource $post, string $field): string
    {
        return $post->line($field) ?? '';
    }

    private static function clip(string $text, int $length): string
    {
        // Keep multibyte characters intact on hosts without the mbstring extension.
        return preg_match('/\A.{0,' . $length . '}/us', $text, $prefix) === 1 ? $prefix[0] : '';
    }

    private static function invalid(string $code, string $key, string $hint): PackageError
    {
        return new PackageError($code, 'survey.' . $key, 'The survey request value is invalid.', $hint);
    }
}
