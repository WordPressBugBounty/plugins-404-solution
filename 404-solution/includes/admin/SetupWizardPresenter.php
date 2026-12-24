<?php

// allow-no-test-found: covered by tests/SetupWizardTest.php through setup wizard admin render entry points.

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once dirname(__DIR__) . '/core/SetupWizard.php';

/**
 * Renders setup wizard admin presentation assets.
 */
class ABJ404_Solution_SetupWizardPresenter {

    /** Script and stylesheet handle of the wizard. */
    private const ASSET_HANDLE = 'abj404-setup-wizard';

    /**
     * Enqueue the wizard's stylesheet and footer script, with the script's translated strings.
     *
     * The stylesheet depends on the plugin's admin stylesheet so it prints after it: both style .abj404-toast,
     * and the wizard's rules win.
     *
     * @return void
     */
    public static function enqueueAssets(): void {
        ABJ404_Solution_WPUtils::my_wp_enq_style(self::ASSET_HANDLE,
            ABJ404_URL . 'includes/html/setupWizardStyles.css', array('abj404solution-styles'));
        ABJ404_Solution_WPUtils::my_wp_enq_scrpt(self::ASSET_HANDLE,
            ABJ404_URL . 'includes/js/setupWizard.js', array(), false, true);
        wp_localize_script(self::ASSET_HANDLE, 'abj404SetupWizard', self::scriptStrings());
    }

    /**
     * KD-565: the 4.4.2 SetupWizard, still in memory while an update replaces the files, registered this on admin_head
     * and calls it there. It queues the stylesheet and the footer script as enqueueAssets() does and prints the
     * stylesheet at once, because admin_head is past the point where WordPress prints queued styles. Delete with 4.4.2
     * update support.
     *
     * @return void
     */
    public static function outputStyles(): void {
        self::enqueueAssets();
        wp_print_styles(self::ASSET_HANDLE);
    }

    /**
     * KD-565: the 4.4.2 SetupWizard registered this on admin_footer (priority 20) and calls it there, after
     * outputStyles() has queued the footer script, which WordPress prints once the admin_footer hooks have run. It
     * queues the script only when nothing has. Delete with 4.4.2 update support.
     *
     * @return void
     */
    public static function outputScript(): void {
        if (!wp_script_is(self::ASSET_HANDLE, 'enqueued')) {
            self::enqueueAssets();
        }
    }

    /**
     * Translated strings the wizard script shows, keyed by the property it reads.
     *
     * @return array<string,string>
     */
    public static function scriptStrings(): array {
        return array(
            'missingNonceMessage' => __('Could not save settings - missing security token. The wizard may appear again on next visit.', '404-solution'),
            'dismissalFailedMessage' => __('Could not save dismissal. The wizard may appear again on next visit.', '404-solution'),
            'dismissalPrefix' => __('Could not save dismissal: ', '404-solution'),
            'dismissalSuffix' => __(' The wizard may appear again on next visit.', '404-solution'),
            'networkErrorMessage' => __('Network error - could not save dismissal. The wizard may appear again on next visit.', '404-solution'),
            'closeLabel' => __('Close', '404-solution'),
            'savingLabel' => __('Saving...', '404-solution'),
        );
    }

