<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * WordPress privacy integration (export/erase + privacy policy content).
 *
 * WordPress's privacy tools are keyed on email address, so we map email -> WP user -> user_login,
 * then export/anonymize plugin log rows associated with that username (via lookup table).
 */
class ABJ404_Solution_Privacy {

    const EXPORTER_ID = 'abj404-solution';
    const ERASER_ID = 'abj404-solution';

    /** @return void */
    public static function init(): void {
        // Add privacy policy content in wp-admin.
        ABJ404_Solution_GuardedHooks::addAction('admin_init', array(__CLASS__, 'addPrivacyPolicyContent'));

        // Register exporter/eraser with WP privacy tools.
        ABJ404_Solution_GuardedHooks::addFilter('wp_privacy_personal_data_exporters', array(__CLASS__, 'registerExporter'));
        ABJ404_Solution_GuardedHooks::addFilter('wp_privacy_personal_data_erasers', array(__CLASS__, 'registerEraser'));
    }

    /** @return void */
    public static function addPrivacyPolicyContent(): void {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        $tpl = ABJ404_Solution_FileSystemService::readFileContents(
            dirname(__DIR__) . '/html/privacyPolicyContent.html'
        );
        $content = strtr($tpl, [
            '{intro}' => esc_html__(
                '404 Solution logs 404 hits and redirects to help you diagnose broken links and configure redirects.',
                '404-solution'
            ),
            '{logging_details}' => esc_html__(
                'Log entries may include requested URLs, referrers, timestamps, and visitor IP data. By default, the plugin stores an IP pseudonym made with a secret key kept separately from the logs. You can enable full IP address logging in the plugin settings.',
                '404-solution'
            ),
            '{tools_pointer}' => esc_html__(
                'You can export or erase personal data via WordPress Tools > Export/Erase Personal Data.',
                '404-solution'
            ),
        ]);

        wp_add_privacy_policy_content('404 Solution', wp_kses_post($content));
    }

    /**
     * @param array<string, mixed> $exporters
     * @return array<string, mixed>
     */
    public static function registerExporter(array $exporters): array {
        $exporters[self::EXPORTER_ID] = array(
            'exporter_friendly_name' => __('404 Solution Logs', '404-solution'),
            'callback' => ABJ404_Solution_GuardedHooks::errorReturning(array(__CLASS__, 'exporter'), 'privacy exporter'),
        );
        return $exporters;
    }

    /**
     * @param array<string, mixed> $erasers
     * @return array<string, mixed>
     */
    public static function registerEraser(array $erasers): array {
        $erasers[self::ERASER_ID] = array(
            'eraser_friendly_name' => __('404 Solution Logs', '404-solution'),
            'callback' => ABJ404_Solution_GuardedHooks::errorReturning(array(__CLASS__, 'eraser'), 'privacy eraser'),
        );
        return $erasers;
    }

    /** @return ABJ404_Solution_LogsRepository */
    private static function resolveLogsRepo() {
        if (class_exists('ABJ404_Solution_ServiceContainer')) {
            $svc = ABJ404_Solution_ServiceContainer::safeGet('logs_repository');
            if ($svc instanceof ABJ404_Solution_LogsRepository) {
                return $svc;
            }
        }
        // Core has selected this plugin's privacy callback for a known user.
        if (class_exists('ABJ404_Solution_LeanBootRegistrar', false)) {
            ABJ404_Solution_LeanBootRegistrar::bootFully();
        }
        return ABJ404_Solution_ServiceLocator::get('logs_repository');
    }

    /**
     * @param mixed $email_address
     * @return string|null
     */
    private static function getUsernameFromEmail($email_address) {
        if (!function_exists('get_user_by')) {
            return null;
        }
        $email_address = is_string($email_address) ? trim($email_address) : '';
        if ($email_address === '') {
            return null;
        }

        $user = ABJ404_Solution_UserRef::fromWpUser(get_user_by('email', $email_address));
        if ($user === null) {
            return null;
        }
        $username = $user->getLogin();
        return $username !== '' ? $username : null;
    }

