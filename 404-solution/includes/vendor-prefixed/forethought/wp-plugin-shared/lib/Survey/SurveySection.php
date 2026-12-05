<?php
/** Plugin configuration and late-bound copy for the deactivation survey. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Survey;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Disabled\DisabledSurvey;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Outbox;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\SystemClock;
use Throwable;

/** Validate structure at boot and evaluate the plugin's definitions when needed. */
final class SurveySection
{
    public const SITE_SCREEN = 'plugins';
    public const NETWORK_SCREEN = 'plugins-network';

    /** Translation keys required by the markup or the script. */
    public const STRING_KEYS = [
        'title', 'prompt', 'reasonLabel', 'submit', 'skip', 'cancel', 'close',
        'includeTechnicalDetails', 'includeTechnicalDetailsHelp',
        'detailsLabel', 'detailsPlaceholder', 'replyEmailLabel', 'replyEmailPlaceholder',
        'betterPluginLabel', 'betterPluginPlaceholder', 'sending', 'saving', 'failure',
    ];

    private const REQUIRED = ['reasons', 'extraFields', 'strings', 'ajaxAction', 'screens'];
    private const CAPABILITIES = [self::SITE_SCREEN => 'activate_plugins', self::NETWORK_SCREEN => 'manage_network_plugins'];

    /** @var array Validated section, including callbacks that have not run. */
    private array $section;

    private function __construct(array $section)
    {
        $this->section = $section;
    }

    /**
     * Build the configured job or the disabled implementation when omitted.
     *
     * @return DisabledSurvey|Dialog
     */
    public static function job(RuntimeConfig $config, Log $log, Outbox $outbox): Job
    {
        $section = $config->section('survey');
        if ($section === null) {
            return new DisabledSurvey();
        }
        $survey = self::fromArray($section, $config->slug());
        $submission = new Submission($survey, $config, $outbox, $log, new SystemClock());
        return new Dialog($survey, $config, $submission);
    }

