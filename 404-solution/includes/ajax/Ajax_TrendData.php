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
 * AJAX handler for the Trend Analytics endpoint.
 *
 * Returns daily 404/redirect activity for Chart.js charts on the Stats page.
 */
class ABJ404_Solution_Ajax_TrendData {

    /** @return void */
    public static function echoTrendData(): void {
        $post = ABJ404_Solution_ServiceLocator::get('ajax_security_gate')->requireAdminWithNonce('abj404_trendData');
        if ($post === null || !ABJ404_Solution_AjaxRequestContractValidator::requireValidCurrentRequest('ajax-trend-data', $post)) {
            return;
        }

        // Rate limiting: 60 requests per minute.
        if (ABJ404_Solution_Ajax_Php::consumeRateLimit('trend_data', 60, 60)) {
            wp_send_json_error(array('message' => __('Rate limit exceeded. Please try again later.', '404-solution')), 429);
            return; // @phpstan-ignore deadCode.unreachable
        }

        // A submitted value is read as PHP integer semantics ('abc' is 0, '30.7' is 30), and an absent one defaults to 30.
        $submittedDays = RequestInput::query()->line('days');
        $daysRaw = $submittedDays === null ? 30 : intval($submittedDays);
        // Clamp to 1-90.
        $days = max(1, min(90, $daysRaw));

        /** @var ABJ404_Solution_LogsRepositoryInterface $logsRepository */
        $logsRepository = ABJ404_Solution_ServiceLocator::get('logs_repository');
        try {
            wp_send_json_success($logsRepository->getDailyActivityTrend($days), 200);
        } catch (ABJ404_Solution_TrendDataQueryException $failure) {
            // A failed read is a failure, not an empty series: the chart has an
            // error element for it, and the fetch seam records this message.
            $logger = ABJ404_Solution_ServiceLocator::get('logging');
            if (is_object($logger) && method_exists($logger, 'warnCaught')) {
                $logger->warnCaught('Trend data request could not be served.', $failure);
            }
            wp_send_json_error(array(
                'message' => __('Could not load trend data.', '404-solution') . ' (' . $failure->getMessage() . ')',
            ), 500);
        }
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_TrendData::class);
}
