<?php
/**
 * Map a package survey submission onto the uninstall report the 404 Solution
 * server already accepts, field for field.
 *
 * The shared survey job stores the person's answers as context keys
 * (reason, sub_reasons, details, reply_email, include_technical_details,
 * better_plugin). The report server's schema and its stored history use the
 * older wire names, so the mapping lives here once, and the outbox codec
 * freezes the result once: at intake for an unticked report, on the first drain
 * for a ticked one (see ABJ404_Solution_SurveyRecordCodec).
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

final class ABJ404_Solution_SurveyProjector {

    /** The reason whose free text the wire format keeps in its own field. */
    private const OTHER_REASON = 'other';

    /**
     * Build the schema-valid uninstall payload for one submission.
     *
     * The "Include technical details" box is the diagnostic opt-in (F1 in
     * docs/diagnostic-catalog.md): unticked, no site-identifying or diagnostic
     * field is collected at all, so the minimal builder runs and the log excerpt
     * is never read. Ticked, the full builder runs (on the first drain, so the excerpt is
     * the log as it is then) and a log we could not read
     * reports the reason instead of arriving as the same empty string an opt-out
     * produces.
     *
     * @param array<array-key, mixed> $context The survey report's context or decoded answers.
     * @return array<string, mixed>
     */
    public static function payload(array $context): array {
        $includeDiagnostics = ($context['include_technical_details'] ?? false) === true;
        $extras = self::extras($context, $includeDiagnostics);
        return $includeDiagnostics
            ? ABJ404_Solution_FeedbackPayloadBuilder::build('uninstall', $extras)
            : ABJ404_Solution_FeedbackPayloadBuilder::buildMinimal('uninstall', $extras);
    }

    /**
     * The answer fields of the uninstall payload, under their wire names.
     *
     * @param array<array-key, mixed> $context The survey report's context.
     * @return array<string, mixed>
     */
    private static function extras(array $context, bool $includeDiagnostics): array {
        $reason = self::text($context, 'reason');
        $details = self::text($context, 'details');
        $isOther = $reason === self::OTHER_REASON;
        $subReasons = is_array($context['sub_reasons'] ?? null) ? $context['sub_reasons'] : array();

        return array(
            'uninstall_reason'    => $reason,
            'selected_issues'     => implode(',', array_filter($subReasons, 'is_string')),
            'followup_details'    => $isOther ? '' : $details,
            'better_plugin_name'  => self::text($context, 'better_plugin'),
            'other_reason_text'   => $isOther ? $details : '',
            'contact_email'       => self::text($context, 'reply_email'),
            'include_diagnostics' => $includeDiagnostics,
            'debug_log'           => $includeDiagnostics
                ? ABJ404_Solution_SupportLogExcerpt::resolve('Uninstall diagnostics') : '',
        );
    }

    /**
     * @param array<array-key, mixed> $context
     */
    private static function text(array $context, string $key): string {
        return is_string($context[$key] ?? null) ? $context[$key] : '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SurveyProjector::class);
}
