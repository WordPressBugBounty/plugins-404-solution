<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

// allow-no-test-found: covered by tests/SetupWizardFormSubmissionTest.php through setup wizard form submission entry points.

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Validates setup wizard answers and maps them to setup decisions.
 */
class ABJ404_Solution_SetupWizardAnswerPolicy {

    /** @var array<string,string> */
    private const DEFAULT_ANSWERS = array(
        'q1' => 'redirect',
        'q2' => 'yes',
        'q3' => 'yes',
    );

    /** Captured-404 count at which the weekly alert email is sent. */
    public const ALERT_THRESHOLD = 50;

    /** @var array<string,array<int,string>> */
    private const ALLOWED_VALUES = array(
        'q1' => array('redirect', 'default'),
        'q2' => array('yes', 'no'),
        'q3' => array('yes', 'no'),
    );

    /**
     * Return validated answers from a submitted setup wizard request.
     *
     * KD-565, for the length of a plugin update: the parameter carries no type declaration because a setup wizard that
     * booted on 4.4.2 (its handleFormSubmission() runs on admin_init, registered at boot) autoloads this class from the
     * swapped files and passes the raw POST array, as 4.4.2's signature took an array. The current wizard passes the
     * RequestSource. Delete with 4.4.2 update support: restore the RequestSource type declaration and delete the array
     * branch and answersFromReleasedPost().
     *
     * @param RequestSource|array<string,mixed> $post The verified POST source of the submitted wizard (an array only from
     *     a wizard that booted on 4.4.2).
     * @return array{q1:string,q2:string,q3:string}
     */
    public static function answersFromRequest($post): array {
        if (is_array($post)) {
            return self::answersFromReleasedPost($post);
        }
        return self::answersFromRaw(array(
            'q1' => $post->line('abj404_setup_q1') ?? self::DEFAULT_ANSWERS['q1'],
            'q2' => $post->line('abj404_setup_q2') ?? self::DEFAULT_ANSWERS['q2'],
            'q3' => $post->line('abj404_setup_q3') ?? self::DEFAULT_ANSWERS['q3'],
        ));
    }

    /**
     * The answers of a POST array, read the way 4.4.2 read them: a missing or non-scalar value is the default, any other
     * value is sanitized as one line of text, and answersFromRaw() then keeps only an allowed value.
     *
     * Delete with 4.4.2 update support.
     *
     * @param array<string,mixed> $post The raw POST array a setup wizard that booted on 4.4.2 passes.
     * @return array{q1:string,q2:string,q3:string}
     */
    private static function answersFromReleasedPost(array $post): array {
        $answers = array();
        foreach (self::DEFAULT_ANSWERS as $question => $default) {
            $value = $post['abj404_setup_' . $question] ?? null;
            $answers[$question] = is_scalar($value) ? sanitize_text_field((string)$value) : $default;
        }
        return self::answersFromRaw($answers);
    }

    /**
     * Return validated default answers for the rendered wizard form.
     *
     * @return array{q1:string,q2:string,q3:string}
     */
    public static function defaultAnswers(): array {
        $answers = self::DEFAULT_ANSWERS;

        if (function_exists('apply_filters')) {
            $filtered = apply_filters('abj404_setup_wizard_default_answers', $answers);
            if (is_array($filtered)) {
                $answers = array_merge($answers, $filtered);
            }
        }

        return self::answersFromRaw($answers);
    }

    /**
     * Apply validated setup answers to an existing options array.
     *
     * @param array<string,mixed> $options Existing plugin options.
     * @param array{q1:string,q2:string,q3:string} $answers Validated setup answers.
     * @param string $adminEmail Site admin email address.
     * @return array<string,mixed> Updated plugin options.
     */
    public static function applyToOptions(array $options, array $answers, string $adminEmail): array {
        $redirectOptions = array(
            'redirect' => array(
                'auto_redirects' => '1',
                'auto_cats' => '1',
                'auto_tags' => '1',
            ),
            'default' => array(
                'auto_redirects' => '0',
                'auto_cats' => '0',
                'auto_tags' => '0',
            ),
        );

        foreach ($redirectOptions[$answers['q1']] as $key => $value) {
            $options[$key] = $value;
        }

        ABJ404_Solution_SettingsRedirectPolicy::initializeSuggestionDestination($options);
        $options['capture_404'] = self::captures404s($answers) ? '1' : '0';

        if (self::sendsEmailAlerts($answers)) {
            $options['admin_notification'] = (string)self::ALERT_THRESHOLD;
            $options['admin_notification_frequency'] = 'weekly';
            $options['admin_notification_email'] = $adminEmail;
        }

        return $options;
    }

    /**
     * Build the admin redirect path after setup submission.
     *
     * @param array{q1:string,q2:string,q3:string} $answers Validated setup answers.
     * @return string Relative admin path.
     */
    public static function redirectPath(array $answers): string {
        $path = 'options-general.php?page=abj404_solution&setup_complete=1';
        if (self::captures404s($answers)) {
            $path .= '&subpage=abj404_captured';
        }

        return $path;
    }

    /**
     * Return whether the validated answers enable weekly captured-404 email alerts.
     *
     * @param array{q1:string,q2:string,q3:string} $answers Validated setup answers.
     * @return bool
     */
    public static function sendsEmailAlerts(array $answers): bool {
        return self::captures404s($answers) && $answers['q3'] === 'yes';
    }

    /**
     * Return whether the validated answers enable captured 404 logging.
     *
     * @param array{q1:string,q2:string,q3:string} $answers Validated setup answers.
     * @return bool
     */
    public static function captures404s(array $answers): bool {
        return $answers['q2'] === 'yes';
    }

    /**
     * @param array<string,mixed> $raw
     * @return array{q1:string,q2:string,q3:string}
     */
    private static function answersFromRaw(array $raw): array {
        $answers = array(
            'q1' => self::validAnswerValue($raw['q1'] ?? '', self::ALLOWED_VALUES['q1'], self::DEFAULT_ANSWERS['q1']),
            'q2' => self::validAnswerValue($raw['q2'] ?? '', self::ALLOWED_VALUES['q2'], self::DEFAULT_ANSWERS['q2']),
            'q3' => self::validAnswerValue($raw['q3'] ?? '', self::ALLOWED_VALUES['q3'], self::DEFAULT_ANSWERS['q3']),
        );

        // Email alerts are about captured 404s, so they cannot be on while capturing is off.
        // The wizard disables the question in that case; a disabled radio group submits no
        // value, so this is also what keeps the stored answer consistent with the form.
        if (!self::captures404s($answers)) {
            $answers['q3'] = 'no';
        }

        return $answers;
    }

    /**
     * @param mixed $value Candidate value.
     * @param array<int,string> $allowed Allowed values.
     */
    private static function validAnswerValue($value, array $allowed, string $default): string {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $default;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SetupWizardAnswerPolicy::class);
}
