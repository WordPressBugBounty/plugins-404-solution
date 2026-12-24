<?php
/** The fields the plugin adds to the deactivation form, with the help text under each. */

declare(strict_types=1);

return static function (string $rootId, array $extras): void {
?>
    <?php foreach ($extras as $id => $field) : ?>
        <?php
        $helpId = $rootId . '-extra-' . $id;
        $hasHelp = $field['help'] !== '' || $field['helpItems'] !== [];
        ?>
        <div class="wp-shared-survey-extra">
            <?php if ($field['type'] === 'checkbox') : ?>
                <label class="wp-shared-survey-check">
                    <input type="checkbox" data-survey-extra name="extras[<?php echo \esc_attr((string) $id); ?>]"
                        <?php if ($field['default']) : ?>checked<?php endif; ?>
                        <?php if ($field['saveOnlyWhenChecked']) : ?>data-survey-check-only<?php endif; ?>
                        <?php if ($hasHelp) : ?>aria-describedby="<?php echo \esc_attr($helpId); ?>"<?php endif; ?>>
                    <span><?php echo \esc_html($field['label']); ?></span>
                </label>
            <?php else : ?>
                <label class="wp-shared-survey-field">
                    <span><?php echo \esc_html($field['label']); ?></span>
                    <input type="text" data-survey-extra name="extras[<?php echo \esc_attr((string) $id); ?>]" maxlength="200"
                        value="<?php echo \esc_attr($field['default']); ?>"
                        <?php if ($hasHelp) : ?>aria-describedby="<?php echo \esc_attr($helpId); ?>"<?php endif; ?>>
                </label>
            <?php endif; ?>
            <?php if ($hasHelp) : ?>
                <div id="<?php echo \esc_attr($helpId); ?>">
                    <?php if ($field['help'] !== '') : ?>
                        <p class="description"><?php echo \esc_html($field['help']); ?></p>
                    <?php endif; ?>
                    <?php if ($field['helpItems'] !== []) : ?>
                        <ul>
                            <?php foreach ($field['helpItems'] as $item) : ?>
                                <li><?php echo \wp_kses($item, ['a' => ['href' => true]], ['https', 'http']); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
<?php
};
