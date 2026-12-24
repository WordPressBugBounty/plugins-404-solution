<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Fills a template with values: the one place the plugin's `{token}` passes run, and the one place their
 * order is decided.
 *
 * A template carries three kinds of token: values the caller supplies (`{name}`), the plugin's known
 * constants (`{ABJ404_VERSION}`), and translatable text (`{Some msgid}`). Constants and translations are
 * expanded over the TEMPLATE; the caller's values go in LAST and in one pass, so no value is ever
 * rescanned for tokens. Everything here is a pure function of its arguments (plus the plugin's constants and
 * the WordPress translation catalog), so it holds no state and takes no collaborator: the one thing it must
 * report, a failed translation pass, goes out through a callable the caller supplies.
 *
 * ABJ404_Solution_Functions keeps its released public methods (str_replace(), replaceKnownConstants(),
 * renderTemplate()) as the facade every caller already uses and forwards the work here.
 *
 * @see ABJ404_Solution_Functions
 */
final class ABJ404_Solution_TemplateRenderer {

    /**
     * str_replace() for an array of needles, with ONE difference from the native function: the substitution is
     * a single pass over the haystack ({@see strtr()}), where native str_replace() runs the needles one after
     * another and so searches the text an earlier needle inserted for every later needle.
     *
     * WHY THE SINGLE PASS IS THE CONTRACT. Every array-needle call here fills a template or a SQL text
     * from a list of placeholders, and the values come from visitors, the database or the site owner. A
     * visitor who requested `/x{referrer_cell}` had that token inside the URL cell replaced by the
     * referrer cell's raw markup, which broke out of the escaped `title="..."` attribute on the admin
     * Logs screen (KD-596). esc_attr() does not touch braces, so escaping the value cannot prevent it;
     * only never rescanning inserted text can. A value is therefore inserted verbatim, whatever it
     * contains. To fill a slot with markup that carries its own placeholders, render that markup with
     * its own call first and pass the finished string in.
     *
     * Where needles overlap, the longest one wins at a position (strtr), where native str_replace()
     * would let the earlier needle in the list win. A string replacement is used for every needle, a
     * replacement array is matched to the needles by position and a missing entry is the empty string
     * (all as native). An empty needle matches nothing.
     *
     * @param array<int|string, mixed> $needles
     * @param string|array<int|string, mixed> $replacement
     * @param string $haystack
     * @return string
     */
    public static function substituteInOnePass(array $needles, $replacement, string $haystack): string {
        $replacements = is_array($replacement) ? array_values($replacement) : null;
        $map = array();
        $position = 0;
        foreach ($needles as $needle) {
            $value = $replacements === null ? $replacement : ($replacements[$position] ?? '');
            $position++;
            // strtr() with an empty key returns false on PHP 7.4 and ignores it on 8.x; native
            // str_replace() ignores an empty needle too.
            if (!is_scalar($needle) || (string)$needle === '' || isset($map[(string)$needle])) {
                continue;
            }
            $map[(string)$needle] = self::slotText($value);
        }
        return $map === array() ? $haystack : strtr($haystack, $map);
    }

    /**
     * Expand the plugin's known constants (`{ABJ404_STATUS_AUTO}`, `{PLUGIN_NAME}`,
     * `{ABJ404_VERSION}`, ...) in a TEMPLATE. Never translates anything, which makes it
     * the token pass that is safe to run over SQL text.
     *
     * ORDER MATTERS: call this on the template BEFORE any user-controlled value is bound
     * into it. The pass cannot tell template text from data, so a value that reaches it
     * containing `{ABJ404_VERSION}` is rewritten too. For SQL, expand tokens and table
     * names first and bind data last (`$wpdb->prepare`, or the `query_params` option of
     * `queryAndGetResults()`, which binds after table expansion). For HTML use
     * {@see render()}, which does both steps in the safe order.
     *
     * @param string $text The template. Not data.
     * @return string The template with every known constant token replaced.
     */
    public static function expandKnownConstants(string $text): string {
        global $wpdb;

        // known strings that do not exist in the translation file.
        $knownReplacements = array(
            '{ABJ404_STATUS_AUTO}' => ABJ404_STATUS_AUTO,
            '{ABJ404_STATUS_MANUAL}' => ABJ404_STATUS_MANUAL,
            '{ABJ404_STATUS_CAPTURED}' => ABJ404_STATUS_CAPTURED,
            '{ABJ404_STATUS_IGNORED}' => ABJ404_STATUS_IGNORED,
            '{ABJ404_STATUS_LATER}' => ABJ404_STATUS_LATER,
            '{ABJ404_STATUS_REGEX}' => ABJ404_STATUS_REGEX,
            '{ABJ404_TYPE_404_DISPLAYED}' => ABJ404_TYPE_404_DISPLAYED,
            '{ABJ404_TYPE_POST}' => ABJ404_TYPE_POST,
            '{ABJ404_TYPE_CAT}' => ABJ404_TYPE_CAT,
            '{ABJ404_TYPE_TAG}' => ABJ404_TYPE_TAG,
            '{ABJ404_TYPE_EXTERNAL}' => ABJ404_TYPE_EXTERNAL,
            '{ABJ404_TYPE_HOME}' => ABJ404_TYPE_HOME,
            '{ABJ404_HOME_URL}' => ABJ404_HOME_URL,
            '{PLUGIN_NAME}' => defined('ABJ404_PLUGIN_NAME') ? ABJ404_PLUGIN_NAME : PLUGIN_NAME,
            '{ABJ404_VERSION}' => ABJ404_VERSION,
            '{PHP_VERSION}' => phpversion(),
            '{WP_VERSION}' => get_bloginfo('version'),
            '{MYSQL_VERSION}' => $wpdb->db_version(),
            '{ABJ404_MAX_AJAX_DROPDOWN_SIZE}' => ABJ404_MAX_AJAX_DROPDOWN_SIZE,
            '{WP_MEMORY_LIMIT}' => WP_MEMORY_LIMIT,
            '{MBSTRING}' => extension_loaded('mbstring') ? 'true' : 'false',
            );

        // replace known strings that do not exist in the translation file.
        return self::substituteInOnePass(array_keys($knownReplacements), array_values($knownReplacements), $text);
    }

