<?php
/**
 * The deactivation form, returned as a function so its variables stay local. Values are escaped at output, after init.
 * The feedback controls and plugin-owned choices are rendered in their own templates.
 */

declare(strict_types=1);

return static function (string $rootId, string $pluginFolder, string $localizedObject, string $ajaxAction, string $nonce,
    string $screen, array $strings, array $reasons, array $extras): void {
    $reasonChoices = require __DIR__ . '/reason-choices.php';
    $reasonFollowups = require __DIR__ . '/reason-followups.php';
    $feedbackFields = require __DIR__ . '/feedback-fields.php';
    $extraFields = require __DIR__ . '/extra-fields.php';
    ?>
<form id="<?php echo \esc_attr($rootId); ?>" class="wp-shared-survey" style="display:none"
    data-plugin-folder="<?php echo \esc_attr($pluginFolder); ?>" data-strings="<?php echo \esc_attr($localizedObject); ?>"
    data-action="<?php echo \esc_attr($ajaxAction); ?>" data-nonce="<?php echo \esc_attr($nonce); ?>"
    data-screen="<?php echo \esc_attr($screen); ?>">
    <p class="wp-shared-survey-prompt"><?php echo \esc_html($strings['prompt']); ?></p>
    <div data-survey-error tabindex="-1" hidden>
        <span class="dashicons dashicons-warning" aria-hidden="true"></span>
        <div>
            <p role="alert"><strong data-survey-error-title></strong> <span data-survey-error-message></span></p>
            <a data-survey-continue><?php echo \esc_html($strings['continueWithoutSaving']); ?></a>
        </div>
    </div>
<?php $reasonChoices($strings, $reasons); ?>
    <div class="wp-shared-survey-feedback">
<?php $reasonFollowups($strings, $reasons); ?>
<?php $feedbackFields($rootId, $strings); ?>
    </div>
<?php $extraFields($rootId, $extras); ?>
    <p class="screen-reader-text" data-survey-status role="status"></p>
</form>
<?php
};
