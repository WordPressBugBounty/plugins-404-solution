<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Prints one of the plugin's own small standalone responses: a script, a whole page or an admin notice (the
 * 410 and 451 pages, the meta-refresh page, the redirect and cookie fallbacks, the admin fatal-error page,
 * the dashboard and review notices, the post and term editor exclusion fields, the system page notices and
 * the logged-in administrator's banner on a 404 page).
 *
 * Each template is filled with values that were already escaped for the place they land in, so the filled
 * string is trusted markup of ours. It is still printed through wp_kses with the exact tags and attributes
 * those templates use, so a template that ever carried something else would lose it instead of printing it.
 * wp_kses normalizes a raw ampersand in script text to an entity and drops a document type declaration,
 * so values placed in a script are encoded with JSON_HEX_AMP and JSON_HEX_TAG (JSON_HEX_FLAGS), and the
 * declaration is printed here. Templates carry no style attributes: wp_kses keeps only the style
 * properties a given WordPress version allows, and the supported floor differs from the newest release.
 */
final class ABJ404_Solution_TemplateOutput {
    /** wp_json_encode flags for a value placed inside a script: no raw ampersand or angle bracket. */
    public const JSON_HEX_FLAGS = JSON_HEX_AMP | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT;

    /**
     * Print a filled-in template.
     *
     * @param string $filled The template with its placeholders replaced by escaped values.
     */
    public static function emit(string $filled): void {
        if (strncmp($filled, '<!DOCTYPE html>', 15) === 0) {
            echo '<!DOCTYPE html>';
            $filled = substr($filled, 15);
        }
        echo wp_kses($filled, array(
            'script' => array('type' => true, 'language' => true),
            'style' => array('id' => true),
            'html' => array('lang' => true),
            'head' => array(),
            'meta' => array('charset' => true, 'name' => true, 'content' => true, 'http-equiv' => true),
            'title' => array(),
            'body' => array('class' => true),
            'div' => array('class' => true),
            'h1' => array(),
            'h2' => array(),
            'p' => array('class' => true),
            'strong' => array(),
            'a' => array('href' => true, 'class' => true, 'aria-label' => true, 'title' => true),
            'span' => array('class' => true),
            'ol' => array('class' => true),
            'li' => array(),
            'label' => array('for' => true),
            'input' => array('type' => true, 'name' => true, 'value' => true, 'id' => true, 'checked' => true),
            'tr' => array('class' => true),
            'th' => array('scope' => true),
            'td' => array(),
            'textarea' => array('name' => true, 'rows' => true, 'class' => true, 'placeholder' => true),
            'button' => array('type' => true, 'class' => true),
            'details' => array('open' => true),
            'summary' => array(),
            'pre' => array('class' => true),
        ));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_TemplateOutput::class);
}
