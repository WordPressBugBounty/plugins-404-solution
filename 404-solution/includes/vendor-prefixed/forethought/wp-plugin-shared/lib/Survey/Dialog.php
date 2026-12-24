<?php
/** WordPress registration and presentation boundary for the survey. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Survey;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\ConfigError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\DeclaredName;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Job;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\RuntimeConfig;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Survey;

/** Install one dialog for the owning plugin. */
final class Dialog implements Survey, Job
{
    private SurveySection $section;
    private RuntimeConfig $config;
    private Submission $submission;
    private string $rootId;
    private string $handle;
    private string $localizedObject;

    /** Build the job without registering hooks or running configuration callbacks. */
    public function __construct(SurveySection $section, RuntimeConfig $config, Submission $submission)
    {
        $this->section = $section;
        $this->config = $config;
        $this->submission = $submission;
        $this->rootId = $config->slug() . '-survey';
        $this->handle = $section->scriptHandle();
        $this->localizedObject = 'wp_' . str_replace('-', '_', $config->slug()) . '_survey';
    }

    /** Register the survey UI and the authenticated WordPress AJAX action. */
    public function register(): void
    {
        \add_action('admin_enqueue_scripts', fn (string $page) => $this->enqueue($page));
        \add_action('admin_footer', fn () => $this->render(), 10, 0);
        DeclaredName::subscribe($this->section->callback('subscribeSubmit'), ['wp_ajax_' . $this->section->ajaxAction()],
            fn () => $this->submission->handle(), 'survey.subscribeSubmit');
    }

    private function enqueue(string $page): void
    {
        if ($page !== 'plugins.php' || $this->permittedScreen() === null) {
            return;
        }
        try {
            $strings = $this->section->strings();
        } catch (ConfigError $error) {
            Diagnostic::write($error);
            return;
        }
        \add_filter('script_loader_tag', fn (string $tag, string $handle): string => $this->tagRoot($tag, $handle), 10, 2);
        $this->section->callback('enqueueScript')(\plugins_url('assets/survey.js', __FILE__), ['jquery', 'jquery-ui-dialog'], $this->config->version());
        $this->section->callback('enqueueStyle')(\plugins_url('assets/survey.css', __FILE__), ['wp-jquery-ui-dialog'], $this->config->version());
        if (!\wp_localize_script($this->handle, $this->localizedObject, ['strings' => $strings])) {
            Diagnostic::write(new PackageError('DECLARED_NAME_NOT_WRITTEN', 'survey.enqueueScript', 'The survey script is not registered.',
                'Enqueue the script under survey.scriptHandle.'));
        }
    }

    private function tagRoot(string $tag, string $handle): string
    {
        if ($handle !== $this->handle) {
            return $tag;
        }
        // WordPress can include inline blocks in the filter value. Mark the external tag only.
        return preg_replace('/<script(?=\s[^>]*\bsrc=)/', '<script data-survey-root="' . \esc_attr($this->rootId) . '"', $tag, 1) ?? $tag;
    }

    private function render(): void
    {
        $screen = $this->permittedScreen();
        if ($screen === null) {
            return;
        }
        try {
            $strings = $this->section->strings();
            $reasons = $this->section->reasons();
            $extras = $this->section->extraFields();
        } catch (ConfigError $error) {
            Diagnostic::write($error);
            return;
        }
        $form = require __DIR__ . '/markup.php';
        $form($this->rootId, self::pluginFolder(), $this->localizedObject, $this->section->ajaxAction(),
            \wp_create_nonce($this->section->nonceAction($screen)), $screen, $strings, $reasons, $extras);
    }

    /**
     * The folder of the plugin that bundles this copy, the first segment of its Plugins row's data-plugin.
     * WordPress sets data-plugin on every row, while a row's data-slug comes from WordPress.org update data
     * when present and from the plugin Name otherwise, so only the folder identifies the row on every site.
     * Empty when this copy is not inside a plugin folder, which binds no row.
     */
    private static function pluginFolder(): string
    {
        $parts = explode('/', \plugin_basename(__FILE__), 2);
        return count($parts) === 2 ? $parts[0] : '';
    }

        private function permittedScreen(): ?string
    {
        $screen = \get_current_screen();
        $id = $screen->id ?? '';
        $capability = is_string($id) ? $this->section->capability($id) : null;
        return $capability !== null && \current_user_can($capability) ? $id : null;
    }
}
