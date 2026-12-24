<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Prints the markup of the plugin's own admin screens: the page frame, the option cards, the tables, the forms,
 * the modals and the notices, all of which are built from the HTML templates in includes/html/.
 *
 * Each template is filled with values that were already escaped for the place they land in, so the filled
 * string is trusted markup of ours. It is still printed through wp_kses with the tags and attributes those
 * templates use, so a template that ever carried something else (a script, an iframe, an attribute that is
 * not listed) loses it instead of printing it.
 *
 * Three things the templates therefore do not carry, because wp_kses would change them:
 *   - script and style elements: a raw ampersand or angle bracket in their text is rewritten. The scripts are
 *     enqueued files (includes/js/) and the rules are in the admin stylesheet (includes/html/404solutionStyles.css).
 *   - style attributes whose declarations have a parenthesis, an equals sign or an ampersand (var(), rgba(),
 *     calc(), url()): WordPress 5.0 drops the whole declaration (measured against its kses.php). Such a value
 *     belongs in a stylesheet class.
 *   - tags or attributes outside the lists below. Add one here when a template needs it.
 *
 * Style properties are the ones the templates use, added to WordPress's own list for the duration of the call
 * so the result does not depend on which properties the running WordPress version allows.
 */
final class ABJ404_Solution_AdminOutput {
    /** CSS properties the admin templates set in a style attribute. */
    private const STYLE_PROPERTIES = array(
        'display', 'font-weight', 'width', 'max-width', 'min-width', 'height', 'color', 'font-size', 'font-style',
        'font-family', 'line-height', 'letter-spacing', 'text-transform', 'text-align', 'text-decoration',
        'white-space', 'word-break', 'vertical-align', 'padding', 'padding-left', 'padding-right', 'padding-top',
        'padding-bottom', 'margin', 'margin-top', 'margin-bottom', 'margin-left', 'margin-right', 'background',
        'background-color', 'border', 'border-top', 'border-bottom', 'border-left', 'border-right', 'border-radius',
        'border-collapse', 'clear', 'float', 'position', 'top', 'left', 'bottom', 'right', 'overflow', 'cursor',
        'opacity', 'list-style', 'list-style-type', 'gap', 'align-items', 'box-shadow', 'z-index', 'appearance',
        '-webkit-appearance', '-moz-appearance',
    );

    /** Attributes any element may carry. */
    private const COMMON_ATTRIBUTES = array(
        'class', 'id', 'style', 'title', 'role', 'hidden', 'tabindex', 'lang', 'dir', 'data-*',
        'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-hidden', 'aria-expanded', 'aria-controls',
        'aria-checked', 'aria-live', 'aria-modal', 'aria-pressed', 'aria-disabled', 'aria-haspopup',
        'aria-selected',
    );

    /** Elements with no attribute beyond the common ones. */
    private const PLAIN_ELEMENTS = array(
        'span', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'b', 'em', 'i', 'small', 'code', 'pre',
        'br', 'hr', 'ul', 'ol', 'li', 'section', 'nav', 'summary', 'legend', 'thead', 'tbody',
        'tfoot', 'caption', 'noscript', 'mark', 'g', 'template',
    );

    /** Elements with attributes of their own, besides the common ones. */
    private const ELEMENT_ATTRIBUTES = array(
        'a' => array('href', 'target', 'rel', 'download', 'onclick'),
        'div' => array('onclick'),
        'details' => array('open'),
        'fieldset' => array('disabled'),
        'label' => array('for'),
        'table' => array('border', 'cellpadding', 'cellspacing', 'width', 'height'),
        'tr' => array('bgcolor'),
        'th' => array('scope', 'colspan', 'rowspan', 'align', 'valign', 'width'),
        'td' => array('colspan', 'rowspan', 'align', 'valign', 'width'),
        'form' => array('action', 'method', 'enctype', 'name', 'onsubmit', 'novalidate'),
        'input' => array(
            'type', 'name', 'value', 'checked', 'disabled', 'readonly', 'required', 'placeholder', 'min', 'max',
            'step', 'maxlength', 'size', 'autofocus', 'autocomplete', 'form', 'onclick', 'onchange',
        ),
        'select' => array('name', 'multiple', 'disabled', 'size', 'required', 'form', 'onchange'),
        'optgroup' => array('label', 'disabled'),
        'option' => array('value', 'selected', 'disabled'),
        'textarea' => array(
            'name', 'rows', 'cols', 'placeholder', 'readonly', 'disabled', 'required', 'maxlength', 'form',
        ),
        'button' => array('type', 'name', 'value', 'disabled', 'form', 'onclick'),
        'img' => array('src', 'alt', 'width', 'height'),
        'canvas' => array('width', 'height'),
        'svg' => array(
            'xmlns', 'viewbox', 'width', 'height', 'fill', 'stroke', 'stroke-width', 'stroke-linecap',
            'stroke-linejoin', 'focusable',
        ),
        'path' => array('d', 'fill', 'fill-rule', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin'),
        'circle' => array('cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width'),
        'rect' => array('x', 'y', 'width', 'height', 'rx', 'fill', 'stroke', 'stroke-width'),
    );

    /**
     * Print a filled-in admin template.
     *
     * @param string $filled The template with its placeholders replaced by escaped values.
     * @return void
     */
    public static function emit(string $filled): void {
        ABJ404_Solution_GuardedHooks::addFilter('safe_style_css', array(self::class, 'withTemplateStyleProperties'));
        try {
            echo wp_kses($filled, self::allowedHtml());
        } finally {
            remove_filter('safe_style_css', array(self::class, 'withTemplateStyleProperties'));
        }
    }

    /**
     * Add the style properties the admin templates use to WordPress's list.
     *
     * @param mixed $allowed The properties WordPress allows.
     * @return array<int, string>
     */
    public static function withTemplateStyleProperties($allowed): array {
        $known = is_array($allowed) ? array_values(array_filter($allowed, 'is_string')) : array();
        return array_values(array_unique(array_merge($known, self::STYLE_PROPERTIES)));
    }

    /**
     * The tags and attributes the admin templates may print, in the shape wp_kses takes.
     *
     * @return array<string, array<string, bool>>
     */
    public static function allowedHtml(): array {
        $common = array_fill_keys(self::COMMON_ATTRIBUTES, true);
        $allowed = array();
        foreach (self::PLAIN_ELEMENTS as $tag) {
            $allowed[$tag] = $common;
        }
        foreach (self::ELEMENT_ATTRIBUTES as $tag => $attributes) {
            $allowed[$tag] = $common + array_fill_keys($attributes, true);
        }
        return $allowed;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AdminOutput::class);
}
