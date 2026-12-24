<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/GscConfig.php';

/**
 * Owns Google Search Console settings, OAuth URLs, token persistence, refresh,
 * revocation, and OAuth error state.
 */
class ABJ404_Solution_GscOAuthTokenStore {

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var bool */
    private $renewalPaused = false;

    /** @param ABJ404_Solution_Logging $logger */
    public function __construct($logger) {
        $this->logger = $logger;
    }
    /** @return array{client_id: string, client_secret: string, site_url: string} */
    public function getSettings(): array {
        $raw = ABJ404_Solution_OptionShapeRead::arrayValue(ABJ404_Solution_GscConfig::OPTION_KEY, array());
        if (!is_array($raw)) {
            $raw = array();
        }
        return array(
            'client_id'     => isset($raw['client_id']) && is_string($raw['client_id']) ? $raw['client_id'] : '',
            'client_secret' => isset($raw['client_secret']) && is_string($raw['client_secret']) ? $raw['client_secret'] : '',
            'site_url'      => isset($raw['site_url']) && is_string($raw['site_url']) ? $raw['site_url'] : home_url('/'),
        );
    }

    /** @param RequestSource $post The POST source of the verified Search Console settings form. */
    public function saveSettings(RequestSource $post): string {
        // Keep URL escapes and let the property validator handle both identifier formats.
        $siteUrl = $post->has('gsc_site_url')
            ? $this->sanitizeSiteUrl($post->text('gsc_site_url') ?? '')
            : null;
        if ($siteUrl === '') {
            // The admin notice renderer recognizes the literal Error: prefix.
            return 'Error: ' . __('Enter a Search Console property as an HTTP or HTTPS URL or as sc-domain:example.com.', '404-solution');
        }

        $clientId     = $post->line('gsc_client_id') ?? '';
        $clientSecret = $post->line('gsc_client_secret') ?? '';

        update_option(ABJ404_Solution_GscConfig::OPTION_KEY, array(
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'site_url'      => $siteUrl ?? home_url('/'),
        ), false);

        $this->clearLastOAuthError();
        return '';
    }

    /** @param string $value The submitted Search Console property identifier. */
    private function sanitizeSiteUrl(string $value): string {
        $siteUrl = trim($value);
        $domainPrefix = 'sc-domain:';
        if (strpos($siteUrl, $domainPrefix) === 0) {
            $hostname = substr($siteUrl, strlen($domainPrefix));
            return filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false ? $siteUrl : '';
        }

        // Check the authority before esc_url_raw() can repair the input.
        if (!preg_match('~\Ahttps?://[^\x00-\x20\x7f/?#<>"]+(?:[/?#]|\z)~i', $siteUrl)
            || !is_string(parse_url($siteUrl, PHP_URL_HOST))) {
            return '';
        }
        return esc_url_raw($siteUrl, array('http', 'https'));
    }

    public function isCentralizedMode(): bool {
        $s = $this->getSettings();
        if ($s['client_id'] !== '' && $s['client_secret'] !== '') {
            return false;
        }
        return true;
    }

    public function isConfigured(): bool {
        if ($this->isCentralizedMode()) {
            return true;
        }
        $s = $this->getSettings();
        return $s['client_id'] !== '' && $s['client_secret'] !== '';
    }

    public function isAuthorized(): bool {
        $token = $this->getStoredToken();
        if ($token === false || !$this->isOpenGrant($token)) {
            return false;
        }
        if ($this->hasExpired($token)) {
            return $this->refreshToken();
        }
        return true;
    }

    /**
     * Whether the record holds an access token Google has not refused.
     * @param array<string, mixed> $token
     */
    private function isOpenGrant(array $token): bool {
        return $this->payloadString($token, 'access_token') !== ''
            && !in_array($this->payloadInt($token, 'http_refusal', 0), ABJ404_Solution_GscHttpPolicy::REFUSAL_HTTP_CODES, true);
    }

    /** @param array<string, mixed> $token */
    private function hasExpired(array $token): bool {
        $expiresAt = $this->payloadInt($token, 'expires_at', 0);
        return $expiresAt > 0 && $expiresAt < ABJ404_Solution_ServiceLocator::clock()->now();
    }

