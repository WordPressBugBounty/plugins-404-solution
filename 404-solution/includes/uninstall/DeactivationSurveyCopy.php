<?php
/**
 * The deactivation dialog's reasons, follow-ups, keep-data choices and copy.
 *
 * The shared survey job evaluates these three callables when it renders the
 * dialog on the Plugins screen, never while the runtime configuration is built,
 * so the translations are read after WordPress has loaded the text domain.
 * Reason ids and sub-reason ids are wire values the report server stores: do
 * not rename them.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

final class ABJ404_Solution_DeactivationSurveyCopy {

    /**
     * Why the person is deactivating, with the follow-up choices of each reason.
     *
     * @return array<string, string|array{label: string, subReasonPrompt?: string, subReasons?: array<string, string>, betterPlugin?: bool}>
     */
    public static function reasons(): array {
        return array(
            'temporary' => __('Temporary deactivation for debugging', '404-solution'),
            'not-working' => array(
                'label' => __('The plugin is not working as expected', '404-solution'),
                'subReasonPrompt' => __('What specifically isn\'t working?', '404-solution'),
                'subReasons' => array(
                    'redirects-not-triggering' => __('Redirects not triggering/working', '404-solution'),
                    'settings-not-saving' => __('Settings not saving', '404-solution'),
                    'admin-errors' => __('Admin pages showing errors', '404-solution'),
                    'suggestions-not-appearing' => __('Suggestions not appearing', '404-solution'),
                    'plugin-conflicts' => __('Conflicts with other plugins', '404-solution'),
                    'other-issue' => __('Other issue (please specify below)', '404-solution'),
                ),
            ),
            'found-better' => array(
                'label' => __('I found a better plugin', '404-solution'),
                'betterPlugin' => true,
            ),
            'no-longer-needed' => __('I no longer need this functionality', '404-solution'),
            'too-complicated' => array(
                'label' => __('Too complicated to configure', '404-solution'),
                'subReasonPrompt' => __('What was confusing?', '404-solution'),
                'subReasons' => array(
                    'settings-confusing' => __('Settings are confusing', '404-solution'),
                    'too-many-options' => __('Too many options', '404-solution'),
                    'unclear-docs' => __('Unclear documentation', '404-solution'),
                    'other-confusion' => __('Other (please specify below)', '404-solution'),
                ),
            ),
            'performance' => array(
                'label' => __('Performance issues', '404-solution'),
                'subReasonPrompt' => __('What type of performance issue?', '404-solution'),
                'subReasons' => array(
                    'slow-admin' => __('Slow admin dashboard', '404-solution'),
                    'slow-frontend' => __('Slow frontend page loads', '404-solution'),
                    'high-database' => __('High database usage', '404-solution'),
                    'memory-issues' => __('Memory issues', '404-solution'),
                    'other-performance' => __('Other (please specify below)', '404-solution'),
                ),
            ),
            'other' => __('Other reason', '404-solution'),
        );
    }

    /**
     * What happens to the person's data on uninstall. Both boxes start ticked:
     * the safe choice keeps everything.
     *
     * @return array<string, array{type: string, label: string, help: string, default: bool}>
     */
    public static function extraFields(): array {
        $redirectCount = ABJ404_Solution_UninstallDiagnostics::getRedirectCount();
        return array(
            'keep_redirects' => array(
                'type' => 'checkbox',
                'label' => sprintf(
                    /* translators: %d is the number of redirects stored on this site. */
                    _n('Keep my redirect (%d)', 'Keep my redirects (%d)', $redirectCount, '404-solution'),
                    $redirectCount
                ),
                'help' => __('Saved for later if you reinstall', '404-solution'),
                'default' => true,
            ),
            'keep_logs' => array(
                'type' => 'checkbox',
                'label' => __('Keep 404 logs', '404-solution'),
                'help' => __('Cache tables are always deleted (can be rebuilt)', '404-solution'),
                'default' => true,
            ),
        );
    }

    /**
     * The dialog's text.
     *
     * @return array<string, string>
     */
    public static function strings(): array {
        return array(
            'title' => __('404 Solution - Deactivation Options', '404-solution'),
            'prompt' => __('Help us improve (Optional)', '404-solution'),
            'reasonLabel' => __('Why are you deactivating?', '404-solution'),
            'submit' => __('Email Feedback & Deactivate', '404-solution'),
            'skip' => __('Deactivate without feedback', '404-solution'),
            'cancel' => __('Cancel', '404-solution'),
            'close' => __('Close', '404-solution'),
            'includeTechnicalDetails' => __('Include technical details (site URL, system info, plugin counts, and a sanitized log excerpt) to help diagnose the issue', '404-solution'),
            'includeTechnicalDetailsHelp' => sprintf(
                /* translators: %s is the URL of the plugin listing with its privacy disclosure. */
                __('Privacy details (retention, erasure path, processing region): %s', '404-solution'),
                'https://wordpress.org/plugins/404-solution/#description'
            ),
            'detailsLabel' => __('Additional details (optional):', '404-solution'),
            'detailsPlaceholder' => __('Any other information about the issue...', '404-solution'),
            'replyEmailLabel' => __('Your email (optional):', '404-solution'),
            'replyEmailPlaceholder' => __('For follow-up if needed', '404-solution'),
            'betterPluginLabel' => __('Which plugin are you switching to?', '404-solution'),
            'betterPluginPlaceholder' => __('Plugin name (optional)', '404-solution'),
            'sending' => __('Processing...', '404-solution'),
            'saving' => __('Processing...', '404-solution'),
            'failure' => __('Could not save preferences. Your choices may not be preserved.', '404-solution'),
            'deactivating' => __('Deactivating...', '404-solution'),
            'continueWithoutSaving' => __('Deactivate with the last saved choices', '404-solution'),
            'deactivationFailure' => __('WordPress could not confirm deactivation. Reload the Plugins page to check the plugin.', '404-solution'),
            'feedbackAccepted' => __('Thank you for your feedback.', '404-solution'),
            /* translators: Keep {code} unchanged. It is replaced with the feedback error code. */
            'feedbackFailed' => __('Your feedback could not be sent ({code}).', '404-solution'),
        );
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_DeactivationSurveyCopy::class);
}
