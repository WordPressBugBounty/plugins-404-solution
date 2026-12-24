<?php


if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

class ABJ404_Solution_WPUtils {
	
	/** @var array<string, callable> */
	static $actionsAlreadyAdded = array();
	
	/** Wrapper for the add_action function that throws an exception if the action already exists.
	 *
	 * @param string   $tag             The name of the action to which the $function_to_add is hooked.
	 * @param callable $function_to_add The name of the function you wish to be called.
	 * @param int      $priority        Optional. Used to specify the order in which the functions
	 *                                  associated with a particular action are executed. Default 10.
	 *                                  Lower numbers correspond with earlier execution,
	 *                                  and functions with the same priority are executed
	 *                                  in the order in which they were added to the action.
	 * @param int      $accepted_args   Optional. The number of arguments the function accepts. Default 1.
	 * @return mixed Whatever add_action() returns.
	 */
	static function safeAddAction($tag, $function_to_add, $priority = 10, $accepted_args = 1) {
		// If we've already added the action then make sure it's the SAME action that we've already
		// added and that we're not overwriting something.
		// This isn't strictly necessary but it's cleaner to have
		// one function instead of two.
		if (array_key_exists($tag, self::$actionsAlreadyAdded)) {
			// we already saw the action. check if they're the same.
			$shouldError = true;
			$functionAlreadyAdded = self::$actionsAlreadyAdded[$tag];
			// Callables stored here are always arrays ([class/object, method])
			$existingArr = is_array($functionAlreadyAdded) ? $functionAlreadyAdded : array($functionAlreadyAdded);
			$newArr = is_array($function_to_add) ? $function_to_add : array($function_to_add);
			$differences = array_udiff($existingArr, $newArr,
				array(self::class, 'compareAjaxActionArrays'));

			// any differences mean we accidentally registered the same action to do
			// two different things. If the differences are 0 then we've accidentally registered
			// the same action multiple times.
			if (empty($differences)) {
				$shouldError = false;
			}
			
			if ($shouldError) {
				throw new \Exception("I can't add the action " . esc_html($tag) .
					" because someone has already registered that tag. Here's what the existing action looks like: " .
					esc_html((string)json_encode($functionAlreadyAdded, JSON_PRETTY_PRINT)));
			}
		}
		
		self::$actionsAlreadyAdded[$tag] = $function_to_add;
		return ABJ404_Solution_GuardedHooks::addAction($tag, $function_to_add, $priority, $accepted_args);
	}

	/**
	 * @param mixed $a
	 * @param mixed $b
	 * @return int
	 */
	public static function compareAjaxActionArrays($a, $b): int {
		$str1 = self::getValueOrObjectClass($a);
		$str2 = self::getValueOrObjectClass($b);
		
		return strcmp($str1, $str2);
	}

	/**
	 * Return a string representation of the given WP_Error object.
	 *
	 * If the argument is not a WP_Error object, return a string indicating that.
	 *
	 * Otherwise, return a string that includes the following information:
	 *
	 * - code: the error code
	 * - message: the error message
	 * - data: the error data (using var_export)
	 * - all error codes: each code and its associated messages
	 * - backtrace: the backtrace at the time of calling (using print_r on debug_backtrace)
	 *
	 * If any of the above information cannot be retrieved, include an error message
	 * indicating that.
	 *
	 * @param WP_Error $error The object to stringify.
	 * @return string A string representation of the object.
	 */
	static function stringify_wp_error($error) {
		$output = "WP_Error object:\n";
	
		try {
			$output .= "Code: " . $error->get_error_code() . "\n";
		} catch (Throwable $e) {
			$output .= "Code: [error getting code: " . $e->getMessage() . "]\n";
		}
	
		try {
			$output .= "Message: " . $error->get_error_message() . "\n";
		} catch (Throwable $e) {
			$output .= "Message: [error getting message: " . $e->getMessage() . "]\n";
		}
	
		try {
			$data = $error->get_error_data();
			if (is_array($data) || is_object($data)) {
				$output .= "Data: " . print_r($data, true) . "\n";
			} else {
				$output .= "Data: " . var_export($data, true) . "\n";
			}
		} catch (Throwable $e) {
			$output .= "Data: [error getting data: " . $e->getMessage() . "]\n";
		}
	
		try {
			$codes = $error->get_error_codes();
			$output .= "All error codes:\n";
			foreach ($codes as $code) {
				try {
					$messages = $error->get_error_messages($code);
					$output .= "- $code: " . implode("; ", $messages) . "\n";
				} catch (Throwable $e) {
					$output .= "- $code: [error getting messages: " . $e->getMessage() . "]\n";
				}
			}
		} catch (Throwable $e) {
			$output .= "All error codes: [error fetching codes: " . $e->getMessage() . "]\n";
		}
	
		try {
			$output .= "Backtrace:\n" . print_r(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), true) . "\n";
		} catch (Throwable $e) {
			$output .= "Backtrace: [error generating backtrace: " . $e->getMessage() . "]\n";
		}
	
