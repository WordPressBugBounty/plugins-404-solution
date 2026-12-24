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
 * Google Search Console OAuth callback and revocation handler.
 *
 * Supports both custom-credentials flow (code exchange) and centralized
 * flow (Worker has already exchanged tokens).
 */
class ABJ404_Solution_GscOAuthHandler {

    /**
     * AJAX handler: OAuth callback from Google (custom mode) or from the
     * centralized Worker (centralized mode).
     *
     * @return void
     */
    public static function handleCallback() {
        if (!ABJ404_Solution_PluginAdminAccessPolicy::currentUserCanAccessPluginAdmin()) {
            wp_die(esc_html__('Insufficient permissions.', '404-solution'), 403);
        }

        $logger = ABJ404_Solution_ServiceLocator::get('logging');
        $gsc    = new ABJ404_Solution_GoogleSearchConsole($logger);

        $isCentralized = RequestInput::query()->line('abj404_gsc_centralized') === '1';

        if ($isCentralized) {
            // Never returns: every path ends in a redirect or wp_die().
            self::handleCentralizedCallback($gsc);
        }

        $query = RequestInput::query();
        $code  = $query->line('code') ?? '';
        $state = $query->line('state') ?? '';

        if (!wp_verify_nonce($state, 'abj404_gsc_oauth')) {
            wp_die(esc_html__('Security check failed.', '404-solution'), 403);
        }

        if ($code === '') {
            $gsc->oauthStore()->setLastOAuthError(__('Authorization was denied or cancelled.', '404-solution'));
            self::redirectToSettings();
        }

        $error = $gsc->oauthStore()->exchangeCodeForToken($code);

        if ($error !== '') {
            $gsc->oauthStore()->setLastOAuthError($error);
        }
        self::redirectToSettings();
    }

    /**
     * Handle the centralized OAuth callback.
     *
     * @param ABJ404_Solution_GoogleSearchConsole $gsc
     * @return never
     */
    private static function handleCentralizedCallback(ABJ404_Solution_GoogleSearchConsole $gsc): void {
        $query = RequestInput::query();
        $nonce = $query->line('nonce') ?? '';

        if (!wp_verify_nonce($nonce, 'abj404_gsc_oauth')) {
            wp_die(esc_html__('Security check failed.', '404-solution'), 403);
        }

        $envelope = $query->line('abj404_gsc_redeem') ?? '';
        if ($envelope !== '') {
            self::redeemTokens($gsc, $nonce, $envelope);
        }

        // Without an envelope the Worker sends only a signed error. A token
        // in a URL is never stored: the URL is what browser history and the
        // web host's access log record.
        $payload = self::verifiedCentralizedPayload($nonce);

        $error = self::payloadString($payload, 'abj404_gsc_error');
        $gsc->oauthStore()->setLastOAuthError(
            $error !== '' ? $error : __('No access token received from authorization.', '404-solution')
        );
        self::redirectToSettings();
    }

    /**
     * Trade the Worker's redemption envelope for tokens, then leave for the settings page.
     *
     * @param ABJ404_Solution_GoogleSearchConsole $gsc
     * @param string $nonce WordPress OAuth callback nonce.
     * @param string $envelope The `abj404_gsc_redeem` value from the callback URL.
     * @return never
     */
    private static function redeemTokens(ABJ404_Solution_GoogleSearchConsole $gsc, string $nonce, string $envelope): void {
        $store  = $gsc->oauthStore();
        // Spend the secret before the request because Google spends its code on first use.
        $secret = ABJ404_Solution_GscCentralizedCallback::consumeCentralizedCallbackSecret($nonce);
        if ($secret === '') {
            wp_die(esc_html__('Security check failed.', '404-solution'), 403);
        }

        $error = ABJ404_Solution_GscCentralizedCallback::redeemCentralizedTokens($store, $envelope, $nonce, $secret);
        if ($error !== '') {
            $store->setLastOAuthError($error);
        }
        self::redirectToSettings();
    }

