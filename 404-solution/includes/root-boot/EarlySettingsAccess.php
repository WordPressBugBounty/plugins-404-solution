<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Early settings and path helpers used during plugin boot.
 *
 * abj404_getUploadsDir() resolves the plugin's private uploads directory and is
 * needed before any Loader.php initialization that might touch
 * Logging/SynchronizationUtils. abj404_get_settings_options() is the
 * centralized, container-aware read of the abj404_settings option and is the
 * plugin-root fallback boundary for raw settings reads.
 *
 * Both are required early (before Loader.php) because boot-time code paths call
 * them before the service container is fully available.
 */
// allow-no-test-found: boot-time global settings/path helpers required before Loader.php and the service container; no same-named unit file. abj404_get_settings_options (the raw-settings boundary) is exercised in OptionsRepositoryMigrationContractTest::testBootstrapRawSettingsReadsStayIsolatedToHelper.

// Used by multiple classes during early admin initialization (e.g. upgrade/migration paths).
// This must be defined before any Loader.php initialization that might touch Logging/SynchronizationUtils.
if (!function_exists('abj404_getUploadsDir')) {
	/** @return string */
	function abj404_getUploadsDir() {
		if (!class_exists('ABJ404_Solution_UploadsDirectory', false)) {
			if (class_exists('ABJ404_Solution_ReleaseBoundary', false) && ABJ404_Solution_ReleaseBoundary::replaced()) {
				throw new RuntimeException('Plugin files were replaced before loading the uploads directory resolver');
			}
			require_once __DIR__ . '/../core/UploadsDirectory.php';
		}
		return ABJ404_Solution_UploadsDirectory::path();
	}
}

if (!function_exists('abj404_option_shape_read_available')) {
	/**
	 * Whether ABJ404_Solution_StoredSettingsRow (the one read of the settings
	 * row) and the OptionShapeRead it wraps, the only reader of plugin options,
	 * can be called. Boot and fallback paths run before the autoloader is
	 * registered or after it failed; the accessor depends on no other plugin
	 * file, so it is required directly when it is not loaded yet.
	 *
	 * @return bool Whether the accessor is loaded or can be loaded from this release.
	 */
	function abj404_option_shape_read_available() {
		if (class_exists('ABJ404_Solution_StoredSettingsRow', false)) {
			return true;
		}
		$path = __DIR__ . '/../services/StoredSettingsRow.php';
		if ((class_exists('ABJ404_Solution_ReleaseBoundary', false) && ABJ404_Solution_ReleaseBoundary::replaced())
			|| !is_readable($path)) {
			return false;
		}
		require_once $path;
		return class_exists('ABJ404_Solution_StoredSettingsRow', false);
	}
}

if (!function_exists('abj404_get_settings_options')) {
	/**
	 * Centralized settings read so call sites don't repeat option-shape checks.
	 * This is the plugin-root fallback boundary for raw abj404_settings reads:
	 * ordinary callers must use this helper or options_repository.
	 *
	 * @return array<string, mixed>
	 */
	function abj404_get_settings_options() {
		if (class_exists('ABJ404_Solution_ServiceLocator', false)) {
			$optionsRepository = ABJ404_Solution_ServiceLocator::optional('options_repository');
			if (is_object($optionsRepository) && method_exists($optionsRepository, 'getOptions')) {
				try {
					$options = $optionsRepository->getOptions(true);
					if (is_array($options)) {
						$normalizedOptions = array();
						foreach ($options as $key => $value) {
							if (is_string($key)) {
								$normalizedOptions[$key] = $value;
							}
						}
						return $normalizedOptions;
					}
					if (function_exists('abj404_logRuntimeWarning')) {
						abj404_logRuntimeWarning('options_repository->getOptions(true) returned ' . gettype($options) . '; falling back to raw bootstrap option read');
					}
				} catch (\Throwable $e) {
					if (function_exists('abj404_logRuntimeWarning')) {
						abj404_logRuntimeWarning('options_repository->getOptions(true) failed while reading settings options; falling back to raw bootstrap option read', $e);
					} else {
						abj404_logPhpFallback(
							'early-boot',
							'options_repository->getOptions(true) failed while reading settings options; falling back to raw bootstrap option read (' . $e->getMessage() . ')'
						);
					}
				}
			}
		}
		// The shape-checked read, so a persistent object cache that answers with
		// a non-array cannot read as no settings.
		$options = abj404_option_shape_read_available() && function_exists('get_option')
			? ABJ404_Solution_StoredSettingsRow::read() : false;
		if (!is_array($options)) {
			return array();
		}
		$normalizedOptions = array();
		foreach ($options as $key => $value) {
			if (is_string($key)) {
				$normalizedOptions[$key] = $value;
			}
		}
		return $normalizedOptions;
	}
}

if (!function_exists('abj404_get_raw_setting_value')) {
	/**
	 * Read one setting without resolving or normalizing the options repository.
	 *
	 * This is the degraded/cold-boot companion to the repository's
	 * getRawSettingValue() accessor. It stays in this bootstrap module so
	 * OptionShapeRead remains the only raw reader before the service container
	 * is ready.
	 *
	 * @param string $key
	 * @param mixed $default
	 * @return mixed
	 */
	function abj404_get_raw_setting_value($key, $default = null) {
		if (!is_string($key) || $key === '' || !abj404_option_shape_read_available()
			|| !function_exists('get_option')) {
			return $default;
		}
		$options = ABJ404_Solution_StoredSettingsRow::read();
		if (!is_array($options) || !array_key_exists($key, $options)) {
			return $default;
		}
		return $options[$key];
	}
}
