<?php
/** The deactivation form. Dialog supplies escaped-at-output values after init. */

declare(strict_types=1);
?>
<form id="<?php echo \esc_attr($rootId); ?>" class="wp-shared-survey" style="display:none"
    data-plugin-folder="<?php echo \esc_attr($pluginFolder); ?>" data-strings="<?php echo \esc_attr($localizedObject); ?>"
    data-action="<?php echo \esc_attr($ajaxAction); ?>" data-nonce="<?php echo \esc_attr($nonce); ?>"
    data-screen="<?php echo \esc_attr($screen); ?>">
    <p><?php echo \esc_html($strings['prompt']); ?></p>
    <fieldset>
        <legend><?php echo \esc_html($strings['reasonLabel']); ?></legend>
        <?php foreach ($reasons as $id => $reason) : ?>
            <label>
                <input type="radio" name="reason" value="<?php echo \esc_attr((string) $id); ?>">
                <?php echo \esc_html($reason['label']); ?>
            </label>
        <?php endforeach; ?>
    </fieldset>
    <?php foreach ($reasons as $id => $reason) : ?>
        <?php if ($reason['subReasons'] === [] && !$reason['betterPlugin']) { continue; } ?>
        <div data-survey-for="<?php echo \esc_attr((string) $id); ?>" hidden>
            <?php if ($reason['subReasons'] !== []) : ?>
                <fieldset>
                    <?php if ($reason['subReasonPrompt'] !== '') : ?>
                        <legend><?php echo \esc_html($reason['subReasonPrompt']); ?></legend>
                    <?php endif; ?>
                    <?php foreach ($reason['subReasons'] as $subId => $label) : ?>
                        <label>
                            <input type="checkbox" name="sub_reasons[]" value="<?php echo \esc_attr((string) $subId); ?>">
                            <?php echo \esc_html($label); ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
            <?php endif; ?>
            <?php if ($reason['betterPlugin']) : ?>
                <label>
                    <?php echo \esc_html($strings['betterPluginLabel']); ?>
                    <input type="text" name="better_plugin" class="widefat" maxlength="200"
                        placeholder="<?php echo \esc_attr($strings['betterPluginPlaceholder']); ?>">
                </label>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    <label>
        <?php echo \esc_html($strings['detailsLabel']); ?>
        <textarea name="details" rows="3" maxlength="5000" class="widefat"
            placeholder="<?php echo \esc_attr($strings['detailsPlaceholder']); ?>"></textarea>
    </label>
    <label>
        <?php echo \esc_html($strings['replyEmailLabel']); ?>
        <input type="email" name="reply_email" maxlength="254" class="widefat"
            placeholder="<?php echo \esc_attr($strings['replyEmailPlaceholder']); ?>">
    </label>
    <label>
        <input type="checkbox" name="include_technical_details" aria-describedby="<?php echo \esc_attr($rootId . '-technical-help'); ?>">
        <?php echo \esc_html($strings['includeTechnicalDetails']); ?>
    </label>
    <p class="description" id="<?php echo \esc_attr($rootId . '-technical-help'); ?>">
        <?php echo \esc_html($strings['includeTechnicalDetailsHelp']); ?>
    </p>
    <?php foreach ($extras as $id => $field) : ?>
        <label>
            <?php if ($field['type'] === 'checkbox') : ?>
                <input type="checkbox" data-survey-extra name="extras[<?php echo \esc_attr((string) $id); ?>]"<?php if ($field['default']) : ?> checked<?php endif; ?>>
                <?php echo \esc_html($field['label']); ?>
            <?php else : ?>
                <?php echo \esc_html($field['label']); ?>
                <input type="text" data-survey-extra name="extras[<?php echo \esc_attr((string) $id); ?>]" maxlength="200"
                    class="widefat" value="<?php echo \esc_attr($field['default']); ?>">
            <?php endif; ?>
        </label>
        <?php if ($field['help'] !== '') : ?>
            <p class="description"><?php echo \esc_html($field['help']); ?></p>
        <?php endif; ?>
    <?php endforeach; ?>
    <p data-survey-status role="status"></p>
    <p data-survey-error role="alert"></p>
</form>
