<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin admin-notice renderers shown only on the plugin's own admin page.
 *
 * abj404_show_runtime_integrity_notice() warns when required plugin files are
 * missing.
 *
 * abj404_show_plugin_db_notice() is the one renderer of the database-health
 * transient (abj404_plugin_db_notice): user-actionable database errors (never
 * the developer-level collation notices) on the plugin page, once, in the
 * colour the payload's severity names. Nothing else renders that transient,
 * and nothing but database health is written into it.
 *
 * The add_action('admin_notices', ...) registrations stay in 404-solution.php;
 * this file only defines the renderers.
 */
// allow-no-test-found: boot-time admin_notices global renderers wired via add_action in 404-solution.php; no same-named unit file. abj404_show_plugin_db_notice (and the other notice renderers) are exercised in CollationAutoRecoveryTest.

if (!function_exists('abj404_show_plugin_db_notice')) {
	/** @return void */
	function abj404_show_plugin_db_notice() {
		if (!is_admin() || !abj404_current_user_is_plugin_admin()) {
			return;
		}
		if (ABJ404_Solution_SharedRuntime::get() === null || RequestInput::query()->line('page') !== ABJ404_PP) {
			return;
		}
		$notice = get_transient('abj404_plugin_db_notice');
		if (!is_array($notice)) {
			return;
		}
		$type = isset($notice['type']) ? $notice['type'] : '';
		// Collation issues are developer-level; don't show them to the user.
		if ($type === 'collation') {
			return;
		}
		$noticeMessage = isset($notice['message']) && is_string($notice['message']) ? $notice['message'] : '';
		if ($noticeMessage === '') {
			return;
		}
		$guidance = isset($notice['guidance']) && is_string($notice['guidance']) ? $notice['guidance'] : '';
		// Same native notice shape either way; only the left border colour
		// differs. A condition the plugin degrades past (stale summary columns,
		// a host with a full disk or a read-only database) must not wear the red
		// an unusable plugin wears, so each writer states its severity in the
		// payload and this is the one place that turns it into a colour. Payloads
		// written before this key existed carry no severity and stay errors.
		$severity = isset($notice['severity']) && $notice['severity'] === ABJ404_Solution_DatabaseNoticeStateHolder::SEVERITY_WARNING
			? 'notice-warning'
			: 'notice-error';
		$guidanceHtml = '';
		if ($guidance !== '') {
			$guidanceHtml = strtr(
				ABJ404_Solution_FileSystemService::readFileContents(dirname(__DIR__) . '/html/databaseNoticeGuidance.html', false),
				array('{guidance}' => esc_html($guidance))
			);
		}
		$detailsHtml = '';
		if (!empty($notice['error_string']) && is_string($notice['error_string'])) {
			$detailsHtml = strtr(
				ABJ404_Solution_FileSystemService::readFileContents(dirname(__DIR__) . '/html/databaseNoticeDetails.html', false),
				array(
					'{summary}' => esc_html(__('Show database error details', '404-solution')),
					'{details}' => esc_html($notice['error_string']),
				)
			);
		}
		// One pass: the guidance and details are already-built markup and must not be re-scanned for tokens.
		ABJ404_Solution_AdminOutput::emit(strtr(
			ABJ404_Solution_FileSystemService::readFileContents(dirname(__DIR__) . '/html/databaseNotice.html', false),
			array(
				'{cssClasses}' => esc_attr('notice ' . $severity),
				'{message}' => esc_html($noticeMessage),
				'{guidance}' => $guidanceHtml,
				'{details}' => $detailsHtml,
			)
		));
	}
}

if (!function_exists('abj404_show_runtime_integrity_notice')) {
	/** @return void */
	function abj404_show_runtime_integrity_notice() {
		if (!is_admin() || !abj404_current_user_is_plugin_admin()) {
			return;
		}
		if (ABJ404_Solution_SharedRuntime::get() === null || RequestInput::query()->line('page') !== ABJ404_PP) {
			return;
		}
		$missing = get_transient('abj404_runtime_missing_files');
		if (!is_array($missing) || count($missing) === 0) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>404 Solution:</strong> ';
		echo esc_html(__('Some required plugin files are missing. Please reinstall the plugin package.', '404-solution'));
		$missingBasenames = array();
		foreach ($missing as $missingPath) {
			if (is_string($missingPath)) {
				$missingBasenames[] = basename($missingPath);
			}
		}
		echo '</p><p><code>' . esc_html(implode(', ', $missingBasenames)) . '</code></p></div>';
	}
}
