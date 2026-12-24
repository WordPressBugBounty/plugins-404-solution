<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\UserInitiated;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Shared nonce + admin permission gate for AJAX handlers.
 */
class ABJ404_Solution_AjaxSecurityGate {

    /**
     * Sentinel for a constructor argument that was not supplied. A dependency
     * left at this value is resolved lazily from the service container at use
     * time, instead of being captured at construction. This keeps the gate
     * from holding a stale admin_access_policy / logging reference when those
     * services are (re)registered after the gate is first built. The container
     * caches the gate instance, so a value captured in the constructor would
     * otherwise never reflect a later re-registration.
     */
    const RESOLVE_FROM_CONTAINER = "\0__abj404_resolve_from_container__";

    /** @var object|null|string */
    private $adminAccessPolicy;

    /** @var object|null|string */
    private $logger;

    /**
     * @param object|null|string $adminAccessPolicy Service exposing isPluginAdmin().
     *        Omit (or pass RESOLVE_FROM_CONTAINER) to resolve 'admin_access_policy'
     *        lazily from the container on each authorization.
     * @param object|null|string $logger Service exposing infoMessage()/warn().
     *        Omit to resolve 'logging' lazily from the container.
     */
    public function __construct($adminAccessPolicy = self::RESOLVE_FROM_CONTAINER, $logger = self::RESOLVE_FROM_CONTAINER) {
        $this->adminAccessPolicy = $adminAccessPolicy;
        $this->logger = $logger;
    }

    /**
     * Resolve the admin-access policy, honoring an explicitly injected value
     * (including an explicit null, which means "no policy") and otherwise
     * pulling the current 'admin_access_policy' service from the container.
     *
     * @return object|null
     */
    protected function getAdminAccessPolicy() {
        $policy = $this->adminAccessPolicy;
        if (is_string($policy)) {
            // Either the resolve-from-container sentinel or, defensively, any
            // other raw string (never a valid policy): resolve from the
            // container in both cases.
            return ABJ404_Solution_ServiceLocator::optional('admin_access_policy');
        }
        return $policy;
    }

    /**
     * Resolve the logger, honoring an explicitly injected value and otherwise
     * pulling the current 'logging' service from the container.
     *
     * @return object|null
     */
    protected function getLogger() {
        $logger = $this->logger;
        if (is_string($logger)) {
            // Either the resolve-from-container sentinel or, defensively, any
            // other raw string (never a valid logger): resolve from the
            // container in both cases.
            return ABJ404_Solution_ServiceLocator::optional('logging');
        }
        return $logger;
    }

    /**
     * Verify nonce and admin permissions. Sends JSON error and terminates on failure.
     *
     * Returns the POST source of the verified request: a handler takes its fields from that value and never
     * calls RequestInput::post() itself, so a POST field is only readable after a nonce has verified.
     *
     * @param string $action The nonce action string.
     * @param string $nonceParam The POST/GET parameter name holding the nonce.
     * @param array<string, mixed> $options Optional nonce_from reader (see authorizeAdminWithNonce()).
     * @return RequestSource|null The verified POST source, or null when the request was refused and the error response has been sent.
     */
    public function requireAdminWithNonce(string $action, string $nonceParam = 'nonce', array $options = array()): ?RequestSource {
        $options['nonce_param'] = $nonceParam;
        $result = $this->authorizeAdminWithNonce($action, $options);
        if ($result['ok']) {
            return $result['post'];
        }

        wp_send_json_error(array('message' => $result['message']), $result['status']);
        return null; // @phpstan-ignore deadCode.unreachable (reached only when the JSON responder is replaced; the live one ends the request)
    }

    /**
     * Verify nonce and capability. Sends JSON error and terminates on failure.
     *
     * @param string $action The nonce action string.
     * @param string $capability Required WordPress capability.
     * @param string $nonceParam The POST/GET parameter name holding the nonce.
     * @param array<string, mixed> $options Optional nonce_from reader (see authorizeAdminWithNonce()).
     * @return RequestSource|null The verified POST source, or null when the request was refused and the error response has been sent.
     */
    public function requireCapabilityWithNonce(
        string $action,
        string $capability,
        string $nonceParam = 'nonce',
        array $options = array()
    ): ?RequestSource {
        $options['capability'] = $capability;
        $options['nonce_param'] = $nonceParam;
        $result = $this->authorizeAdminWithNonce($action, $options);
        if ($result['ok']) {
            return $result['post'];
        }

        wp_send_json_error(array('message' => $result['message']), $result['status']);
        return null; // @phpstan-ignore deadCode.unreachable (reached only when the JSON responder is replaced; the live one ends the request)
    }

    /**
     * Return a shared authorization decision without emitting the response.
     * Callers with non-standard transports (diagnostic envelopes, Select2
     * result arrays) use this to keep the same nonce/capability contract.
     *
     * @param string $action The nonce action string.
     * @param array<string, mixed> $options Supports nonce_param, capability and nonce_from: a callable taking the
     *        request's POST source and returning the nonce string, for a request that carries its nonce inside an
     *        encoded payload (it receives the source before the nonce is verified, so it may only read the nonce).
     * @return array{ok: bool, code: string, message: string, status: int, is_plugin_admin: bool, post: RequestSource|null}
     *         `post` is the POST source of the request whose nonce verified, set only when `ok`.
     */
    public function authorizeAdminWithNonce(string $action, array $options = array()): array {
        $post = $this->verifyNonce($action, $options);
        if ($post === null) {
            return $this->failure('invalid_nonce', __('Invalid security token', '404-solution'), 403);
        }

        $capability = isset($options['capability']) && is_string($options['capability'])
            ? $options['capability'] : '';
        $isAuthorized = $capability !== ''
            ? $this->currentUserCan($action, $capability)
            : $this->isPluginAdmin($action);

        if (!$isAuthorized) {
            $message = $capability !== ''
                ? __('Unauthorized: Insufficient permissions', '404-solution')
                : __('Unauthorized', '404-solution');
            return $this->failure('unauthorized', $message, 403);
        }

        $this->logAuthorizedAction($action);
        return array(
            'ok' => true,
            'code' => 'ok',
            'message' => '',
            'status' => 200,
            'is_plugin_admin' => $capability === '',
            'post' => $post,
        );
    }

