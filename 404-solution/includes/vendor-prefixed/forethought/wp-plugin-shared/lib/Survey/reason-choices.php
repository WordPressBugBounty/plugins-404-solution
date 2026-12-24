<?php
/** The deactivation form's reasons, one radio choice each, returned as a function so its variables stay local. */

declare(strict_types=1);

return static function (array $strings, array $reasons): void {
?>
    <fieldset class="wp-shared-survey-reasons">
        <legend><?php echo \esc_html($strings['reasonLabel']); ?></legend>
        <div>
            <?php foreach ($reasons as $id => $reason) : ?>
                <label>
                    <input type="radio" name="reason" value="<?php echo \esc_attr((string) $id); ?>">
                    <span><?php echo \esc_html($reason['label']); ?></span>
                </label>
            <?php endforeach; ?>
        </div>
    </fieldset>
<?php
};
