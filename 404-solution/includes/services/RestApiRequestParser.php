<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Parses and validates REST API request parameters for the abj404/v1 routes.
 *
 * This keeps scalar coercion, pagination limits, status filter mapping,
 * redirect-code defaulting, and destination safety in one boundary module
 * instead of scattering request parsing across route callbacks.
 */
final class ABJ404_Solution_RestApiRequestParser {

    /**
     * @param \WP_REST_Request $request
     * @return array{page: int, per_page: int}
     */
    public function pagination($request): array {
        $rawPage    = RestInput::param($request, 'page');
        $rawPerPage = RestInput::param($request, 'per_page');

        return array(
            'page'     => max(1, absint(is_scalar($rawPage) ? $rawPage : 1)),
            'per_page' => min(100, max(1, absint(is_scalar($rawPerPage) ? $rawPerPage : 20))),
        );
    }

    /**
     * @param \WP_REST_Request $request
     * @return array{page: int, per_page: int, status_filter: string, filter_text: string}|WP_Error
     */
    public function redirectsList($request) {
        $pagination = $this->pagination($request);
        $rawStatus  = RestInput::param($request, 'status');
        $rawFilter  = RestInput::param($request, 'filter');
        $status     = sanitize_text_field(is_scalar($rawStatus) ? (string)$rawStatus : '');
        $filter     = sanitize_text_field(is_scalar($rawFilter) ? (string)$rawFilter : '');

        $statusFilter = $this->statusStringToNumericFilter($status);
        if ($statusFilter === null) {
            return new \WP_Error(
                'invalid_status',
                __('Unknown status filter. Valid values are: manual, auto, regex (or omit for all active).', '404-solution'),
                array('status' => 400)
            );
        }

        return array(
            'page'          => $pagination['page'],
            'per_page'      => $pagination['per_page'],
            'status_filter' => $statusFilter,
            'filter_text'   => $filter,
        );
    }

    /**
     * @param \WP_REST_Request $request
     * @return array{from: string, to: string, code: int, regex: bool, query_mode?: string|null}|WP_Error
     */
    public function createRedirect($request) {
        $rawFrom  = RestInput::literal($request, 'from');
        $rawTo    = RestInput::literal($request, 'to');
        $rawCode  = RestInput::param($request, 'code');
        $rawRegex = RestInput::param($request, 'regex');

        $from = trim($rawFrom ?? '');
        $to   = trim($rawTo ?? '');
        if ($from === '') {
            return new \WP_Error('missing_from', __('The "from" URL is required.', '404-solution'), array('status' => 400));
        }
        if ($to === '') {
            return new \WP_Error('missing_to', __('The "to" URL is required.', '404-solution'), array('status' => 400));
        }
        if (!$this->isSafeDestination($to)) {
            return new \WP_Error('invalid_destination', __('The "to" URL must be a relative path or an http/https URL.', '404-solution'), array('status' => 400));
        }

        $code = $this->redirectCode($rawCode);
        if ($code instanceof \WP_Error) { return $code; }
        $mode = $this->queryModeInput($request);
        if ($mode instanceof \WP_Error) { return $mode; }
        return $mode + array(
            'from'  => $from,
            'to'    => $to,
            'code'  => $code,
            'regex' => (bool)$rawRegex,
        );
    }

    /**
     * @param \WP_REST_Request $request
     * @return array{id: int, from: string, to: string, code: int, regex: bool, query_mode?: string|null}|WP_Error
     */
    public function updateRedirect($request) {
        $rawId    = RestInput::param($request, 'id');
        $rawFrom  = RestInput::literal($request, 'from');
        $rawTo    = RestInput::literal($request, 'to');
        $rawCode  = RestInput::param($request, 'code');
        $rawRegex = RestInput::param($request, 'regex');

        $id   = absint(is_scalar($rawId) ? $rawId : 0);
        $from = trim($rawFrom ?? '');
        $to   = trim($rawTo ?? '');

        if ($id <= 0) {
            return new \WP_Error('invalid_id', __('Invalid redirect ID.', '404-solution'), array('status' => 400));
        }
        if ($from === '' || $to === '') {
            return new \WP_Error('missing_params', __('Both "from" and "to" parameters are required.', '404-solution'), array('status' => 400));
        }
        if (!$this->isSafeDestination($to)) {
            return new \WP_Error('invalid_destination', __('The "to" URL must be a relative path or an http/https URL.', '404-solution'), array('status' => 400));
        }

        $code = $this->redirectCode($rawCode);
        if ($code instanceof \WP_Error) { return $code; }
        $mode = $this->queryModeInput($request);
        if ($mode instanceof \WP_Error) { return $mode; }
        return $mode + array(
            'id'    => $id,
            'from'  => $from,
            'to'    => $to,
            'code'  => $code,
            'regex' => (bool)$rawRegex,
        );
    }

