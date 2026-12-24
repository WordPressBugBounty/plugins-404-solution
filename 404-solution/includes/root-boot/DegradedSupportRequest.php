<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Degraded-boot admin surface: support-request wiring and the degraded menu.
 *
 * abj404_degraded_register_support_request() wires the "send debug log" AJAX
 * flow on the corrupt-install path so a stuck admin can still reach the
 * developer. abj404_degraded_admin_menu() registers the degraded menu item that
 * points at the corrupt-install diagnostics page.
 *
 * abj404_degraded_admin_notice() and abj404_degraded_admin_page() render the
 * corrupt-install admin notice and diagnostics page (with reinstall guidance and
 * a support-request card). The add_action() registrations that schedule these on
 * the degraded boot path stay in 404-solution.php; this file only defines the
 * functions.
 */
// allow-no-test-found: boot-time degraded-path global functions wired via add_action in 404-solution.php; no same-named unit file. The degraded support-request and admin-page behavior is exercised in BlankPagePreventionTest and OpcacheStaleAfterUpgradeTest (both reference abj404_degraded_*).

if (!function_exists('abj404_degraded_register_support_request')) {
	/**
	 * Wire the support-request flow on the degraded boot path so an admin
	 * stuck on the corrupt-install screen can still send a debug log. The
	 * normal registration runs inside WordPress_Connector::registerAdminHooks()
	 * which only executes on a successful boot; without this helper, the
	 * AJAX handler that the modal POSTs to does not exist on the degraded
	 * path and the click silently 400s.
	 *
	 * Strictly best-effort. Every step is guarded with file_exists() and
	 * class_exists() so a corrupted install that is missing any of the
	 * support-request files just falls back to the forum link in the
	 * degraded admin page. We must not throw a fatal here, because we
	 * already ARE on the degraded path.
	 *
	 * @return void
	 */
	function abj404_degraded_register_support_request() {
		$inc = ABJ404_PATH . 'includes/';
		$supportFiles = array(
			// Dependency-free hook-name vocabulary: the degraded path registers
			// through it too, so a killed support request is still the plugin's own.
			$inc . 'ajax/PluginAjaxActions.php',
			$inc . 'ajax/AjaxSecurityGate.php',
			$inc . 'feedback/FeedbackSubmitter.php',
			$inc . 'feedback/FeedbackPayloadBuilder.php',
			$inc . 'feedback/SupportRequestButton.php',
			$inc . 'ajax/Ajax_SupportRequest.php',
			$inc . 'ajax/Ajax_SupportRequestPreview.php',
		);
		foreach ($supportFiles as $file) {
			if (!file_exists($file)) {
				return;
			}
		}
		if (ABJ404_Solution_ReleaseBoundary::replaced()) {
			return;
		}
		try {
			foreach ($supportFiles as $file) {
				require_once $file;
			}
		// allow-silent-catch: degraded boot path. If any of the support-request files compile-fatals on require we want to fall through to the forum fallback rather than crash the corrupt-install screen the user is here to read. The exception is NOT dropped: abj404_logRuntimeWarning() records it (plugin logger if resolvable, else the PHP fallback logger) before we fall through.
		} catch (\Throwable $e) {
			if (function_exists('abj404_logRuntimeWarning')) {
				abj404_logRuntimeWarning('abj404_degraded_register_support_request: support-request file require failed', $e);
			}
			return;
		}
		if (!class_exists('ABJ404_Solution_PluginAjaxActions')
			|| !class_exists('ABJ404_Solution_Ajax_SupportRequest')
			|| !class_exists('ABJ404_Solution_Ajax_SupportRequestPreview')) {
			return;
		}
		// The lean registrar is available even when the ordinary AJAX registration cannot load WPUtils.
		$supportInstance = ABJ404_Solution_Ajax_SupportRequest::getInstance();
		$previewInstance = ABJ404_Solution_Ajax_SupportRequestPreview::getInstance();
		ABJ404_Solution_LeanHookRegistration::registerHook(ABJ404_Solution_PluginAjaxActions::hook('abj404_support_request'),
			array($supportInstance, 'handleRequest'));
		ABJ404_Solution_LeanHookRegistration::registerHook(ABJ404_Solution_PluginAjaxActions::hook('abj404_support_request_preview'),
			array($previewInstance, 'handleRequest'));
		// Enqueue the JS assets on the degraded admin page only. Using a
		// closure keeps this self-contained without registering a new
		// global function on the corrupted boot path.
		ABJ404_Solution_LeanHookRegistration::registerHook('admin_enqueue_scripts', function($hook) use ($inc) {
			$ppSlug = defined('ABJ404_PP') ? ABJ404_PP : 'abj404_solution';
			$isOurPage = is_string($hook) && (
				strpos($hook, $ppSlug) !== false
				|| strpos($hook, 'abj404_solution') !== false
			);
			if (!$isOurPage) {
				return;
			}
			$clientJs = $inc . 'ajax/SupportRequest.js';
			$buttonJs = $inc . 'js/support-request-button.js';
			$transportJs = $inc . 'js/support-request-transport.js';
			$modalViewJs = $inc . 'js/support-request-modal-view.js';
			if (!file_exists($clientJs) || !file_exists($buttonJs)
				|| !file_exists($transportJs) || !file_exists($modalViewJs)) {
				return;
			}
			$baseUrl = plugin_dir_url(ABJ404_FILE) . 'includes/';
			$ver = defined('ABJ404_VERSION') ? ABJ404_VERSION : (string)abj404_now();
			wp_enqueue_script('abj404-support-request-client',
				$baseUrl . 'ajax/SupportRequest.js', array(), $ver, true);
			wp_enqueue_script('abj404-support-request-transport',
				$baseUrl . 'js/support-request-transport.js',
				array('abj404-support-request-client'), $ver, true);
			wp_enqueue_script('abj404-support-request-modal-view',
				$baseUrl . 'js/support-request-modal-view.js', array(), $ver, true);
			wp_enqueue_script('abj404-support-request-button',
				$baseUrl . 'js/support-request-button.js',
				array('abj404-support-request-client', 'abj404-support-request-transport', 'abj404-support-request-modal-view'),
				$ver, true);
			// The modal renders wp.i18n.__() strings, so it needs its JED file even on
			// the degraded page. Guarded because this boot path runs on a broken install
			// where the class file itself may be one of the missing ones.
			if (class_exists('ABJ404_Solution_WPUtils')) {
				ABJ404_Solution_WPUtils::registerScriptTranslations();
			}
			$supportNonce = wp_create_nonce(ABJ404_Solution_Ajax_SupportRequest::NONCE_ACTION);
			$previewNonce = wp_create_nonce(ABJ404_Solution_Ajax_SupportRequestPreview::NONCE_ACTION);
			$ajaxUrl = admin_url('admin-ajax.php');
			$payload = wp_json_encode(array(
				'ajaxurl' => $ajaxUrl,
				'nonces' => array(
					'support_request' => $supportNonce,
					'support_request_preview' => $previewNonce,
				),
			));
			$bootstrap = 'window.ABJ404=window.ABJ404||{};Object.assign(window.ABJ404,'
				. (is_string($payload) ? $payload : '{}') . ');';
			wp_add_inline_script('abj404-support-request-client', $bootstrap, 'before');
		});
	}
}

