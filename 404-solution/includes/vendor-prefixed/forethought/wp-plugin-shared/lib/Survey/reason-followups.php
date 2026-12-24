<?php
/** The follow-up panels of the reasons that have sub-reasons or ask for a better plugin, hidden until their reason is chosen. */

declare(strict_types=1);

return static function (array $strings, array $reasons): void {
?>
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
                <label class="wp-shared-survey-field">
                    <span><?php echo \esc_html($strings['betterPluginLabel']); ?></span>
                    <input type="text" name="better_plugin" maxlength="200"
                        placeholder="<?php echo \esc_attr($strings['betterPluginPlaceholder']); ?>">
                </label>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
<?php
};
