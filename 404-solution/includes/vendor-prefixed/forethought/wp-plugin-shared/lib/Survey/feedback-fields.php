<?php
/** Optional details, reply address and diagnostic consent sent only with feedback. */

declare(strict_types=1);

return static function (string $rootId, array $strings): void {
    $replyEmailPlaceholder = $strings['replyEmailPlaceholder'] === $strings['replyEmailHelp']
        ? ''
        : $strings['replyEmailPlaceholder'];
    ?>
    <label class="wp-shared-survey-field">
        <span><?php echo \esc_html($strings['detailsLabel']); ?>
            <?php if ($strings['optionalLabel'] !== '') : ?>
                <small><?php echo \esc_html($strings['optionalLabel']); ?></small>
            <?php endif; ?>
        </span>
        <textarea name="details" rows="3" maxlength="5000" placeholder="<?php echo \esc_attr($strings['detailsPlaceholder']); ?>"></textarea>
    </label>
    <div>
        <label class="wp-shared-survey-field">
            <span><?php echo \esc_html($strings['replyEmailLabel']); ?>
                <?php if ($strings['optionalLabel'] !== '') : ?>
                    <small><?php echo \esc_html($strings['optionalLabel']); ?></small>
                <?php endif; ?>
            </span>
            <input type="email" name="reply_email" maxlength="254" placeholder="<?php echo \esc_attr($replyEmailPlaceholder); ?>"
                <?php if ($strings['replyEmailHelp'] !== '') : ?>
                    aria-describedby="<?php echo \esc_attr($rootId . '-email-help'); ?>"
                <?php endif; ?>>
        </label>
        <?php if ($strings['replyEmailHelp'] !== '') : ?>
            <p class="description" id="<?php echo \esc_attr($rootId . '-email-help'); ?>"><?php echo \esc_html($strings['replyEmailHelp']); ?></p>
        <?php endif; ?>
    </div>
    <div class="wp-shared-survey-diagnostics">
        <label class="wp-shared-survey-check">
            <input type="checkbox" name="include_technical_details" aria-describedby="<?php echo \esc_attr($rootId . '-technical-help'); ?>">
            <span><?php echo \esc_html($strings['includeTechnicalDetails']); ?></span>
        </label>
        <p class="description" id="<?php echo \esc_attr($rootId . '-technical-help'); ?>">
            <?php echo \esc_html($strings['includeTechnicalDetailsHelp']); ?>
        </p>
    </div>
    <?php
};