if (!function_exists('abj404_degraded_admin_menu')) {
	/** @return void */
	function abj404_degraded_admin_menu() {
		$options = abj404_get_settings_options();

		$menuName = '404 Solution';
		$badge = " <span class='update-plugins count-1'><span class='plugin-count'>!</span></span>";

		if (isset($options['menuLocation']) && $options['menuLocation'] === 'settingsLevel') {
			$pageHook = add_menu_page('404 Solution', $menuName . $badge, 'manage_options', 'abj404_solution', 'abj404_degraded_admin_page');
		} else {
			$ppSlug = defined('ABJ404_PP') ? ABJ404_PP : 'abj404_solution';
			$pageHook = add_submenu_page('options-general.php', '404 Solution', $menuName . $badge, 'manage_options', $ppSlug, 'abj404_degraded_admin_page');
		}
		ABJ404_Solution_GuardedHooks::contain((string)$pageHook, 'abj404_degraded_admin_page');
	}
}

if (!function_exists('abj404_degraded_admin_notice')) {
	/** @return void */
	function abj404_degraded_admin_notice() {
		if (!current_user_can('manage_options')) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>404 Solution:</strong> ';
		echo 'Plugin files are missing or corrupt. ';
		$ppSlug = defined('ABJ404_PP') ? ABJ404_PP : 'abj404_solution';
		echo '<a href="' . esc_url(admin_url('options-general.php?page=' . $ppSlug)) . '">View details</a>';
		echo '</p></div>';
	}
}