    /**
     * @param string $email_address
     * @param int $page
     * @return array{data: array<int, mixed>, done: bool}|WP_Error
     */
    public static function exporter(string $email_address, int $page = 1) {
        $username = self::getUsernameFromEmail($email_address);
        if ($username === null) {
            return array(
                'data' => array(),
                'done' => true,
            );
        }

        $dao = self::resolveLogsRepo();
        $perPage = 50;
        $page = max(1, absint($page));

        try {
            $rows = method_exists($dao, 'getLogsv2RowsForLookupValue')
                ? $dao->getLogsv2RowsForLookupValue($username, $page, $perPage)
                : array();
        } catch (RuntimeException $failure) {
            // allow-silent-catch: return a WP_Error to the exporter and keep SQL details out of the response.
            return self::logReadError();
        }

        $data = array();
        foreach ($rows as $row) {
            $rowIdRaw = isset($row['id']) ? $row['id'] : null;
            $rowId = (is_scalar($rowIdRaw) ? (string)$rowIdRaw : uniqid('', true));
            $tsRaw = isset($row['timestamp']) ? $row['timestamp'] : '';
            $urlRaw = isset($row['requested_url']) ? $row['requested_url'] : '';
            $destRaw = isset($row['dest_url']) ? $row['dest_url'] : '';
            $refRaw = isset($row['referrer']) ? $row['referrer'] : '';
            $ipRaw = isset($row['user_ip']) ? $row['user_ip'] : '';
            $data[] = array(
                'group_id' => 'abj404_solution_logs',
                'group_label' => __('404 Solution Logs', '404-solution'),
                'item_id' => 'abj404_log_' . $rowId,
                'data' => array(
                    array(
                        'name' => __('Timestamp', '404-solution'),
                        'value' => is_scalar($tsRaw) ? (string)$tsRaw : '',
                    ),
                    array(
                        'name' => __('Requested URL', '404-solution'),
                        'value' => is_scalar($urlRaw) ? (string)$urlRaw : '',
                    ),
                    array(
                        'name' => __('Destination URL', '404-solution'),
                        'value' => is_scalar($destRaw) ? (string)$destRaw : '',
                    ),
                    array(
                        'name' => __('Referrer', '404-solution'),
                        'value' => is_scalar($refRaw) ? (string)$refRaw : '',
                    ),
                    array(
                        'name' => __('IP Address', '404-solution'),
                        'value' => is_scalar($ipRaw) ? (string)$ipRaw : '',
                    ),
                ),
            );
        }

        $done = count((array)$rows) < $perPage;

        return array(
            'data' => $data,
            'done' => $done,
        );
    }

    /**
     * @param string $email_address
     * @param int $page
     * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}|WP_Error
     */
    public static function eraser(string $email_address, int $page = 1) {
        $username = self::getUsernameFromEmail($email_address);
        if ($username === null) {
            return array(
                'items_removed' => false,
                'items_retained' => false,
                'messages' => array(),
                'done' => true,
            );
        }

        $dao = self::resolveLogsRepo();
        $perPage = 100;
        $page = max(1, absint($page));

        try {
            $ids = method_exists($dao, 'getLogsv2IdsForLookupValue')
                ? $dao->getLogsv2IdsForLookupValue($username, $page, $perPage)
                : array();
        } catch (RuntimeException $failure) {
            // allow-silent-catch: return a WP_Error to the eraser and keep SQL details out of the response.
            return self::logReadError();
        }

        if (empty($ids)) {
            return array(
                'items_removed' => false,
                'items_retained' => false,
                'messages' => array(),
                'done' => true,
            );
        }

        $ok = method_exists($dao, 'anonymizeLogsv2RowsByIds')
            ? $dao->anonymizeLogsv2RowsByIds($ids)
            : false;

        $removed = $ok ? true : false;
        $retained = $ok ? false : true;

        return array(
            'items_removed' => $removed,
            'items_retained' => $retained,
            'messages' => $ok ? array() : array(__('Some items could not be anonymized.', '404-solution')),
            'done' => count($ids) < $perPage,
        );
    }

    private static function logReadError(): WP_Error {
        return new WP_Error('abj404_privacy_read_failed', __('Error: Unknown Database Error!', '404-solution'));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Privacy::class);
}