    /**
     * The POST source of the current request when its nonce verifies for the action, null otherwise.
     * Checks the nonce only: no capability, no response. Handlers that must read a few request fields
     * before they authorize (diagnostics for a refused request) read through this and fall back to the
     * query string, which is read-only by contract.
     */
    public function verifiedPost(string $action, string $nonceParam = 'nonce'): ?RequestSource {
        return $this->verifyNonce($action, array('nonce_param' => $nonceParam));
    }

    /**
     * Prove a user-initiated act with the AJAX nonce of the current request.
     * The caller must first pass authorizeAdminWithNonce() for this action.
     */
    public function proveReportAct(string $action, string $capability): UserInitiated {
        $nonce = RequestInput::post()->line('nonce') ?? RequestInput::query()->line('nonce') ?? '';
        return UserInitiated::fromNonce($nonce, $action, $capability);
    }

    /**
     * Read the request's nonce and verify it for the action, in one place: the POST source is taken here, next
     * to the check that makes it safe to read, and goes to the caller only when the nonce verified.
     *
     * @param array<string, mixed> $options Supports nonce_param and nonce_from.
     * @return RequestSource|null The POST source of a request whose nonce verified; null when it did not.
     */
    private function verifyNonce(string $action, array $options): ?RequestSource {
        $post = RequestInput::post();
        $nonceParam = isset($options['nonce_param']) && is_string($options['nonce_param'])
            ? $options['nonce_param'] : 'nonce';
        if (isset($options['nonce_from']) && is_callable($options['nonce_from'])) {
            // The caller reads the nonce out of its own payload, through the source it is handed.
            $fromPayload = call_user_func($options['nonce_from'], $post);
            $nonce = is_string($fromPayload) ? sanitize_text_field($fromPayload) : '';
        } else {
            // POST wins over GET, as it does for every other field.
            $nonce = $post->line($nonceParam) ?? RequestInput::query()->line($nonceParam) ?? '';
        }

        if (function_exists('wp_verify_nonce')) {
            return wp_verify_nonce($nonce, $action) ? $post : null;
        }
        if (function_exists('check_ajax_referer')) {
            return check_ajax_referer($action, $nonceParam, false) !== false ? $post : null;
        }
        return null;
    }

    /**
     * @return array{ok: false, code: string, message: string, status: int, is_plugin_admin: false, post: null}
     */
    private function failure(string $code, string $message, int $status): array {
        return array(
            'ok' => false,
            'code' => $code,
            'message' => $message,
            'status' => $status,
            'is_plugin_admin' => false,
            'post' => null,
        );
    }

    private function currentUserCan(string $action, string $capability): bool {
        try {
            return function_exists('current_user_can') && current_user_can($capability);
        } catch (\Throwable $e) {
            $this->warn('AJAX authorization failed for ' . $action .
                ' while checking capability ' . $capability .
                ' (code ' . $e->getCode() . '): ' . $e->getMessage());
            return false;
        }
    }

    private function isPluginAdmin(string $action): bool {
        $adminAccessPolicy = $this->getAdminAccessPolicy();

        if (!is_object($adminAccessPolicy)) {
            $this->warn('AJAX authorization failed for ' . $action .
                ' because admin_access_policy service is unavailable.');
            return false;
        }

        try {
            if (method_exists($adminAccessPolicy, 'isPluginAdmin')) {
                return (bool)$adminAccessPolicy->isPluginAdmin();
            }
            $this->warn('AJAX authorization failed for ' . $action .
                ' because admin_access_policy service has no admin-check method.');
            return false;
        } catch (\Throwable $e) {
            $this->warn('AJAX authorization failed for ' . $action .
                ' (code ' . $e->getCode() . '): ' . $e->getMessage());
            return false;
        }
    }

    protected function logAuthorizedAction(string $action): void {
        try {
            ABJ404_Solution_AuthorizationLogTracer::trace(function () use ($action): void {
                $logger = $this->getLogger();
                if (!is_object($logger) || !method_exists($logger, 'infoMessage')) {
                    throw new RuntimeException('logging service is unavailable');
                }
                $logger->infoMessage('AJAX authorized: ' . $action);
            });
        } catch (\Throwable $e) {
            $this->warn('AJAX authorization logging failed for ' . $action .
                ' (code ' . $e->getCode() . '): ' . $e->getMessage());
        }
    }

    private function warn(string $message): void {
        $logger = $this->getLogger();
        if (is_object($logger) && method_exists($logger, 'warn')) {
            $logger->warn($message);
            return;
        }

        if (is_object($logger) && method_exists($logger, 'errorMessage')) {
            $logger->errorMessage($message);
            return;
        }

        abj404_logPhpFallback('service-resolution-fallback', $message);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AjaxSecurityGate::class);
}
