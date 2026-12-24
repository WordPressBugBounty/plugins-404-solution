<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The request reader of the releases through 4.4.2, kept only for requests that were already running when the plugin
 * was updated. Current code never calls it: the shared request reader (RequestInput) owns every request read.
 *
 * A request that booted on 4.4.2 keeps that release's classes in memory while the files on disk become the next
 * release's. The 4.4.2 admin_init handler reads the action through this class before any nonce exists, and the 4.4.2
 * admin actions and settings screens read their fields through it, so a request that straddled the update ended on
 * `Class "ABJ404_Solution_RequestInputNormalizer" not found` (KD-565, measured with a scripted straddle). This file
 * answers those calls the way the 4.4.2 class did: the same unslash-then-sanitize order, the same query-string-then-post
 * fallback, the same bulk-action fallback. It reads requests only through RequestInput, so no superglobal is read here,
 * and a released caller passes any array it wants read (readText(), readTextarea()) itself.
 *
 * Not restored: decodeBoundedJsonArray(). decodeBoundedJsonRequestValue() is declared but reads nothing and only reports
 * "unavailable". Their only released caller is the 4.4.2 AJAX canary step runner, and a request that holds that runner
 * holds the released reader too (the handler loads the reader at its first line and the runner at the dispatch), so the
 * released reader answers and nothing reaches this class. A request that booted before the swap and loads the runner
 * after it holds the released reader and the current runner, which turns the released step request away
 * (AjaxCanaryStepRunner::dispatchStep()). The one declaration is there because the landing check compares files, not the
 * order of statements inside the released handler, and it takes no exception list.
 *
 * Delete this file, its classmap entry and PluginUpdateReleasedRequestReaderTest together with the other 4.4.2 update
 * support, when 4.4.2 is no longer a version a site can update from.
 */
class ABJ404_Solution_RequestInputNormalizer {

    /** The nonce actions of the two released handlers that call the redirect form resolver (add and edit redirect). */
    const REDIRECT_FORM_NONCE_ACTIONS = array('abj404addRedirect', 'abj404editRedirect');

    /**
     * Unslash request data.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function safeWpUnslash($value) {
        return wp_unslash($value);
    }

    /**
     * Normalize request input to a scalar string; an array or object reads as the empty string.
     *
     * @param mixed $value
     * @return string
     */
    public static function normalizeScalar($value): string {
        $value = wp_unslash($value);
        return is_scalar($value) ? (string)$value : '';
    }

    /**
     * One single-line field of a request array a released caller passes in, unslashed and then sanitized.
     *
     * @param array<string|int, mixed> $source One of the request superglobals, as the released caller passes it.
     * @param array{name: string, default?: string} $options Named read options.
     * @return string The sanitized value, or the default when the field is absent or not a scalar.
     */
    public static function readText(array $source, array $options): string {
        $default = $options['default'] ?? '';
        $value = self::scalarField($source, $options['name']);
        if ($value === null) {
            return $default;
        }
        $clean = sanitize_text_field($value);
        return is_string($clean) ? $clean : $default;
    }

    /**
     * One multi-line field of a request array a released caller passes in, unslashed and then sanitized.
     *
     * @param array<string|int, mixed> $source One of the request superglobals, as the released caller passes it.
     * @param array{name: string, default?: string} $options Named read options.
     * @return string The sanitized value with its newlines, or the default when the field is absent or not a scalar.
     */
    public static function readTextarea(array $source, array $options): string {
        $default = $options['default'] ?? '';
        $value = self::scalarField($source, $options['name']);
        if ($value === null) {
            return $default;
        }
        $clean = sanitize_textarea_field($value);
        return is_string($clean) ? $clean : $default;
    }

    /**
     * Normalize and sanitize feedback issue selections from request data.
     *
     * @param mixed $issuesRaw
     * @return array<int, string>
     */
    public static function sanitizeFeedbackIssues($issuesRaw): array {
        $issuesRaw = wp_unslash($issuesRaw);
        if (!is_array($issuesRaw)) {
            $issuesRaw = array($issuesRaw);
        }

        $issues = array();
        foreach ($issuesRaw as $issue) {
            if (!is_scalar($issue)) {
                continue;
            }
            $clean = sanitize_text_field((string)$issue);
            if ($clean !== '') {
                $issues[] = $clean;
            }
        }
        return $issues;
    }

