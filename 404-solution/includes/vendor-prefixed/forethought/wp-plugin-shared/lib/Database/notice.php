<?php
/** Render one database notice, escaping the finished text where it is echoed. */
if (!isset($text)) {
    return;
}
?>
<div class="notice notice-warning"><p><?php echo \esc_html($text); ?></p></div>