    public function buildAuthUrl(): string {
        if ($this->isCentralizedMode()) {
            $nonce = wp_create_nonce('abj404_gsc_oauth');
            $params = array(
                'site_callback_url' => $this->getCallbackUrl(),
                'nonce'             => $nonce,
                'callback_signing_secret' => $this->createCentralizedCallbackSecret($nonce),
                // Tell the Worker this plugin redeems its tokens at /redeem, so no token travels in a URL.
                'token_delivery'    => 'redeem',
                'scope'             => ABJ404_Solution_GscConfig::SCOPE,
            );
            return ABJ404_Solution_GscConfig::CENTRALIZED_AUTH_URL . '/authorize?' . http_build_query($params);
        }

        $s = $this->getSettings();
        $params = array(
            'client_id'     => $s['client_id'],
            'redirect_uri'  => $this->getCallbackUrl(),
            'response_type' => 'code',
            'scope'         => ABJ404_Solution_GscConfig::SCOPE,
            'access_type'   => 'offline',
            'prompt'        => 'consent',
            'state'         => wp_create_nonce('abj404_gsc_oauth'),
        );
        return ABJ404_Solution_GscConfig::OAUTH_AUTH_URL . '?' . http_build_query($params);
    }
    private function createCentralizedCallbackSecret(string $nonce): string {
        $secret = function_exists('wp_generate_password')
            ? wp_generate_password(64, false, false)
            : bin2hex(random_bytes(32));

        ABJ404_Solution_ExpiringKeyStore::set(
            ABJ404_Solution_GscConfig::centralizedCallbackSecretTransientKey($nonce),
            $secret,
            ABJ404_Solution_GscConfig::CENTRALIZED_CALLBACK_SECRET_TTL
        );

        return $secret;
    }

    public function getCallbackUrl(): string {
        return admin_url('admin-ajax.php?action=abj404_gsc_oauth_callback');
    }

    public function storeCentralizedTokens(string $accessToken, string $refreshToken, int $expiresIn): void {
        $token = array(
            'access_token'  => $accessToken,
            'token_type'    => 'Bearer',
            'expires_at'    => $expiresIn > 0 ? (ABJ404_Solution_ServiceLocator::clock()->now() + $expiresIn - 60) : 0,
            'refresh_token' => $refreshToken,
        );
        update_option(ABJ404_Solution_GscConfig::TOKEN_OPTION_KEY, $token, false);
        $this->clearLastOAuthError();
    }

    public function exchangeCodeForToken(string $code): string {
        if ($this->isCentralizedMode()) {
            return 'Code exchange is not used in centralized mode.';
        }
        $s = $this->getSettings();
        $response = ABJ404_Solution_GscHttpPolicy::postTokenRequest(ABJ404_Solution_GscConfig::OAUTH_TOKEN_URL, array(
            'body' => array(
                'code'          => $code,
                'client_id'     => $s['client_id'],
                'client_secret' => $s['client_secret'],
                'redirect_uri'  => $this->getCallbackUrl(),
                'grant_type'    => 'authorization_code',
            ),
        ));

        if (is_wp_error($response)) {
            return $response->get_error_message();
        }
        $httpCode = (int) wp_remote_retrieve_response_code($response);
        if (in_array($httpCode, ABJ404_Solution_GscHttpPolicy::REFUSAL_HTTP_CODES, true)) {
            return 'HTTP ' . $httpCode;
        }

        $body = $this->decodeJsonObject(wp_remote_retrieve_body($response));
        if ($body === false || $this->payloadString($body, 'access_token') === '') {
            $error = (is_array($body) && isset($body['error_description'])) ? $body['error_description'] : __('OAuth token exchange failed.', '404-solution');
            return is_string($error) ? $error : __('OAuth token exchange failed.', '404-solution');
        }

        $token = array(
            'access_token'  => $this->payloadString($body, 'access_token'),
            'token_type'    => $this->payloadString($body, 'token_type', 'Bearer'),
            'expires_at'    => $this->expiresAtFromBody($body),
            'refresh_token' => $this->payloadString($body, 'refresh_token'),
        );
        update_option(ABJ404_Solution_GscConfig::TOKEN_OPTION_KEY, $token, false);
        $this->clearLastOAuthError();
        return '';
    }