		return $output;
	}
	
	/**
     * Gets a string representation of a callable for comparison.
     *
     * @param mixed $callable The callable (string function name, array [object/class, method], Closure).
     * @return string A string representation.
     */
    private static function getValueOrObjectClass($callable) {
        if (is_string($callable)) {
            // Simple function name
            return trim($callable);
        } elseif (is_array($callable) && count($callable) === 2) {
            // Array callable: [object/class, method]
            $classOrObject = $callable[0];
            $method = is_string($callable[1]) ? $callable[1] : '';
            if (is_object($classOrObject)) {
                // Instance method: [new ClassName(), 'methodName']
                return get_class($classOrObject) . '::' . trim($method);
            } elseif (is_string($classOrObject)) {
                // Static method: ['ClassName', 'methodName']
                return trim($classOrObject) . '::' . trim($method);
            }
        } elseif ($callable instanceof \Closure) {
            // Compare live Closure instances within this request.
            return 'Closure#' . spl_object_id($callable);
        }

        // Fallback for unexpected types - you might want to log or throw an error here
        return serialize($callable);
    }
	
	/** Set the version to the file date/time.
	 * @param non-empty-string $handle
	 * @param string $src
	 * @param array<int, non-empty-string> $deps
	 * @param string|bool $ver
	 * @param bool $in_footer
	 * @return void
	 */
	static function my_wp_enq_scrpt(string $handle, string $src = '', array $deps = array(),
		$ver = false, bool $in_footer = false): void {
		$ver = self::createUpdatedVersionNumber($src, $ver);
		// Core registers these handles before the plugin enqueues them.
		switch ($handle) {
			case 'jquery': wp_enqueue_script('jquery'); return;
			case 'jquery-color': wp_enqueue_script('jquery-color'); return;
			case 'jquery-effects-core': wp_enqueue_script('jquery-effects-core'); return;
			case 'jquery-effects-highlight': wp_enqueue_script('jquery-effects-highlight'); return;
			case 'jquery-ui-autocomplete': wp_enqueue_script('jquery-ui-autocomplete'); return;
		}

		if (self::enqueueSettingsAndToolsScript($handle, $src, $deps, $ver, $in_footer)
			|| self::enqueueAdminScreenScript($handle, $src, $deps, $ver, $in_footer)
			|| self::enqueueViewUpdaterScript($handle, $src, $deps, $ver, $in_footer)
			|| self::enqueueViewUpdaterDiagnosticsScript($handle, $src, $deps, $ver, $in_footer)) {
			return;
		}
		throw new InvalidArgumentException('Unsupported script handle: ' . esc_html($handle));
	}

	/** Enqueue the scripts used on Settings, Tools and the setup wizard.
	 * @param array<int, non-empty-string> $deps
	 * @param string|false $ver
	 * @return bool Whether this group owns the handle.
	 */
	private static function enqueueSettingsAndToolsScript(string $handle, string $src, array $deps,
		$ver, bool $in_footer): bool {
		switch ($handle) {
			case 'abj404-diagnostic-data-card': wp_enqueue_script('abj404-diagnostic-data-card', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-enable_disable_apply_button_js': wp_enqueue_script('abj404-enable_disable_apply_button_js', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-engine-profiles': wp_enqueue_script('abj404-engine-profiles', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-exclude_pages_ajax': wp_enqueue_script('abj404-exclude_pages_ajax', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-options-accordion': wp_enqueue_script('abj404-options-accordion', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-restore-defaults': wp_enqueue_script('abj404-restore-defaults', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-settings-deferred': wp_enqueue_script('abj404-settings-deferred', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-settings-mode-toggle': wp_enqueue_script('abj404-settings-mode-toggle', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-setup-wizard': wp_enqueue_script('abj404-setup-wizard', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-theme-preview': wp_enqueue_script('abj404-theme-preview', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-tools-cache-form': wp_enqueue_script('abj404-tools-cache-form', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-tools-migrate-plugin': wp_enqueue_script('abj404-tools-migrate-plugin', $src, $deps, $ver, $in_footer); return true;
		}
		return false;
	}

	/** Enqueue shared admin and screen-specific scripts outside Settings, Tools and View Updater.
	 * @param array<int, non-empty-string> $deps
	 * @param string|false $ver
	 * @return bool Whether this group owns the handle.
	 */
	private static function enqueueAdminScreenScript(string $handle, string $src, array $deps,
		$ver, bool $in_footer): bool {
		switch ($handle) {
			case 'abj404-admin-ajax': wp_enqueue_script('abj404-admin-ajax', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-admin-ready': wp_enqueue_script('abj404-admin-ready', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-behavior-tiles': wp_enqueue_script('abj404-behavior-tiles', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-chartjs': wp_enqueue_script('abj404-chartjs', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-general-js': wp_enqueue_script('abj404-general-js', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-gsc-copy-uri': wp_enqueue_script('abj404-gsc-copy-uri', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-redirect-conditions': wp_enqueue_script('abj404-redirect-conditions', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-redirect-type': wp_enqueue_script('abj404-redirect-type', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-redirect_to_ajax': wp_enqueue_script('abj404-redirect_to_ajax', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-review-feedback': wp_enqueue_script('abj404-review-feedback', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-search_logs_ajax': wp_enqueue_script('abj404-search_logs_ajax', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-stats-confidence-chart': wp_enqueue_script('abj404-stats-confidence-chart', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-stats-trends': wp_enqueue_script('abj404-stats-trends', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-support-request-button': wp_enqueue_script('abj404-support-request-button', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-support-request-client': wp_enqueue_script('abj404-support-request-client', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-support-request-modal-view': wp_enqueue_script('abj404-support-request-modal-view', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-support-request-transport': wp_enqueue_script('abj404-support-request-transport', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-table-interactions': wp_enqueue_script('abj404-table-interactions', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-trash_link_ajax': wp_enqueue_script('abj404-trash_link_ajax', $src, $deps, $ver, $in_footer); return true;
		}
		return false;
	}

	/** Enqueue View Updater table, refresh and pagination scripts.
	 * @param array<int, non-empty-string> $deps
	 * @param string|false $ver
	 * @return bool Whether this group owns the handle.
	 */
	private static function enqueueViewUpdaterScript(string $handle, string $src, array $deps,
		$ver, bool $in_footer): bool {
		switch ($handle) {
			case 'abj404-view-updater': wp_enqueue_script('abj404-view-updater', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-compare': wp_enqueue_script('abj404-view-updater-compare', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-health-bar': wp_enqueue_script('abj404-view-updater-health-bar', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-lazy-backfill': wp_enqueue_script('abj404-view-updater-lazy-backfill', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-nonce-refresh': wp_enqueue_script('abj404-view-updater-nonce-refresh', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-pagination': wp_enqueue_script('abj404-view-updater-pagination', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-pagination-error-notice': wp_enqueue_script('abj404-view-updater-pagination-error-notice', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-pagination-request': wp_enqueue_script('abj404-view-updater-pagination-request', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-pagination-response-apply': wp_enqueue_script('abj404-view-updater-pagination-response-apply', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-pagination-transport': wp_enqueue_script('abj404-view-updater-pagination-transport', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-refresh-pill': wp_enqueue_script('abj404-view-updater-refresh-pill', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-stats': wp_enqueue_script('abj404-view-updater-stats', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-table-flight': wp_enqueue_script('abj404-view-updater-table-flight', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-table-init': wp_enqueue_script('abj404-view-updater-table-init', $src, $deps, $ver, $in_footer); return true;
		}
		return false;
	}

	/** Enqueue View Updater telemetry, diagnostics and canary scripts.
	 * @param array<int, non-empty-string> $deps
	 * @param string|false $ver
	 * @return bool Whether this group owns the handle.
	 */
	private static function enqueueViewUpdaterDiagnosticsScript(string $handle, string $src, array $deps,
		$ver, bool $in_footer): bool {
		switch ($handle) {
			case 'abj404-view-updater-canary-cooldown': wp_enqueue_script('abj404-view-updater-canary-cooldown', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-canary-ladder': wp_enqueue_script('abj404-view-updater-canary-ladder', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-canary-measurements': wp_enqueue_script('abj404-view-updater-canary-measurements', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-client-attempt-buffer': wp_enqueue_script('abj404-view-updater-client-attempt-buffer', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-client-build-registry': wp_enqueue_script('abj404-view-updater-client-build-registry', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-client-main-thread-observations': wp_enqueue_script('abj404-view-updater-client-main-thread-observations', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-client-resource-timing': wp_enqueue_script('abj404-view-updater-client-resource-timing', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-client-tab-identity': wp_enqueue_script('abj404-view-updater-client-tab-identity', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-client-tab-presence': wp_enqueue_script('abj404-view-updater-client-tab-presence', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-client-telemetry-env': wp_enqueue_script('abj404-view-updater-client-telemetry-env', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-client-telemetry-store': wp_enqueue_script('abj404-view-updater-client-telemetry-store', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-concurrent-control-evidence': wp_enqueue_script('abj404-view-updater-concurrent-control-evidence', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-page-ajax-activity': wp_enqueue_script('abj404-view-updater-page-ajax-activity', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-response-body-shape': wp_enqueue_script('abj404-view-updater-response-body-shape', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-stage-diagnostics': wp_enqueue_script('abj404-view-updater-stage-diagnostics', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-transport-telemetry': wp_enqueue_script('abj404-view-updater-transport-telemetry', $src, $deps, $ver, $in_footer); return true;
			case 'abj404-view-updater-transport-telemetry-delivery': wp_enqueue_script('abj404-view-updater-transport-telemetry-delivery', $src, $deps, $ver, $in_footer); return true;
		}
		return false;
	}

	/** Set the version to the file date/time.
	 * @param string $handle
	 * @param string $src
	 * @param array<int, string> $deps
	 * @param string|bool $ver
	 * @param string $media
	 * @return void
	 */
	static function my_wp_enq_style(string $handle, string $src = '', array $deps = array(), $ver = false, string $media = 'all'): void {
		$ver = self::createUpdatedVersionNumber($src, $ver);
		switch ($handle) {
			case 'abj404-setup-wizard':
				wp_enqueue_style('abj404-setup-wizard', $src, $deps, $ver, $media);
				return;
			case 'abj404solution-rtl':
				wp_enqueue_style('abj404solution-rtl', $src, $deps, $ver, $media);
				return;
			case 'abj404solution-styles':
				wp_enqueue_style('abj404solution-styles', $src, $deps, $ver, $media);
				return;
			case 'abj404solution-themes':
				wp_enqueue_style('abj404solution-themes', $src, $deps, $ver, $media);
				return;
		}
		throw new InvalidArgumentException('Unsupported stylesheet handle: ' . esc_html($handle));
	}

	/** This forces the version number of a file to be the modified date of that
	 * file. It gets the local file location by changing the URL, gets the modified
	 * date, then returns that date as a string for the version number.
	 * @param string $src
	 * @param string|bool $ver
	 * @return string|false
	 */
	static function createUpdatedVersionNumber($src = '', $ver = false) {
		// if there's no version number and the file is for our plugin
		if ($ver === false && ($src != null && $src != '' &&
			strpos($src, ABJ404_URL) === 0)) {

			// get the local file path by changing the URL.
			$correctedFilePath = str_replace(ABJ404_URL, ABJ404_PATH, $src);
			// get the modified date as the version (guard missing files in tests/odd installs).
			if (is_string($correctedFilePath) && is_file($correctedFilePath)) {
				$mtime = @filemtime($correctedFilePath);
				if ($mtime !== false) {
					$ver = date('Y-m-d_H:i:s', $mtime);
				}
			}
		}

		if (is_string($ver)) {
			return $ver;
		}
		return false;
	}

	/** Text domain shared by every translated asset in this plugin. */
	const TEXT_DOMAIN = '404-solution';

	/** Register wp.i18n translations for every script handle this screen enqueued.
	 *
	 * wp_set_script_translations() looks for languages/404-solution-{locale}-{handle}.json
	 * (built from the .po catalogs by scripts/build-script-translations.php) and
	 * prints a wp.i18n.setLocaleData() call ahead of the handle, so the JS __() calls
	 * resolve against the same catalog the PHP side uses. It is a no-op for a handle
	 * that the current screen never registered, so calling this once per enqueue
	 * context covers every screen without per-screen branching.
	 *
	 * @return void
	 */
	static function registerScriptTranslations(): void {
		if (!function_exists('wp_set_script_translations')) {
			return;
		}

		self::addPluginLocaleScriptTranslationFilter();

		$languagesDir = defined('ABJ404_PATH') ? ABJ404_PATH . 'languages' :
			dirname(dirname(dirname(__DIR__))) . '/languages';
		foreach (array_keys(self::scriptTranslationHandles()) as $handle) {
			wp_set_script_translations($handle, self::TEXT_DOMAIN, $languagesDir);
		}
	}

	/** The handle-to-JS-source map shared by the runtime, the JSON builder and the tests.
	 *
	 * @return array<string, string>
	 */
	static function scriptTranslationHandles(): array {
		$dataFile = (defined('ABJ404_PATH') ? ABJ404_PATH : dirname(dirname(dirname(__DIR__))) . '/') .
			'includes/data/script-translation-handles.php';
		if (!is_file($dataFile) || ABJ404_Solution_ReleaseBoundary::replaced()) {
			return array();
		}
		$handles = include $dataFile;
		if (!is_array($handles)) {
			return array();
		}
		// Validate the shape rather than trusting the include. A data file that was
		// truncated or edited into the wrong shape would otherwise reach
		// wp_set_script_translations() as a non-string handle, where it fails silently
		// and the modal renders in English with nothing in any log. Dropping the bad
		// entries here means the worst case is a missing translation the positive
		// control in ScriptTranslationsTest already fails on.
		$typed = array();
		foreach ($handles as $handle => $jsSource) {
			if (is_string($handle) && is_string($jsSource)) {
				$typed[$handle] = $jsSource;
			}
		}
		return $typed;
	}

	/** Register the filter that honours the plugin's own language override for JS strings.
	 *
	 * The "Plugin Language Override" setting is applied to PHP translations through the
	 * plugin_locale filter (LeanBootRegistrar::overridePluginLocale). WordPress builds the script
	 * translation filename from determine_locale() instead, which does not see that
	 * override, so without this the admin page would render in the chosen language while
	 * the modal stayed in the site language. Rewriting the filename keeps both sides on
	 * one locale decision rather than introducing a second one.
	 *
	 * @return void
	 */
	private static function addPluginLocaleScriptTranslationFilter(): void {
		static $added = false;
		if ($added || !function_exists('add_filter')) {
			return;
		}
		$added = true;
		ABJ404_Solution_GuardedHooks::addFilter('load_script_translation_file',
			array('ABJ404_Solution_WPUtils', 'useOverriddenPluginLocaleForScriptTranslations'), 10, 3);
	}

	/** Point a script-translation lookup at the overridden plugin locale when one is set.
	 *
	 * Falls through to the unmodified path whenever no override applies or the overridden
	 * locale has no JSON file, so a missing override catalog degrades to the site locale
	 * rather than to no translations at all.
	 *
	 * @param mixed $file   Absolute path WordPress resolved for the current locale.
	 * @param string $handle Script handle being translated.
	 * @param string $domain Text domain being translated.
	 * @return mixed The path to load.
	 */
	static function useOverriddenPluginLocaleForScriptTranslations($file, $handle, $domain) {
		if ($domain !== self::TEXT_DOMAIN || !is_string($file) || $file === '') {
			return $file;
		}

		$locale = function_exists('determine_locale') ? determine_locale() :
			(function_exists('get_locale') ? get_locale() : '');
		if (!is_string($locale) || $locale === '') {
			return $file;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own plugin_locale filter, applied so the translation file follows the locale core would pick for this text domain.
		$pluginLocale = apply_filters('plugin_locale', $locale, self::TEXT_DOMAIN);
		if (!is_string($pluginLocale) || $pluginLocale === '' || $pluginLocale === $locale) {
			return $file;
		}

		$prefix = self::TEXT_DOMAIN . '-' . $locale . '-';
		$base = basename($file);
		if (strpos($base, $prefix) !== 0) {
			return $file;
		}
		$overridden = dirname($file) . '/' . self::TEXT_DOMAIN . '-' . $pluginLocale . '-' .
			substr($base, strlen($prefix));
		return is_file($overridden) ? $overridden : $file;
	}

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_WPUtils::class);
}
