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
 * AJAX adapter for log URL autocomplete.
 */
class ABJ404_Solution_Ajax_ViewLogs {

    /** @return void */
    public static function echoViewLogsFor() {
        /** @var ABJ404_Solution_LogsRepository $logsRepository */
        $logsRepository = ABJ404_Solution_Ajax_ServiceResolver::required('logs_repository');
        /** @var ABJ404_Solution_Functions $f */
        $f = ABJ404_Solution_Ajax_ServiceResolver::required('functions');
        $feedback = new ABJ404_Solution_Ajax_SearchFeedback();

        $authResult = ABJ404_Solution_ServiceLocator::get('ajax_security_gate')->authorizeAdminWithNonce('abj404_ajax');
        if (!$authResult['ok']) {
            self::sendJson(ABJ404_Solution_Ajax_SearchFeedback::autocompleteErrorItem($authResult['message']), 200);
            return;
        }

        if (ABJ404_Solution_Ajax_Php::consumeRateLimit('view_logs', 100, 60)) {
            self::sendJson(ABJ404_Solution_Ajax_SearchFeedback::autocompleteErrorItem(__('Rate limit exceeded. Please try again later.', '404-solution')), 200);
            return;
        }

        $term = $f->strtolower(RequestInput::query()->line('term') ?? '');
        $term = substr($term, 0, 100);

        self::sendJson(self::autocompletePayload($logsRepository, $feedback, $term), 200);
    }

    /**
     * The autocomplete items for a log URL term, or the single error item that
     * tells the admin why the lookup failed. A failed read is surfaced in the
     * dropdown with the failure's own message, never an empty list that would
     * read as "no matches". The query executor has already logged the failure.
     *
     * @param ABJ404_Solution_LogsRepository $logsRepository
     * @param ABJ404_Solution_Ajax_SearchFeedback $feedback
     * @param string $term
     * @return array<int, array<string, mixed>>
     */
    private static function autocompletePayload($logsRepository, $feedback, $term) {
        $suggestion = array();
        $suggestion['label'] = __('(Show All Logs)', '404-solution');
        $suggestion['category'] = 'Special';
        $suggestion['value'] = 0;
        $specialSuggestion = array();
        $specialSuggestion[] = $suggestion;

        try {
            $rows = $logsRepository->getLogsIDandURLLike(
                $term,
                ABJ404_MAX_AJAX_DROPDOWN_SIZE,
                ABJ404_Solution_AdminTableResponseParts::queryBudgetOptions()
            );
        } catch (ABJ404_Solution_ViewQueryFailureException $failure) {
            return ABJ404_Solution_Ajax_SearchFeedback::autocompleteErrorItem($failure->getMessage());
        }
        $results = self::formatLogResults($rows);
        $suggestions = $feedback->provideSearchFeedback($results, $term);
        return array_merge($specialSuggestion, $suggestions);
    }

    /**
     * One suggestion per URL. The rows are the log rows flagged min_log_id, normally one per URL; a URL with two
     * flagged rows (two requests logged at the same instant, an interrupted delete) is listed once, by its
     * lowest id (the rows arrive ordered by URL, then id).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, string>>
     */
    public static function formatLogResults($rows) {
        $suggestions = array();
        $listed = array();

        foreach ($rows as $row) {
            $reqUrl = isset($row['requested_url']) ? $row['requested_url'] : '';
            $logsId = isset($row['logsid']) ? $row['logsid'] : '';
            $suggestion = array();
            $suggestion['label'] = is_scalar($reqUrl) ? (string)$reqUrl : '';
            if (isset($listed[$suggestion['label']])) {
                continue;
            }
            $listed[$suggestion['label']] = true;
            $suggestion['category'] = 'Normal';
            $suggestion['value'] = is_scalar($logsId) ? (string)$logsId : '';

            $suggestions[] = $suggestion;
        }

        return $suggestions;
    }

    /**
     * @param mixed $payload
     * @param int $status
     * @return void
     */
    private static function sendJson($payload, $status = 200) {
        ABJ404_Solution_Ajax_Php::sendJson($payload, $status);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_ViewLogs::class);
}