    private function refreshToken(): bool {
        $token = $this->getStoredToken();
        if ($token === false || $this->payloadString($token, 'refresh_token') === '') {
            return false;
        }

        if ($this->isCentralizedMode()) {
            return $this->refreshTokenViaCentralized($token);
        }

        $s = $this->getSettings();
        $response = ABJ404_Solution_GscHttpPolicy::postTokenRequest(ABJ404_Solution_GscConfig::OAUTH_TOKEN_URL, array(
            'body' => array(
                'refresh_token' => $this->payloadString($token, 'refresh_token'),
                'client_id'     => $s['client_id'],
                'client_secret' => $s['client_secret'],
                'grant_type'    => 'refresh_token',
            ),
        ));
        return $this->finishRefresh($token, $response, true);
    }

    /** @param array<string, mixed> $token Current stored token array. */
    private function refreshTokenViaCentralized(array $token): bool {
        $response = ABJ404_Solution_GscHttpPolicy::postTokenRequest(ABJ404_Solution_GscConfig::CENTRALIZED_AUTH_URL . '/refresh', array(
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => (string)wp_json_encode(array(
                'refresh_token' => $this->payloadString($token, 'refresh_token'),
            )),
        ));
        return $this->finishRefresh($token, $response, false);
    }

    /**
     * @param array<string, mixed> $token
     * @param array<string, mixed>|WP_Error $response
     * @param bool $customerOwned Whether the request went directly to Google.
     */
    private function finishRefresh(array $token, $response, bool $customerOwned): bool {
        $accessToken = $this->payloadString($token, 'access_token');
        $httpCode = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $body = is_wp_error($response) ? false : $this->decodeJsonObject(wp_remote_retrieve_body($response));
        $refused = in_array($httpCode, ABJ404_Solution_GscHttpPolicy::REFUSAL_HTTP_CODES, true);
        // The Worker answers 503 only while the developer has paused it.
        $this->renewalPaused = !$customerOwned && $httpCode === 503;

        if (!$refused && $body !== false && $this->payloadString($body, 'access_token') !== '') {
            $this->updateTokenStillHolding($accessToken, array(
                'access_token'     => $this->payloadString($body, 'access_token'),
                'expires_at'       => $this->expiresAtFromBody($body),
                'renewal_failure'  => '',
                'renewal_rejected' => '',
            ));
        } else {
            $failure = ABJ404_Solution_GscRenewalFailure::fromResponse($response, $body === false ? array() : $body);
            $this->logger->warn('GSC access renewal failed: ' . $failure->loggedDetail);
            if ($refused && $customerOwned) {
                $this->recordHttpRefusal($httpCode, $accessToken);
            } else {
                // A centralized 403 or 429 comes from the Worker edge. Later requests may refresh again.
                $field = $failure->grantRejected ? 'renewal_rejected' : 'renewal_failure';
                $this->updateTokenStillHolding($accessToken, array($field => $failure->shownDetail));
            }
        }
        // Another request may have renewed, reconnected, disconnected or halted while Google answered.
        $stored = $this->getStoredToken();
        return $stored !== false && $this->isOpenGrant($stored) && !$this->hasExpired($stored);
    }

    /**
     * The underlying error of a renewal that Google has not ruled on, so the
     * grant still stands; '' when there is none.
     */
    public function getUnansweredRenewalError(): string {
        $token = $this->getStoredToken();
        if ($token === false || !$this->isOpenGrant($token)
            || $this->payloadString($token, 'renewal_rejected') !== '') {
            return '';
        }
        return $this->payloadString($token, 'renewal_failure');
    }

    /** Whether this request's renewal found the sign-in service paused by its operator. */
    public function isRenewalPaused(): bool {
        return $this->renewalPaused;
    }

    /** Halt the connection that received the refusal until a new grant replaces it. */
    public function recordHttpRefusal(int $httpCode, string $accessToken): void {
        $this->updateTokenStillHolding($accessToken, array('http_refusal' => $httpCode));
    }