    /**
     * @param \WP_REST_Request $request
     * @return array{id: int, to: string, code: int, query_mode?: string|null}|WP_Error
     */
    public function capturedRedirect($request) {
        $rawId   = RestInput::param($request, 'id');
        $rawTo   = RestInput::literal($request, 'to');
        $rawCode = RestInput::param($request, 'code');

        $id = absint(is_scalar($rawId) ? $rawId : 0);
        $to = trim($rawTo ?? '');

        if ($id <= 0) {
            return new \WP_Error('invalid_id', __('Invalid captured 404 ID.', '404-solution'), array('status' => 400));
        }
        if ($to === '') {
            return new \WP_Error('missing_to', __('The "to" URL is required.', '404-solution'), array('status' => 400));
        }
        if (!$this->isSafeDestination($to)) {
            return new \WP_Error('invalid_destination', __('The "to" URL must be a relative path or an http/https URL.', '404-solution'), array('status' => 400));
        }

        $code = $this->redirectCode($rawCode);
        if ($code instanceof \WP_Error) { return $code; }
        $mode = $this->queryModeInput($request);
        if ($mode instanceof \WP_Error) { return $mode; }
        return $mode + array(
            'id'   => $id,
            'to'   => $to,
            'code' => $code,
        );
    }

    /**
     * @param \WP_REST_Request $request
     * @return array{id: int}|WP_Error
     */
    public function redirectId($request) {
        $rawId = RestInput::param($request, 'id');
        $id    = absint(is_scalar($rawId) ? $rawId : 0);

        if ($id <= 0) {
            return new \WP_Error('invalid_id', __('Invalid redirect ID.', '404-solution'), array('status' => 400));
        }

        return array('id' => $id);
    }

    /**
     * @param \WP_REST_Request $request
     * @return array{url: string}|WP_Error
     */
    public function testRedirect($request) {
        $rawUrl = RestInput::literal($request, 'url');
        if ($rawUrl === null) {
            return new \WP_Error('missing_url', __('The "url" parameter is required.', '404-solution'), array('status' => 400));
        }

        return array('url' => trim($rawUrl));
    }

    /**
     * @param string $status
     * @return string|null
     */
    public function statusStringToNumericFilter($status) {
        if ($status === '') {
            return '0';
        }
        switch (strtolower($status)) {
            case 'manual':
                return (string)ABJ404_STATUS_MANUAL;
            case 'auto':
                return (string)ABJ404_STATUS_AUTO;
            case 'regex':
                return (string)ABJ404_STATUS_REGEX;
        }

        return null;
    }

    /**
     * The request's redirect code. An absent code means the permanent redirect; a code the site cannot serve is
     * refused with the policy's own message instead of being rewritten to one the caller did not ask for.
     *
     * @param mixed $rawCode
     * @return int|\WP_Error
     */
    private function redirectCode($rawCode) {
        if ($rawCode === null || $rawCode === '') {
            return 301;
        }
        $code = ABJ404_Solution_RedirectCodePolicy::read($rawCode);
        if ($code === null) {
            return new \WP_Error('invalid_code', ABJ404_Solution_RedirectCodePolicy::refusal($rawCode), array('status' => 400));
        }
        return $code;
    }

    /**
     * @param \WP_REST_Request $request
     * @return array{query_mode?: string|null}|\WP_Error
     */
    private function queryModeInput($request) {
        if (!$request->has_param('query_mode')) { return array(); }
        try {
            return array('query_mode' => ABJ404_Solution_QueryStringHelper::queryMode(RestInput::param($request, 'query_mode')));
        } catch (InvalidArgumentException $e) {
            return new \WP_Error('invalid_query_mode', $e->getMessage(), array('status' => 400));
        }
    }

    private function isSafeDestination(string $to): bool {
        if (strncasecmp($to, 'http://', 7) === 0 || strncasecmp($to, 'https://', 8) === 0) {
            return true;
        }
        if (strpos($to, '//') === 0) {
            return false;
        }

        // The shared scheme rule reads the address as a browser does, so a scheme hidden behind a tab or a
        // control byte, or a "host:port" address, is refused the same as javascript:.
        return ABJ404_Solution_RedirectDestinationScheme::permits($to);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RestApiRequestParser::class);
}