    /**
     * Verify and decode the centralized Worker's signed callback payload.
     *
     * @param string $nonce WordPress OAuth callback nonce.
     * @return array<string, mixed>
     */
    private static function verifiedCentralizedPayload(string $nonce): array {
        $query = RequestInput::query();
        $encodedPayload = $query->line('abj404_gsc_payload') ?? '';
        $signature = $query->line('abj404_gsc_signature') ?? '';

        $secret = ABJ404_Solution_GscCentralizedCallback::centralizedCallbackSecret($nonce);

        if ($encodedPayload === '' || $signature === '' || $secret === '') {
            wp_die(esc_html__('Security check failed.', '404-solution'), 403);
        }

        $expectedSignature = hash_hmac('sha256', $encodedPayload, $secret);
        if (!hash_equals($expectedSignature, $signature)) {
            wp_die(esc_html__('Security check failed.', '404-solution'), 403);
        }

        $json = self::base64UrlDecode($encodedPayload);
        if ($json === '') {
            wp_die(esc_html__('Security check failed.', '404-solution'), 403);
        }

        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            wp_die(esc_html__('Security check failed.', '404-solution'), 403);
        }

        $normalizedPayload = array();
        foreach ($payload as $key => $value) {
            if (!is_string($key)) {
                wp_die(esc_html__('Security check failed.', '404-solution'), 403);
            }
            $normalizedPayload[$key] = $value;
        }

        $payloadNonce = $normalizedPayload['nonce'] ?? null;
        if (!is_scalar($payloadNonce) || (string)$payloadNonce !== $nonce) {
            wp_die(esc_html__('Security check failed.', '404-solution'), 403);
        }

        if (ABJ404_Solution_GscCentralizedCallback::consumeCentralizedCallbackSecret($nonce, $secret) === '') {
            wp_die(esc_html__('Security check failed.', '404-solution'), 403);
        }

        return $normalizedPayload;
    }

    private static function base64UrlDecode(string $value): string {
        $padding = strlen($value) % 4;
        if ($padding !== 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return is_string($decoded) ? $decoded : '';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function payloadString(array $payload, string $key): string {
        $value = $payload[$key] ?? '';
        return is_scalar($value) ? sanitize_text_field((string)$value) : '';
    }

    /**
     * AJAX handler: revoke GSC authorization.
     *
     * @return void
     */
    public static function handleRevoke() {
        if (!ABJ404_Solution_PluginAdminAccessPolicy::currentUserCanAccessPluginAdmin() ||
                !check_admin_referer('abj404_gsc_revoke')) {
            wp_die(esc_html__('Security check failed.', '404-solution'), 403);
        }

        $logger = ABJ404_Solution_ServiceLocator::get('logging');
        $gsc    = new ABJ404_Solution_GoogleSearchConsole($logger);
        $gsc->oauthStore()->revokeAuthorization();

        self::redirectToSettings();
    }

    /**
     * Leave the AJAX endpoint for the plugin's settings page.
     *
     * @return never
     */
    private static function redirectToSettings(): void {
        $destination = admin_url('options-general.php?page=' . ABJ404_PP . '&subpage=abj404_options');
        if (is_callable(array('ABJ404_Solution_RedirectLoopGuard', 'permitsDestination'))
            && !ABJ404_Solution_RedirectLoopGuard::permitsDestination($destination)) {
            self::refuseRedirect($destination);
        }
        wp_safe_redirect($destination);
        exit;
    }

    /**
     * Answer an AJAX redirect refusal with the existing loop diagnostic.
     *
     * All callers are registered on admin-ajax actions. Keeping the response
     * as wp_die preserves WordPress's endpoint error shape and avoids the
     * empty `0` body that a bare return produces.
     *
     * @param string $destination Destination that the loop guard refused.
     * @return void
     */
    private static function refuseRedirect(string $destination): void {
        $message = ABJ404_Solution_WPNotices::redirectRefusalMessage($destination);
        // WordPress's status table omits 508, so wp_die alone leaves HTTP 200.
        status_header(508, 'Loop Detected');
        wp_die(esc_html($message), '', array('response' => 508));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_GscOAuthHandler::class);
}