if (!function_exists('abj404_degraded_previous_fatal')) {
	/**
	 * The fatal a previous request left in the crash beacon, or null.
	 *
	 * Read-only: the beacon is drained by its reporter, never by this page. A
	 * corrupt install may be missing any of the files the read side needs, so
	 * each is checked before it is required; this page is already the degraded
	 * path and must not fatal.
	 *
	 * @return ABJ404_Solution_CrashBeacon|null
	 */
	function abj404_degraded_previous_fatal() {
		if (ABJ404_Solution_ReleaseBoundary::replaced()) {
			return null;
		}
		try {
			$inc = dirname(__DIR__) . '/';
			foreach (array('diagnostics/CrashBeacon.php', 'diagnostics/CrashBeaconStore.php',
				'core/FileSystemService.php', 'core/HostFilesystemCall.php', 'core/UploadsDirectory.php') as $needed) {
				if (!is_file($inc . $needed)) {
					return null;
				}
			}
			require_once $inc . 'diagnostics/CrashBeaconStore.php';
			require_once $inc . 'core/UploadsDirectory.php';
			$read = ABJ404_Solution_CrashBeaconStore::forCurrentSite()->read();
			return $read['status'] === 'ok' ? $read['beacon'] : null;
		} catch (\Throwable $cause) {
			abj404_logPhpFallback('early-boot', '[DEGRADED_BEACON_READ_FAILED] The previous fatal could not be read ('
				. get_class($cause) . ' code ' . $cause->getCode() . ').');
			return null;
		}
	}
}

