<?php
/** Resolve this attempt's route and observe its classified delivery result. */

declare(strict_types=1);

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Report;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending\AttemptHooksInterface;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

final class ABJ404_Solution_SiteIdentityHooks implements AttemptHooksInterface {

    private ABJ404_Solution_BearerGzipSigner $signer;

    /** Share the current attempt's endpoint with the pure signer. */
    public function __construct(ABJ404_Solution_BearerGzipSigner $signer) {
        $this->signer = $signer;
    }

    /** Resolve filters after admission, before signing or reading a token. */
    public function before(string $kind): void {
        $endpoint = null;
        try {
            $endpoint = ABJ404_Solution_FeedbackEndpointPolicy::reportUrl();
        } finally {
            // A failing filter can itself run another attempt. Clear even the
            // endpoint that a nested attempt left in the signer.
            $this->signer->setEndpoint($endpoint);
        }
    }

    /** Observe the final response after Bearer recovery and the live consent check. */
    public function after(string $kind, AttemptResult $result, ?Report $firstBlocking): void {
        try {
            if ($firstBlocking !== null && $result->outcome !== AttemptResult::SUCCESS
                && in_array($kind, [Report::KIND_ERROR, Report::KIND_SURVEY, Report::KIND_SUPPORT], true)
                && ($firstBlocking->context['legacy_import'] ?? false) !== true) {
                ABJ404_Solution_FeedbackDeliveryOutcome::record($firstBlocking->id, false);
                $payloadJson = (new ABJ404_Solution_FeedbackPayloadProjector())->projectJson($firstBlocking);
                $confirmed = ABJ404_Solution_FeedbackEmailFallback::send(
                    $payloadJson, ABJ404_Solution_FeedbackPayloadProjector::WIRE_TYPES[$kind]
                );
                ABJ404_Solution_FeedbackDeliveryOutcome::record($firstBlocking->id, $confirmed);
            }
        } finally {
            if ($result->outcome === AttemptResult::SUCCESS) {
                $this->persistRotationToken($result->body);
            }
        }
    }

    private function persistRotationToken(string $body): void {
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !is_array($decoded['rotation'] ?? null)
            || !array_key_exists('token', $decoded['rotation'])) {
            return;
        }
        $token = $decoded['rotation']['token'];
        if (!is_string($token) || !ABJ404_Solution_FeedbackSiteTokenStore::isValidToken($token)) {
            ABJ404_Solution_FeedbackTransportLog::log(
                'warn', 'abj404_transport: rotation token was malformed (rotation_token_invalid)'
            );
            return;
        }
        ABJ404_Solution_FeedbackSiteTokenStore::persistToken($token);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SiteIdentityHooks::class);
}
