<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Frontend option helpers, and the locale callback released versions register.
 *
 * abj404_is_redirect_all_requests_enabled() is a small testable parser for the redirect_all_requests setting.
 *
 * The plugin_locale filter that applies the "Plugin Language Override" setting is
 * ABJ404_Solution_LeanBootRegistrar::overridePluginLocale(). abj404_override_plugin_locale() is only for a request
 * that booted on an older release; change the setting's behavior in the class method, not here.
 */
// allow-no-test-found: no same-named unit file. abj404_is_redirect_all_requests_enabled is exercised in LoaderLazyLoadTest, the released-caller function in PluginUpdateReleasedBootCallbacksTest.

if (!function_exists('abj404_is_redirect_all_requests_enabled')) {
	/**
	 * Small helper for testability and to keep option-parsing logic consistent.
	 *
	 * @param mixed $options Value returned by get_option('abj404_settings')
	 * @return bool
	 */
	function abj404_is_redirect_all_requests_enabled($options) {
		return is_array($options) &&
			array_key_exists('redirect_all_requests', $options) &&
			(string)$options['redirect_all_requests'] === '1';
	}
}

if (!function_exists('abj404_override_plugin_locale')) {
/**
 * Released-caller function, kept as released. A request that booted on 4.4.2 or 4.4.3 and reads these files during the
 * update hands this name to add_filter('plugin_locale', ...) and has stored the chosen language in $GLOBALS itself, so
 * it keeps the user's language and loads no code of this release. Nothing in this release registers it. Delete with
 * 4.4.x update support (docs/adr/mixed-generation-update-boundary.md).
 *
 * @param string $locale The current locale.
 * @param string $domain The text domain.
 * @return string The locale to use for translation loading.
 */
function abj404_override_plugin_locale($locale, $domain) {
	// Only override for our plugin's text domain.
	if ($domain === '404-solution') {
		$override = isset($GLOBALS['abj404_plugin_language_override']) && is_string($GLOBALS['abj404_plugin_language_override']) ? $GLOBALS['abj404_plugin_language_override'] : '';
		if ($override !== '') {
			return $override;
		}
	}
	return $locale;
}
}
