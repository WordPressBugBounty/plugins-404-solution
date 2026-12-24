<?php
/** Adapt 404 Solution's site identity to the outbox's Bearer recovery. */

declare(strict_types=1);

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending\BearerTokenInterface;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending\SignedRequest;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

final class ABJ404_Solution_SiteBearerToken implements BearerTokenInterface {

    /** Read live storage so a concurrent rotation can satisfy a refused attempt. */
    public function stored(): string {
        $row = ABJ404_Solution_OptionRowCompareAndSwap::readResult(ABJ404_Solution_FeedbackSiteTokenStore::TOKEN_OPTION);
        if ($row['status'] === 'failed') {
            throw new PackageError(
                'site_token_read_failed', 'sending.bearer',
                'The site token row could not be read.', 'Check database availability before assigning a new identity.'
            );
        }
        if ($row['status'] === 'absent') {
            return '';
        }
        // The token store a request that began before an update holds cannot judge the stored token. Saying "no token"
        // would register a second identity, so this report waits for a request that runs on the new files.
        if (!method_exists(ABJ404_Solution_FeedbackSiteTokenStore::class, 'validateStoredToken')) { // @phpstan-ignore function.alreadyNarrowedType (the released class can be in memory)
            throw new PackageError(
                'site_token_read_failed', 'sending.bearer',
                'The site token store predates a plugin update.', 'Retry on the next request.'
            );
        }
        return ABJ404_Solution_FeedbackSiteTokenStore::validateStoredToken($row['value']);
    }

    /** Build registration from the actual report, including only a carried site URL. */
    public function registration(string $reportUrl, string $json): SignedRequest {
        $default = ABJ404_Solution_FeedbackEndpointPolicy::relatedUrl($reportUrl, '/api/v1/register');
        $filtered = apply_filters('abj404_register_endpoint', $default);
        $endpoint = ABJ404_Solution_FeedbackEndpointPolicy::isHttpUrl($filtered) ? $filtered : $default;
        if ($endpoint !== $filtered) {
            ABJ404_Solution_FeedbackTransportLog::log('warn',
                'abj404_transport: abj404_register_endpoint filter returned an invalid value; using default. got='
                . gettype($filtered));
        }
        $payload = json_decode($json, true);
        $siteUrl = is_array($payload) ? ($payload['site_url'] ?? null) : null;
        $body = new stdClass();
        if (is_string($siteUrl) && $siteUrl !== '' && strlen($siteUrl) <= 255) {
            $body->site_url = $siteUrl;
        }
        $encoded = wp_json_encode($body);
        if (!is_string($encoded)) {
            throw new PackageError(
                'registration_json_encode_failed', 'sending.bearer.registration',
                'The registration JSON could not be encoded.', 'Check the site URL in the prepared report.'
            );
        }
        return new SignedRequest($endpoint, [
            'Content-Type' => 'application/json',
            'User-Agent' => ABJ404_Solution_BearerGzipSigner::USER_AGENT,
        ], $encoded);
    }

    /** Use a valid returned token even when its persistence or recovery notice fails. */
    public function registered(AttemptResult $response, bool $replacing): string {
        if ($response->status < 200 || $response->status >= 300) {
            $code = $response->status > 0 ? 'http_' . $response->status : 'registration_transport_failed';
            ABJ404_Solution_FeedbackTransportLog::log(
                'warn', 'abj404_transport: registration failed (' . $code . '); sending report without token'
            );
            return '';
        }
        $decoded = json_decode($response->body, true);
        $token = is_array($decoded) ? ($decoded['token'] ?? null) : null;
        if (!is_string($token) || !ABJ404_Solution_FeedbackSiteTokenStore::isValidToken($token)) {
            ABJ404_Solution_FeedbackTransportLog::log(
                'warn', 'abj404_transport: registration returned malformed token (registration_token_invalid)'
            );
            return '';
        }

        ABJ404_Solution_FeedbackSiteTokenStore::persistToken($token);
        if ($replacing) {
            try {
                ABJ404_Solution_FeedbackSiteTokenStore::recordIdentityRecoveryNotice();
            } catch (Throwable $cause) {
                ABJ404_Solution_FeedbackTransportLog::log(
                    'warn', 'abj404_transport: identity recovery notice failed (identity_recovery_notice_failed)'
                );
            }
        }
        return $token;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SiteBearerToken::class);
}
