<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Translates and classifies pipeline trace labels for admin display.
 */
class ABJ404_Solution_AdminTraceLabels {

    /**
     * Translations of the fixed trace labels, built on first use. Held by the
     * instance, not by a static, so a translator built after a locale switch
     * translates in the new locale.
     *
     * @var array<string, string>|null
     */
    private $map = null;

    /**
     * Translate a known pipeline-trace string for admin display.
     *
     * @param string $text English text stored in the trace.
     * @return string Translated text, or the original text for dynamic values.
     */
    public function translate(string $text): string {
        // Traces written before 4.3.0 spell the separator with an em dash; the
        // lookup and msgids use the ASCII hyphen the pipeline writes today.
        $key = str_replace(" \u{2014} ", ' - ', $text);
        $map = $this->translationMap();

        if (isset($map[$key])) {
            return $map[$key];
        }
        if (strpos($key, 'Engine: ') === 0) {
            /* translators: %s: name of the suggestion engine. */
            return sprintf(__('Engine: %s', '404-solution'), substr($key, 8));
        }
        if (preg_match('/^Redirected \((\d+)\)$/', $key, $m)) {
            /* translators: %s: HTTP redirect status code, such as 301. */
            return sprintf(__('Redirected (%s)', '404-solution'), $m[1]);
        }
        if (preg_match('/^Responded with (.+)$/', $key, $m)) {
            /* translators: %s: HTTP status code and its name, such as 410 Gone. */
            return sprintf(__('Responded with %s', '404-solution'), $m[1]);
        }
        if (preg_match('/^Showed 404 page - (.+)$/', $key, $m)) {
            /* translators: %s: why the 404 page was shown. */
            return sprintf(__('Showed 404 page - %s', '404-solution'), $m[1]);
        }

        return $text;
    }

    /** @return array<string, string> */
    private function translationMap(): array {
        if ($this->map === null) {
            $this->map = [
                'Ignore list'                       => __('Ignore list', '404-solution'),
                'Redirect lookup'                   => __('Redirect lookup', '404-solution'),
                'Redirect lookup (without comments)' => __('Redirect lookup (without comments)', '404-solution'),
                'Conditions'                        => __('Conditions', '404-solution'),
                'Conditions (without comments)'     => __('Conditions (without comments)', '404-solution'),
                'Health check'                      => __('Health check', '404-solution'),
                'Health check (without comments)'   => __('Health check (without comments)', '404-solution'),
                'Regex rules'                       => __('Regex rules', '404-solution'),
                'Suggestion engines'                => __('Suggestion engines', '404-solution'),
                'Result'                            => __('Result', '404-solution'),
                'Not ignored'                       => __('Not ignored', '404-solution'),
                'Matched - request ignored'         => __('Matched - request ignored', '404-solution'),
                'Found existing redirect'           => __('Found existing redirect', '404-solution'),
                'No matching redirect'              => __('No matching redirect', '404-solution'),
                'All conditions met'                => __('All conditions met', '404-solution'),
                'Blocked by conditions'             => __('Blocked by conditions', '404-solution'),
                'Destination unreachable - skipped' => __('Destination unreachable - skipped', '404-solution'),
                'Matched'                           => __('Matched', '404-solution'),
                'No match'                          => __('No match', '404-solution'),
                'Skipped'                           => __('Skipped', '404-solution'),
                'Excluded'                          => __('Excluded', '404-solution'),
                'Error'                             => __('Error', '404-solution'),
                'No match found'                    => __('No match found', '404-solution'),
                'Showed 404 page'                   => __('Showed 404 page', '404-solution'),
                'Redirected to external URL'        => __('Redirected to external URL', '404-solution'),
                'No redirect - showed 404 page'     => __('No redirect - showed 404 page', '404-solution'),
                'Time budget'                       => __('Time budget', '404-solution'),
                'Exhausted'                         => __('Exhausted', '404-solution'),
                'WordPress URL guess'               => __('WordPress URL guess', '404-solution'),
                'Skipped: auto_redirects off'       => __('Skipped: auto_redirects off', '404-solution'),
                'Skipped: engine profile/filter'    => __('Skipped: engine profile/filter', '404-solution'),
                'Ignored self-redirect guess'       => __('Ignored self-redirect guess', '404-solution'),
                'Matched candidate'                 => __('Matched candidate', '404-solution'),
                'Excluded destination: skipped'     => __('Excluded destination: skipped', '404-solution'),
                'Matched: redirecting'              => __('Matched: redirecting', '404-solution'),
                'Redirect blocked: continued'       => __('Redirect blocked: continued', '404-solution'),
                'WordPress canonical'               => __('WordPress canonical', '404-solution'),
                'Showed 404 page - redirect destination invalid' => __('Showed 404 page - redirect destination invalid', '404-solution'),
                'WordPress'                         => __('WordPress', '404-solution'),
                'Not a 404 - the page WordPress found is served' => __('Not a 404 - the page WordPress found is served', '404-solution'),
            ];
        }
        return $this->map;
    }

    /**
     * @param string $outcome
     * @return string CSS class for the trace outcome badge.
     */
    public function outcomeClass(string $outcome): string {
        $lower = strtolower($outcome);
        if (strpos($lower, 'blocked') !== false || strpos($lower, 'unreachable') !== false
            || strpos($lower, 'error') !== false || strpos($lower, 'ignored') !== false
            || strpos($lower, 'missing') !== false || strpos($lower, 'invalid') !== false) {
            return 'abj404-trace-outcome-fail';
        }
        if (strpos($lower, 'redirected') !== false || strpos($lower, 'responded') !== false
            || strpos($lower, 'showed 404') !== false || strpos($lower, 'no redirect') !== false) {
            return 'abj404-trace-outcome-result';
        }
        if (strpos($lower, 'found') !== false || strpos($lower, 'matched') !== false
            || strpos($lower, 'passed') !== false || strpos($lower, 'not ignored') !== false
            || strpos($lower, 'all conditions met') !== false) {
            return 'abj404-trace-outcome-pass';
        }

        return 'abj404-trace-outcome-neutral';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AdminTraceLabels::class);
}