    /**
     * Render an HTML template: expand constants, translate every `{msgid}` token, and
     * substitute the caller's values, in that order and in a single pass over the values.
     *
     * WHY THE ORDER IS THE CONTRACT. Constants and translations are expanded over the
     * TEMPLATE, and `$vars` are inserted LAST with one `strtr()`. The previous shape
     * (`str_replace(keys, values, $template)` and then a `{msgid}` pass over the finished
     * string) ran the translation pass over user data. A visitor who requested
     * `/a{Remove Later Status} onmouseover=alert(1) x` had that token replaced by the
     * site's UNESCAPED translation inside the `title="..."` attribute of the admin table
     * (a ru_RU msgstr holds a bare `"`), which breaks out of the attribute. Because
     * `strtr()` never rescans text it has already substituted, a value that itself
     * contains another var key, a constant token or a `{msgid}` is inserted verbatim.
     *
     * Translations are NOT escaped here: some msgids intentionally carry markup
     * (`{<a>View</a> the debug file.}`, `<B>`, `&lt;ol&gt;`). The fix is ordering, not
     * blanket escaping. Escape each VALUE for its context (`esc_html`, `esc_attr`) before
     * putting it in `$vars`.
     *
     * A token whose text is exactly a key of `$vars` is a value slot: it is never handed
     * to `translate()`, so a var key that happens to look like a msgid
     * (`{<a>View</a> the debug file.}`) is filled with its value, not its translation.
     * An untranslated `{x}` token renders as `x` (braces stripped), as it always did.
     *
     * A value that is a fragment of markup carrying its own `{msgid}` tokens (a button,
     * a status label) must be rendered by its own render() call first and passed
     * in as the finished string; this method never translates values.
     *
     * @param string               $template Template text. Never data.
     * @param array<string, mixed> $vars     Map of slot token (usually `'{name}'`) to value.
     *                                       Values are cast to string; empty keys are ignored.
     * @param callable             $warn     Called with one message string when the translation pass
     *                                       fails; the template is then rendered untranslated.
     * @return string The rendered markup.
     */
    public static function render(string $template, array $vars, callable $warn): string {
        $stringVars = array();
        foreach ($vars as $slot => $value) {
            $slot = (string)$slot;
            // strtr() with an empty key returns false on PHP 7.4 and ignores it on 8.x.
            if ($slot === '') {
                continue;
            }
            $stringVars[$slot] = self::slotText($value);
        }

        $text = self::expandKnownConstants($template);

        $translated = preg_replace_callback('/\{(.+?)\}/', static function (array $match) use ($stringVars): string {
            if (isset($stringVars[$match[0]])) {
                return $match[0];
            }
            // External HTML template placeholders are extracted and checked by
            // HtmlTemplateTranslationCoverageTest because they do not live in PHP call sites.
            // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.NonSingularStringLiteralText -- Resolve catalog keys from the HTML templates through the low-level WordPress translation API.
            return function_exists('translate') ? (string)translate($match[1], '404-solution') : $match[1];
        }, $text);
        if ($translated === null) {
            // PCRE failure (backtrack or JIT stack limit on a huge template). Render the
            // untranslated template rather than an empty page.
            $warn('renderTemplate: the translation pass failed (preg_last_error() = '
                . preg_last_error() . '); rendering the template untranslated.');
            $translated = $text;
        }

        return $stringVars === array() ? $translated : strtr($translated, $stringVars);
    }

    /**
     * A slot's value as text: scalars and null are cast, an object with __toString() is
     * converted, anything else (an array, an object without __toString()) is the empty string.
     *
     * @param mixed $value
     * @return string
     */
    private static function slotText($value): string {
        $stringable = is_scalar($value) || $value === null || (is_object($value) && method_exists($value, '__toString'));
        return $stringable ? (string)$value : '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_TemplateRenderer::class);
}