    /**
     * Output the modal HTML structure.
     *
     * @return void
     */
    public static function outputModalHTML(): void {
        $templatePath = self::modalTemplatePath();
        $answers = ABJ404_Solution_SetupWizardAnswerPolicy::defaultAnswers();
        $alertsAvailable = ABJ404_Solution_SetupWizardAnswerPolicy::captures404s($answers);
        $adminEmail = ABJ404_Solution_SetupWizardOptionStore::adminEmail();

        ABJ404_Solution_AdminOutput::emit(self::fillTpl($templatePath, 'setup wizard modal template', array(
            'nonce_field' => self::renderNonceField(),
            'welcome_heading' => esc_html__('Welcome to 404 Solution', '404-solution'),
            'intro' => esc_html__('Choose how missing pages are handled. You can change these settings later in Options.', '404-solution'),
            'q1_heading' => esc_html__('When a page is not found, what should happen?', '404-solution'),
            'q1_redirect_checked' => self::checkedAttribute($answers['q1'], 'redirect'),
            'q1_redirect_label' => esc_html__('Redirect to the closest match (recommended)', '404-solution'),
            'q1_redirect_desc' => esc_html__('When no close match is found, show a 404 page that suggests similar pages.', '404-solution'),
            'q1_default_checked' => self::checkedAttribute($answers['q1'], 'default'),
            'q1_default_label' => esc_html__('Show a 404 page that suggests similar pages', '404-solution'),
            'q1_default_desc' => esc_html__('Visitors are never redirected automatically. Redirects you create yourself still work.', '404-solution'),
            'q2_heading' => esc_html__('Log 404 errors for review?', '404-solution'),
            'q2_yes_checked' => self::checkedAttribute($answers['q2'], 'yes'),
            'q2_yes_label' => esc_html__('Yes, log 404 errors', '404-solution'),
            'q2_yes_desc' => esc_html__('Missing URLs are listed under Captured 404s so you can create redirects for them.', '404-solution'),
            'q2_no_checked' => self::checkedAttribute($answers['q2'], 'no'),
            'q2_no_label' => esc_html__("No, don't log 404s", '404-solution'),
            'q2_no_desc' => esc_html__('Missing URLs are not recorded. This does not change how visitors are redirected.', '404-solution'),
            'q3_heading' => esc_html__('Email me about missing pages?', '404-solution'),
            'q3_group_disabled' => $alertsAvailable ? '' : ' disabled',
            'q3_yes_checked' => self::checkedAttribute($answers['q3'], 'yes'),
            'q3_yes_label' => esc_html(sprintf(
                /* translators: %d is the number of captured 404 URLs that triggers an email. */
                __('Yes, email me when %d or more 404s have been captured (recommended)', '404-solution'),
                ABJ404_Solution_SetupWizardAnswerPolicy::ALERT_THRESHOLD
            )),
            'q3_yes_desc' => esc_html($adminEmail === ''
                ? __("Checked weekly. The email is sent to the site administrator.", '404-solution')
                : sprintf(
                    /* translators: %s is the site administrator's email address. */
                    __('Checked weekly. The email is sent to %s.', '404-solution'),
                    $adminEmail
                )),
            'q3_no_checked' => self::checkedAttribute($answers['q3'], 'no'),
            'q3_no_label' => esc_html__("No, I'll check manually", '404-solution'),
            'q3_no_desc' => esc_html__('You can always enable email alerts later in Options', '404-solution'),
            'q3_unavailable_hidden' => $alertsAvailable ? ' hidden' : '',
            'q3_unavailable_note' => esc_html__('Email alerts need the list of missing pages, so they are off while logging is off.', '404-solution'),
            'skip_label' => esc_html__('Skip Setup', '404-solution'),
            'save_label' => esc_html__('Save & Get Started', '404-solution'),
        )));
    }

    /**
     * Render a template with string placeholders.
     *
     * @param string $path Absolute template path.
     * @param string $assetLabel Human-readable asset label for diagnostics.
     * @param array<string,string> $vars Escaped placeholder values.
     * @return string Rendered template.
     */
    private static function fillTpl(string $path, string $assetLabel, array $vars): string {
        $template = self::readSetupWizardAsset($path, $assetLabel);
        $replacements = array();
        foreach ($vars as $key => $value) {
            $replacements['{' . $key . '}'] = $value;
        }

        return strtr($template, $replacements);
    }

    /**
     * Read a setup wizard asset and preserve the failed path in diagnostics.
     *
     * @param string $path Absolute asset path.
     * @param string $assetLabel Human-readable asset label.
     * @return string Asset contents.
     */
    private static function readSetupWizardAsset(string $path, string $assetLabel): string {
        try {
            return ABJ404_Solution_FileSystemService::readFileContents($path, false);
        } catch (Throwable $e) {
            // Built before the throw because WPCS cannot escape a Throwable argument; its text is escaped
            // (~/dev/wp-plugin-shared/docs/exception-escaping.md, rule 3).
            $failure = new ABJ404_Solution_SetupWizardAssetException(
                \esc_html('Could not load ' . $assetLabel . ' from ' . $path . ': ' . $e->getMessage()),
                0,
                $e
            );
            throw $failure;
        }
    }

    /**
     * The modal template file, which the abj404_setup_wizard_modal_template_path filter may replace
     * (a site supplying its own copy of the template).
     *
     * @return string Filtered path when it is a non-empty string, otherwise the bundled template.
     */
    private static function modalTemplatePath(): string {
        $defaultPath = dirname(__DIR__) . '/html/setupWizardModal.html';
        $filtered = apply_filters('abj404_setup_wizard_modal_template_path', $defaultPath);
        if (!is_string($filtered) || $filtered === '') {
            return $defaultPath;
        }

        return $filtered;
    }

    /**
     * Return a leading-space checked attribute for selected radio options.
     *
     * @param string $current Current option value.
     * @param string $candidate Candidate option value.
     * @return string Attribute fragment.
     */
    private static function checkedAttribute(string $current, string $candidate): string {
        return $current === $candidate ? ' checked' : '';
    }

    /**
     * WordPress nonce field HTML, returned so it can be inserted into the template.
     *
     * @return string Nonce input HTML.
     */
    private static function renderNonceField(): string {
        return wp_nonce_field('abj404_setup_wizard', 'abj404_setup_wizard_nonce', true, false);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SetupWizardPresenter::class);
}