if (!function_exists('abj404_degraded_admin_page')) {
	/** @return void */
	function abj404_degraded_admin_page() {
		if (!current_user_can('manage_options')) {
			echo '<div class="wrap">';
			echo '<h1>404 Solution</h1>';
			echo '<div class="notice notice-error"><p>';
			echo '<strong>Permission denied.</strong> ';
			echo 'Your user account does not have permission to access this page.';
			echo '</p><p>';
			echo 'Please verify that your WordPress role has the <code>manage_options</code> capability.';
			echo '</p></div></div>';
			return;
		}

		$missingFiles = isset($GLOBALS['abj404_missing_files']) && is_array($GLOBALS['abj404_missing_files']) ? $GLOBALS['abj404_missing_files'] : array();
		$bootError = isset($GLOBALS['abj404_boot_error']) ? $GLOBALS['abj404_boot_error'] : '';
		$pluginDir = defined('ABJ404_PATH') ? ABJ404_PATH : dirname(dirname(__DIR__)) . '/';
		$contactScriptUrl = plugin_dir_url(ABJ404_FILE) . 'includes/js/contact-email.js';
		$contactScriptVersion = defined('ABJ404_VERSION') ? ABJ404_VERSION : false;
		wp_enqueue_script('abj404-contact-email', $contactScriptUrl, array(), $contactScriptVersion, true);

		// The crash beacon is the one record of a fatal from a previous request.
		$fatalBeacon = abj404_degraded_previous_fatal();

		echo '<div class="wrap">';
		// allow-em-dash: &mdash; entity is user-facing HTML output in the corrupt-install page heading, separating the plugin name from the page subtitle.
		echo '<h1>404 Solution &mdash; Plugin Files Missing</h1>';

		echo '<div class="notice notice-error inline"><p>';
		echo '<strong>The 404 Solution plugin cannot start</strong> because one or more required files are missing or corrupt. ';
		echo 'This usually happens after a failed plugin update or incomplete file upload.';
		echo '</p></div>';

		if (!empty($missingFiles)) {
			echo '<div class="card" style="max-width:800px;">';
			echo '<h2>Missing Files</h2>';
			echo '<ul style="list-style:disc;padding-left:20px;">';
			foreach ($missingFiles as $file) {
				// Show relative path for readability.
				$relative = is_string($file) ? str_replace($pluginDir, '', $file) : '';
				echo '<li><code>' . esc_html($relative) . '</code></li>';
			}
			echo '</ul>';
			echo '</div>';
		}

		$bootErrorText = is_scalar($bootError) ? (string)$bootError : '';
		if ($bootErrorText !== '') {
			echo '<div class="card" style="max-width:800px;">';
			echo '<h2>Error Details</h2>';
			echo '<pre style="white-space:pre-wrap;word-break:break-all;">' . esc_html($bootErrorText) . '</pre>';
			echo '</div>';
		}

		if ($fatalBeacon !== null && $fatalBeacon->message() !== '') {
			echo '<div class="card" style="max-width:800px;">';
			echo '<h2>Fatal Error (previous request)</h2>';
			$fatalFile = $fatalBeacon->relativeFile() !== '' ? $fatalBeacon->relativeFile() : 'unknown';
			echo '<pre style="white-space:pre-wrap;word-break:break-all;">' . esc_html($fatalBeacon->message()) . "\n" . esc_html($fatalFile) . ':' . esc_html((string)$fatalBeacon->line()) . '</pre>';
			echo '</div>';
		}

		echo '<div class="card" style="max-width:800px;">';
		echo '<h2>How to Fix</h2>';
		echo '<ol>';
		echo '<li>Go to <strong>Plugins &rarr; Installed Plugins</strong>, deactivate <strong>404 Solution</strong>, then delete it.</li>';
		echo '<li>Reinstall from the WordPress plugin directory: ';
		$installUrl = admin_url('plugin-install.php?s=404+solution&tab=search');
		echo '<a href="' . esc_url($installUrl) . '" class="button button-primary">Search &ldquo;404 Solution&rdquo;</a>';
		echo '</li>';
		echo '<li>Activate the fresh copy. Your redirects and settings are stored in the database and will not be lost.</li>';
		echo '</ol>';
		echo '</div>';

		// Support-request card. This is the most valuable placement for
		// the "Send debug log to developer" button: an admin who reached
		// this screen needs help and may not be able to navigate the
		// normal plugin UI. When the SupportRequestButton class is
		// present (most corruption is partial), render the mount div so
		// the JS component can take over. Always emit a forum fallback
		// underneath in case the JS files are themselves among the
		// missing files; the client renderer adds the mailto only after
		// it has decoded the protected address in the browser.
		echo '<div class="card" style="max-width:800px;">';
		echo '<h2>Need help? Contact the developer</h2>';
		echo '<p>Send the developer a one-time diagnostic report including the missing-file list above. Your redirects and settings are not shared.</p>';
		$missingCount = count($missingFiles);
		$contextSummary = 'Corrupt install: ' . $missingCount . ' missing file(s)';
		$bootErrorForSummary = is_scalar($bootError) ? (string)$bootError : '';
		if ($bootErrorForSummary !== '') {
			$contextSummary .= '. Boot error: ' . substr($bootErrorForSummary, 0, 200);
		}
		if (class_exists('ABJ404_Solution_SupportRequestButton')) {
			echo wp_kses(
				ABJ404_Solution_SupportRequestButton::render('system_corrupt_install', $contextSummary),
				array('div' => array('class' => true, 'data-triggered-from' => true, 'data-context-summary' => true))
			);
		}
		$mailEmail = defined('ABJ404_AUTHOR_EMAIL') ? (string)ABJ404_AUTHOR_EMAIL : 'support@forethought-studio.com';
		$mailParts = array_pad(explode('@', $mailEmail, 2), 2, '');
		$mailUser = $mailParts[0];
		$mailDomain = $mailParts[1];
		$mailUserEncoded = base64_encode($mailUser);
		$mailDomainEncoded = base64_encode($mailDomain);
		$mailSubject = '[404 Solution] 404 Solution: corrupt install report';
		$homeUrlText = '(unknown)';
		if (function_exists('home_url')) {
			$homeUrlVal = home_url();
			$homeUrlText = is_string($homeUrlVal) ? $homeUrlVal : '(unknown)';
		}
		$stringMissingFiles = array();
		foreach ($missingFiles as $entry) {
			$stringMissingFiles[] = is_scalar($entry) ? (string)$entry : '';
		}
		$missingFileLines = implode("\n", $stringMissingFiles);
		$mailBody = "Site URL: " . $homeUrlText . "\n"
			. "Missing files (" . (int)$missingCount . "):\n"
			. $missingFileLines
			. "\n\nBoot error:\n" . $bootErrorText;
		echo '<p style="margin-top:8px;">Or email manually: ';
		echo '<a href="' . esc_url('https://wordpress.org/support/plugin/404-solution/') . '"'
			. ' data-contact-email="developer"'
			. ' data-contact-user="' . esc_attr($mailUserEncoded) . '"'
			. ' data-contact-domain="' . esc_attr($mailDomainEncoded) . '"'
			. ' data-contact-email-text="address"'
			. ' data-contact-subject="' . esc_attr($mailSubject) . '"'
			. ' data-contact-body="' . esc_attr($mailBody) . '">';
		echo 'Contact the developer</a></p>';
		echo '</div>';

		echo '</div>'; // .wrap
	}
}