    /**
     * Change the stored token only while its row still holds the access token this
     * request used. An admin may reconnect or disconnect while a request waits on
     * Google, and get_option() keeps showing this request the older copy, so the
     * row itself decides and the write is conditional on the bytes read from it.
     *
     * @param array<string, int|string> $changes Fields to set on the stored record.
     */
    private function updateTokenStillHolding(string $accessToken, array $changes): void {
        ABJ404_Solution_OptionRowCompareAndSwap::update(array(
            'optionName' => ABJ404_Solution_GscConfig::TOKEN_OPTION_KEY,
            'compute' => function (?string $row) use ($accessToken, $changes): ?string {
                $token = $row === null ? null : maybe_unserialize($row);
                if (!is_array($token)
                    || $this->payloadString($this->normalizeStringKeyedArray($token), 'access_token') !== $accessToken) {
                    return null;
                }
                return serialize(array_merge($token, $changes));
            },
        ));
        // A declined write also leaves this request's cached copy out of date.
        ABJ404_Solution_OptionCacheInvalidator::site(ABJ404_Solution_GscConfig::TOKEN_OPTION_KEY);
    }

    public function revokeAuthorization(): void {
        delete_option(ABJ404_Solution_GscConfig::TOKEN_OPTION_KEY);
        delete_option(ABJ404_Solution_GscConfig::OPTION_KEY);
        delete_transient(ABJ404_Solution_GscConfig::TRANSIENT_KEY);
        delete_transient(ABJ404_Solution_GscConfig::FETCH_PROGRESS_TRANSIENT);
        $this->clearLastOAuthError();
    }

    public function setLastOAuthError(string $message): void {
        update_option(ABJ404_Solution_GscConfig::ERROR_OPTION_KEY, $message, false);
    }

    /** Why the admin has to authorize again, or '' when nothing asks for it. */
    public function getLastOAuthError(): string {
        $token = $this->getStoredToken();
        $httpCode = $token === false ? 0 : $this->payloadInt($token, 'http_refusal', 0);
        if (in_array($httpCode, ABJ404_Solution_GscHttpPolicy::REFUSAL_HTTP_CODES, true)) {
            return 'HTTP ' . $httpCode;
        }
        $v = ABJ404_Solution_OptionShapeRead::scalar(ABJ404_Solution_GscConfig::ERROR_OPTION_KEY, '');
        if (is_string($v) && $v !== '') {
            return $v;
        }
        return $token === false ? '' : $this->payloadString($token, 'renewal_rejected');
    }

    public function clearLastOAuthError(): void {
        delete_option(ABJ404_Solution_GscConfig::ERROR_OPTION_KEY);
    }

    public function getState(): string {
        if (!$this->isConfigured()) {
            return 'not_configured';
        }
        if ($this->isAuthorized() || $this->getUnansweredRenewalError() !== '') {
            return 'connected';
        }
        if ($this->getLastOAuthError() !== '') {
            return 'error';
        }
        return 'configured_not_connected';
    }

    /** @return array<string, mixed>|false */
    private function getStoredToken() {
        $token = ABJ404_Solution_OptionShapeRead::arrayValue(ABJ404_Solution_GscConfig::TOKEN_OPTION_KEY, false);
        if (!is_array($token)) {
            return false;
        }
        return $this->normalizeStringKeyedArray($token);
    }

    /** @return array<string, mixed>|false */
    private function decodeJsonObject(string $json) {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return false;
        }
        return $this->normalizeStringKeyedArray($decoded);
    }

    /**
     * @param array<mixed, mixed> $values
     * @return array<string, mixed>
     */
    private function normalizeStringKeyedArray(array $values): array {
        $normalized = array();
        foreach ($values as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }
        return $normalized;
    }

    /** @param array<string, mixed> $payload */
    private function payloadString(array $payload, string $key, string $default = ''): string {
        $value = $payload[$key] ?? $default;
        return is_scalar($value) ? (string)$value : $default;
    }

    /** @param array<string, mixed> $payload */
    private function payloadInt(array $payload, string $key, int $default): int {
        $value = $payload[$key] ?? null;
        return ABJ404_Solution_ExactInteger::readOr($value, 0, $default);
    }

    /** @param array<string, mixed> $body */
    private function expiresAtFromBody(array $body): int {
        $expiresIn = $this->payloadInt($body, 'expires_in', 0);
        return $expiresIn > 0 ? ABJ404_Solution_ServiceLocator::clock()->now() + $expiresIn - 60 : 0;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_GscOAuthTokenStore::class);
}
