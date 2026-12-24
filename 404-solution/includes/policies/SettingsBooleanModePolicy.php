<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Applies boolean settings while respecting the simple vs advanced settings form.
 *
 * A checkbox that is not checked is absent from the posted form, so an absent boolean means "off". That is
 * only true for a checkbox the submitted form rendered: the simple form renders just three of them, and the
 * advanced-only ones are left as they are when the simple form is saved.
 */
class ABJ404_Solution_SettingsBooleanModePolicy {

    /** Every boolean the advanced form renders. */
    const ADVANCED_FORM_OPTIONS = array(
        'debug_mode',
        'suggest_cats',
        'suggest_tags',
        'auto_redirects',
        'auto_slugs',
        'auto_cats',
        'auto_tags',
        'auto_trash_redirect',
        'capture_404',
        'send_error_logs',
        'log_raw_ips',
        'redirect_all_requests',
        'update_suggest_url',
        'suggest_minscore_enabled',
        'auto_trash_junk_urls',
    );

    /** The booleans the simple form renders. */
    const SIMPLE_FORM_OPTIONS = array('auto_redirects', 'capture_404', 'auto_trash_junk_urls');

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $postData
     * @param bool $simpleForm True when the simple settings form was the one submitted.
     * @return string Empty string; kept for section-updater message contract.
     */
    public function apply(array &$options, array $postData, bool $simpleForm): string {
        $optionsToProcess = $simpleForm ? self::SIMPLE_FORM_OPTIONS : self::ADVANCED_FORM_OPTIONS;

        foreach ($optionsToProcess as $optionName) {
            $options[$optionName] = (array_key_exists($optionName, $postData) && $postData[$optionName] == "1") ? 1 : 0;
        }

        if ($simpleForm) {
            $autoRedirectsValue = isset($options['auto_redirects']) ? $options['auto_redirects'] : 0;
            $options['auto_cats'] = $autoRedirectsValue;
            $options['auto_tags'] = $autoRedirectsValue;
        }

        return "";
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SettingsBooleanModePolicy::class);
}
