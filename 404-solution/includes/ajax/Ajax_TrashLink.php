<?php


if (!defined('ABSPATH')) {
    exit;
}

/* Funtcions supporting Ajax stuff.  */
class ABJ_404_Solution_Ajax_TrashLink {

    /** Handle trash/restore actions via AJAX.
     * @return void
     */
    static function trashAction(): void {
        $post = ABJ_404_Solution_ServiceLocator::get('ajax_security_gate')->requireAdminWithNonce('abj404_ajaxTrash', '_wpnonce');
        if ($post === null || !ABJ_404_Solution_AjaxRequestContractValidator::requireValidCurrentRequest('ajax-trash-link', $post)) {
            return;
        }

        /** @var ABJ_404_Solution_RedirectsRepositoryInterface $redirectsRepository */
        $redirectsRepository = ABJ_404_Solution_ServiceLocator::get('redirects_repository');
        /** @var ABJ_404_Solution_ViewReadServiceInterface $viewReadService */
        $viewReadService = ABJ_404_Solution_ServiceLocator::get('view_read_service');
        $abj404logic = ABJ_404_Solution_ServiceLocator::get('plugin_logic');
        $abj404view = $GLOBALS['abj404view'] ?? null;
        if ($abj404view === null && class_exists('ABJ_404_Solution_View')) {
            $abj404view = ABJ_404_Solution_ServiceLocator::get('view');
        }

        /** @var ABJ_404_Solution_PluginLogic $abj404logic */

        $idToTrash = ABJ_404_Solution_AjaxAdminEndpointSupport::field($post, 'id');
        $trashAction = ABJ_404_Solution_AjaxAdminEndpointSupport::field($post, 'trash');
        $subpage = ABJ_404_Solution_AjaxAdminEndpointSupport::field($post, 'subpage');
        
        $data = array();
        $data['resultset'] = $redirectsRepository->moveRedirectsToTrash((int)$idToTrash, (int)$trashAction);

        // Return cached tab counts when available. A cache miss schedules the
        // aggregate refresh out of band; it must never block this mutation.
        if ($subpage === 'abj404_captured') {
            $counts = $viewReadService->getCapturedStatusCounts(false);
        } else {
            $counts = $viewReadService->getRedirectStatusCounts(false);
        }
        if (!empty($counts['_incomplete'])) {
            $data['countsIncomplete'] = true;
        } else {
            $data['tabCounts'] = array_values($counts);
        }

        if (empty($data['resultset'])) {
            $data['result'] = "success";

        } else {
            $data['result'] = "fail";
        }

        if ($data['result'] === 'success') {
            wp_send_json_success($data, 200);
        } else {
            $logger = ABJ_404_Solution_ServiceLocator::get('logging');
            if ($logger !== null) {
                $resultsetForLog = is_scalar($data['resultset'])
                    ? (string)$data['resultset']
                    : wp_json_encode($data['resultset']);
                $logger->warn('trashAction failed: id=' . (string)$idToTrash .
                    ', trash=' . (string)$trashAction .
                    ', subpage=' . (string)$subpage .
                    ', dao_resultset=' . (string)$resultsetForLog .
                    '. Returning HTTP 500 to AJAX caller.');
            }
            // The page shows only "message" (as plain text in an alert), so the database's own reason travels in it.
            $reason = is_string($data['resultset']) ? ' ' . $data['resultset'] : '';
            wp_send_json_error(array(
                'message' => __('Error: Unable to move redirect to trash.', '404-solution') . $reason,
                'resultset' => $data['resultset'],
                'result' => 'fail',
            ), 500);
        }
    }
    
}
