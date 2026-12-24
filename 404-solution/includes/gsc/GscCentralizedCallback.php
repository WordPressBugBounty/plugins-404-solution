<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Finish a centralized OAuth callback using the token persistence API in both released stores.
 * The callback can load after an update while the token store is still in memory from the previous release.
 */
final class ABJ404_Solution_GscCentralizedCallback {

    /** The one-time signing secret, or an empty string after it expires or is spent. */
    public static function centralizedCallbackSecret(string $nonce): string {
        $key = ABJ404_Solution_GscConfig::centralizedCallbackSecretTransientKey($nonce);
        $secret = ABJ404_Solution_ExpiringKeyStore::get($key);
        return is_string($secret) ? $secret : '';
    }

    /** Return the secret only when this callback spends it. */
    public static function consumeCentralizedCallbackSecret(string $nonce, ?string $expected = null): string {
        $key = ABJ404_Solution_GscConfig::centralizedCallbackSecretTransientKey($nonce);
        $secret = ABJ404_Solution_ExpiringKeyStore::take($key, $expected);
        return is_string($secret) ? $secret : '';
    }

    /** Trade the envelope for tokens over a request made by this site, keeping tokens out of the callback URL. */
    public static function redeemCentralizedTokens(
        ABJ404_Solution_GscOAuthTokenStore $store,
        string $envelope,
        string $nonce,
        string $secret
    ): string {
        $response = ABJ404_Solution_GscHttpPolicy::postTokenRequest(
            ABJ404_Solution_GscConfig::CENTRALIZED_AUTH_URL . '/redeem',
            [
                'headers' => ['Content-Type' => 'application/json'],
                'body' => (string)wp_json_encode([
                    'redeem' => $envelope,
                    'nonce' => $nonce,
                    'callback_signing_secret' => $secret,
                ]),
            ]
        );
        if (is_wp_error($response)) {
            return $response->get_error_message();
        }

        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        $body = is_array($decoded) ? $decoded : [];
        $accessToken = self::payloadString($body['access_token'] ?? null);
        if ($accessToken !== '') {
            $store->storeCentralizedTokens(
                $accessToken,
                self::payloadString($body['refresh_token'] ?? null),
                ABJ404_Solution_ExactInteger::readOr($body['expires_in'] ?? null, 0, 3600)
            );
            return '';
        }
        $reason = self::payloadString($body['error'] ?? null);
        if ($reason !== '') {
            return $reason;
        }
        $httpCode = (int)wp_remote_retrieve_response_code($response);
        return $httpCode === 200 ? __('No access token received from authorization.', '404-solution') : 'HTTP ' . $httpCode;
    }

    /** @param mixed $value */
    private static function payloadString($value): string {
        return is_scalar($value) ? (string)$value : '';
    }
}
