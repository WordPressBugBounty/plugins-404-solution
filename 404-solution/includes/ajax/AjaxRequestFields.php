<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What an AJAX handler needs around its authorization: the verified POST source, its request fields and its
 * log context.
 *
 * Its own class, not members of AjaxAdminEndpointSupport, because a request already running when WordPress
 * replaces the plugin files can hold the released support class, which has none of them.
 */
class ABJ404_Solution_AjaxRequestFields {

    /**
     * The verified POST source out of AjaxAdminEndpointSupport::requireAdminWithNonceOrRespond()'s answer. The 4.4.2
     * support class in memory answers true where the current one hands back that source: such a request is refused,
     * because nothing it may read from was given to it. Delete with 4.4.2 update support.
     *
     * The parameter is `mixed` because the current declaration would make the released answer look impossible.
     *
     * @param mixed $answer
     * @return RequestSource|null The source when authorized, null when the failure envelope was already sent.
     * @throws ABJ404_Solution_AjaxContractViolationException
     */
    public static function source($answer): ?RequestSource {
        if ($answer instanceof RequestSource) {
            return $answer;
        }
        if ($answer === true) {
            ABJ404_Solution_AjaxUpdateWindow::refuse('released-authorization');
        }
        return null;
    }

    /**
     * One request field as a sanitized line of text: the verified POST body first, then the query string,
     * then $default. The handler's own reads all go through the POST source the gate returned.
     */
    public static function field(RequestSource $post, string $name, string $default = ''): string {
        return $post->line($name) ?? RequestInput::query()->line($name) ?? $default;
    }

    /**
     * The context a handler logs a refused request with: only what the transport itself states (the request-ID
     * header, the URL, the user), because nothing in the body is read before the nonce and capability pass.
     *
     * @return array<string, mixed>
     */
    public static function preAuthContext(string $action, string $handlerClass): array {
        $requestId = ABJ404_Solution_AjaxRequestLedger::normalizeId(
            ABJ404_Solution_AjaxRequestLedger::readRequestIdHeader());
        return array(
            'action' => $action,
            'request_id' => $requestId,
            'request_uri' => RequestInput::server()->text('REQUEST_URI') ?? '',
            'user_id' => function_exists('get_current_user_id') ? get_current_user_id() : 0,
            'handler_class' => $handlerClass,
        );
    }

    /**
     * Add the request's own fields to a context that was started before authorization, keeping the response
     * headers and the request-wide context in step with it.
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function extendContext(array $context, array $fields): array {
        $context = array_merge($context, $fields);
        if (!headers_sent() && isset($fields['subpage']) && is_string($fields['subpage']) && $fields['subpage'] !== '') {
            header('X-ABJ404-Subpage: ' . preg_replace('/[\r\n]+/', '', $fields['subpage']));
        }
        $requestWide = isset($GLOBALS['abj404_ajax_context']) && is_array($GLOBALS['abj404_ajax_context'])
            ? $GLOBALS['abj404_ajax_context'] : array();
        $GLOBALS['abj404_ajax_context'] = array_merge($requestWide, $fields);
        return $context;
    }
}