    /** Validate keys and callback types without invoking plugin code. */
    public static function fromArray(array $section, string $slug): self
    {
        $required = array_fill_keys(self::REQUIRED, true);
        foreach (array_diff_key($section, $required + ['deferAttempt' => true]) as $key => $value) {
            throw new ConfigError('CONFIG_UNKNOWN_KEY', \esc_html('survey.' . $key), 'The survey key is unrecognized.', 'Remove this key.');
        }
        foreach (array_diff_key($required, $section) as $key => $value) {
            throw self::missing(\esc_html($key));
        }
        foreach (['reasons', 'extraFields', 'strings'] as $key) {
            if (!is_callable($section[$key])) {
                throw self::invalid(\esc_html($key), 'Supply a callable returning an array.');
            }
        }
        if (preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) !== 1) {
            throw new ConfigError('CONFIG_INVALID_VALUE', 'slug', 'The survey needs a WordPress plugin slug.', 'Use lowercase letters, digits and hyphens.');
        }
        $action = $section['ajaxAction'];
        if (!is_string($action) || preg_match('/\A[A-Za-z0-9_-]+\z/', $action) !== 1) {
            throw self::invalid('ajaxAction', 'Supply the full slug-derived WordPress AJAX action.');
        }
        $screens = $section['screens'];
        if (!is_array($screens) || array_values($screens) !== $screens) {
            throw self::invalid('screens', 'Supply a list containing plugins and/or plugins-network.');
        }
        foreach ($screens as $screen) {
            if (!is_string($screen) || !isset(self::CAPABILITIES[$screen])) {
                throw self::invalid('screens', 'Use plugins or plugins-network.');
            }
        }
        $section += ['deferAttempt' => false];
        if (!is_bool($section['deferAttempt'])) {
            throw self::invalid('deferAttempt', 'Supply a boolean.');
        }
        return new self($section);
    }

    /** Return the configured WordPress AJAX action. */
    public function ajaxAction(): string
    {
        return $this->section['ajaxAction'];
    }

    /** Bind the AJAX nonce to this action and the screen capability it represents. */
    public function nonceAction(string $screen): string
    {
        return $this->ajaxAction() . '_nonce_' . $screen;
    }

    /** Return the owning capability only for one of this survey's enabled screens. */
    public function capability(string $screen): ?string
    {
        return in_array($screen, $this->section['screens'], true) ? self::CAPABILITIES[$screen] : null;
    }

    /** Return whether a successful request should defer the first delivery attempt. */
    public function deferAttempt(): bool
    {
        return $this->section['deferAttempt'];
    }

    /**
     * Read plugin copy when rendering or localizing the dialog.
     *
     * @return array<string, string>
     * @throws ConfigError If a key is missing or has no translated text.
     */
    public function strings(): array
    {
        $strings = $this->read('strings');
        foreach (self::STRING_KEYS as $key) {
            if (!array_key_exists($key, $strings)) {
                throw self::missing(\esc_html('strings.' . $key));
            }
            if (!is_string($strings[$key]) || trim($strings[$key]) === '') {
                throw self::invalid(\esc_html('strings.' . $key), 'Supply a non-empty translated string.');
            }
        }
        return array_intersect_key($strings, array_fill_keys(self::STRING_KEYS, true));
    }

    /**
     * Read the allowed reasons as ids with translated labels and optional follow-ups.
     *
     * @return array<string, array{label: string, subReasonPrompt: string, subReasons: array<string, string>, betterPlugin: bool}>
     */
    public function reasons(): array
    {
        $reasons = $this->read('reasons');
        if ($reasons === []) {
            throw self::invalid('reasons', 'Supply at least one reason.');
        }
        foreach ($reasons as $id => $reason) {
            $key = 'reasons.' . $id;
            $reason = is_string($reason) ? ['label' => $reason] : $reason;
            if (!self::id((string) $id) || !is_array($reason) || !is_string($reason['label'] ?? null)) {
                throw self::invalid(\esc_html($key), 'Supply a reason id and translated label.');
            }
            $reason += ['subReasonPrompt' => '', 'subReasons' => [], 'betterPlugin' => false];
            if (!is_string($reason['subReasonPrompt']) || !is_array($reason['subReasons']) || !is_bool($reason['betterPlugin'])) {
                throw self::invalid(\esc_html($key), 'Supply a prompt, a map of sub-reason labels and/or a boolean betterPlugin flag.');
            }
            foreach ($reason['subReasons'] as $subId => $label) {
                if (!self::id((string) $subId) || !is_string($label)) {
                    throw self::invalid(\esc_html($key . '.subReasons'), 'Supply a map of sub-reason ids to translated labels.');
                }
            }
            $reasons[$id] = $reason;
        }
        return $reasons;
    }

    /**
     * Read plugin-owned control definitions with any translated labels and help.
     *
     * @return array<string, array{type: string, label: string, help: string, default: bool|string}>
     */
    public function extraFields(): array
    {
        $fields = $this->read('extraFields');
        foreach ($fields as $id => $field) {
            $type = is_array($field) ? ($field['type'] ?? null) : null;
            if (!self::id((string) $id) || !in_array($type, ['checkbox', 'text'], true) || !is_string($field['label'] ?? null)) {
                throw self::invalid(\esc_html('extraFields.' . $id), 'Supply an id, checkbox or text type, and a translated label.');
            }
            $field += ['help' => '', 'default' => $type === 'checkbox' ? false : ''];
            if (!is_string($field['help']) || ($type === 'checkbox' ? !is_bool($field['default']) : !is_string($field['default']))) {
                throw self::invalid(\esc_html('extraFields.' . $id), 'Supply translated help and a default matching the control type.');
            }
            $fields[$id] = $field;
        }
        return $fields;
    }

    /** @throws ConfigError Preserve the failing callback without exposing its output. */
    private function read(string $key): array
    {
        try {
            $value = ($this->section[$key])();
        } catch (Throwable $cause) {
            // Built before the throw because WPCS cannot escape a Throwable argument; its text is escaped (docs/exception-escaping.md).
            $failure = new ConfigError('CONFIG_CALLBACK_FAILED', \esc_html('survey.' . $key), 'The survey callback failed.', 'Check the plugin callback.', $cause);
            throw $failure;
        }
        if (!is_array($value)) {
            throw self::invalid(\esc_html($key), 'Return an array from the callable.');
        }
        return $value;
    }

    private static function id(string $id): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]+\z/', $id) === 1;
    }

    private static function missing(string $key): ConfigError
    {
        return new ConfigError('CONFIG_MISSING_KEY', 'survey.' . $key, 'The survey key is required.', 'Supply the missing key.');
    }

    private static function invalid(string $key, string $hint): ConfigError
    {
        return new ConfigError('CONFIG_INVALID_VALUE', 'survey.' . $key, 'The survey configuration value is invalid.', $hint);
    }
}