    /**
     * One request parameter, unslashed and sanitized: the query string, else the form post.
     *
     * `action` falls back to `abj404action`, and an empty or placeholder `abj404action` falls back to the bottom bulk
     * select `abj404action2`, as the 4.4.2 class did. An array value reads as absent.
     *
     * @param string $name The key to retrieve the value for.
     * @param string|null $defaultValue The value to return if the value is not set.
     * @return string The sanitized value.
     */
    public static function getPostOrGetSanitize($name, $defaultValue = null) {
        $name = (string)$name;
        $value = self::displayParameter($name);
        if ($value === null && $name === 'action') {
            $value = self::displayParameter('abj404action');
        }
        if ($name === 'abj404action' && ($value === null || $value === '' || $value === '-1')) {
            $bottom = self::displayParameter('abj404action2');
            if ($bottom !== null && $bottom !== '' && $bottom !== '-1') {
                $value = $bottom;
            }
        }
        return $value ?? (is_string($defaultValue) ? $defaultValue : '');
    }

    /**
     * One request parameter as a URL string: the query string, else the form post, unslashed, never altered beyond
     * the sanitizer's normalization. The only released caller, the redirect form resolver, reads the external
     * destination of a form its handler has already proven with the add or edit redirect nonce, and keeps only a
     * string answer. The form post is readable here only under that same proof, so a request without it reads as
     * absent; a released caller never reaches that case, because its handler refused the request first.
     *
     * @param string $name The key to retrieve the value for.
     * @param string|null $defaultValue The value to return if the value is not set.
     * @param array<string, bool> $options Passed to Sanitizer::normalizeUrlString(). Supported keys: decode (bool, default true).
     * @return string|null The normalized URL value, or the default when the field is absent or not a string.
     */
    public static function getPostOrGetSanitizeUrl($name, $defaultValue = null, array $options = array()) {
        $raw = self::literalParameter((string)$name);
        if ($raw === null) {
            return $defaultValue;
        }
        return ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($raw, $options);
    }

    /**
     * The value of a field of a request array, unslashed, or null when the field is absent or not a scalar.
     *
     * @param array<string|int, mixed> $source
     * @param string $name
     * @return string|null
     */
    private static function scalarField(array $source, string $name): ?string {
        if (!array_key_exists($name, $source) || !is_scalar($source[$name])) {
            return null;
        }
        return self::normalizeScalar($source[$name]);
    }

    /**
     * One display parameter as the plugin's screens read it: one sanitized line from the query string, else the form
     * post. The shared runtime is resolved first because a request that booted on 4.4.2 has not loaded it.
     *
     * @param string $name
     * @return string|null
     */
    private static function displayParameter(string $name): ?string {
        if (ABJ404_Solution_SharedRuntime::get() === null) {
            return null;
        }
        return RequestInput::query()->line($name) ?? RequestInput::observe($name);
    }

    /**
     * One request parameter exactly as sent apart from unslashing and control characters: the query string, else the
     * form post of a request carrying a valid redirect form nonce. See displayParameter() for the runtime.
     *
     * @param string $name
     * @return string|null
     */
    private static function literalParameter(string $name): ?string {
        if (ABJ404_Solution_SharedRuntime::get() === null) {
            return null;
        }
        return RequestInput::query()->literal($name) ?? self::redirectFormField($name);
    }

    /**
     * One form field of the add or edit redirect form, read only when the request proves itself with the nonce those
     * two released handlers verified before they called the resolver.
     *
     * @param string $name
     * @return string|null The field as sent, or null when the field is absent or the nonce does not verify.
     */
    private static function redirectFormField(string $name): ?string {
        $nonce = RequestInput::request()->line('_wpnonce') ?? '';
        if ($nonce === '' || !function_exists('wp_verify_nonce')) {
            return null;
        }
        foreach (self::REDIRECT_FORM_NONCE_ACTIONS as $action) {
            if (wp_verify_nonce($nonce, $action)) {
                return RequestInput::post()->literal($name);
            }
        }
        return null;
    }

    /**
     * The canary runner's bounded read. See the class comment: no known path reaches it, so it reads nothing.
     *
     * @param array{name: string, max_bytes: int, unavailable_label: string} $options
     * @return array{status: string, unavailable: array{code: string, message: string, payloadBytes: int, maxBytes: int}}
     */
    public static function decodeBoundedJsonRequestValue(array $options): array {
        return array('status' => 'unavailable', 'unavailable' => array(
            'code' => 'plugin_updated',
            'message' => $options['unavailable_label'] . ' (the plugin was updated during this request).',
            'payloadBytes' => 0,
            'maxBytes' => $options['max_bytes'],
        ));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RequestInputNormalizer::class);
}
