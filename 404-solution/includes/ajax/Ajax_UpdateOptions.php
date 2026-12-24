<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestSource;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/AjaxRequestContractValidator.php';

/**
 * AJAX adapter for saving plugin settings.
 */
class ABJ404_Solution_Ajax_UpdateOptions {

    /** @return object */
    private static function getQueryStringHelperService() {
        $service = ABJ404_Solution_Ajax_ServiceResolver::optional('query_string_helper');
        if (is_object($service) && is_callable(array($service, 'decodeComplicatedData'))) {
            return $service;
        }

        $fallback = ABJ404_Solution_ServiceLocator::get('query_string_helper');
        if (is_object($fallback) && is_callable(array($fallback, 'decodeComplicatedData'))) {
            return $fallback;
        }

        throw new \RuntimeException('404 Solution query_string_helper service is unavailable.');
    }

    /**
     * @param object $service
     * @return mixed
     */
    private static function decodeComplicatedDataWithService($service, string $encodedData) {
        $callback = array($service, 'decodeComplicatedData');
        if (!is_callable($callback)) {
            throw new \RuntimeException('404 Solution query_string_helper service cannot decode request payloads.');
        }
        return call_user_func($callback, $encodedData);
    }

    /**
     * Decode the settings payload the form posts as one percent-encoded JSON field.
     *
     * The reader unslashes the field at the boundary: wp_magic_quotes() backslash-escapes the payload before
     * any plugin code sees it, and general.js builds the field with encodeURI(), which percent-encodes " and
     * \\ but leaves ' literal, so every apostrophe a user typed into a settings field arrives as \\'.
     *
     * @return array<mixed, mixed>|null The decoded payload; null when the field is absent or does not decode to an array.
     */
    private static function decodeUpdateOptionsPayload(RequestSource $post) {
        $encoded = $post->literal('encodedData');
        if ($encoded === null) {
            return null;
        }
        $postData = self::decodeComplicatedDataWithService(self::getQueryStringHelperService(), $encoded);
        return is_array($postData) ? $postData : null;
    }

    /**
     * @param array<mixed, mixed> $postData
     * @return string
     */
    private static function nonceFromDecodedPostData(array $postData) {
        $nonce = $postData['nonce'] ?? '';
        return is_string($nonce) ? $nonce : '';
    }

    /**
     * Turn away a settings save that this request cannot hand to its settings class. A request already running when
     * WordPress swaps the plugin files holds the previous release's settings class, which saves the form through
     * updateOptionsFromPOST() and reads the superglobal itself: it has no method for the payload the gate verified, and
     * saving through it would skip the spelling cache and digest schedule upkeep the current class performs. The
     * visitor's next request runs entirely on the new code, so the form is saved from there; nothing was written. The
     * answer is the error JSON the settings page already shows, with its own code so it cannot be mistaken for the
     * settings class refusing a write. Delete with 4.4.2 update support.
     *
     * @return void
     */
    private static function refuseWhileThePluginUpdates() {
        wp_send_json_error(array(
            'message' => __('Settings could not be saved. Reload this page and try again.', '404-solution') . ' [ABJ404_SETTINGS_PLUGIN_UPDATED]',
        ), 409);
    }

    /** @return void */
    public static function updateOptions() {
        /** @var ABJ404_Solution_PluginLogic $abj404logic */
        $abj404logic = ABJ404_Solution_Ajax_ServiceResolver::required('plugin_logic');

        // The nonce travels inside the encoded payload, so the gate asks this reader for it. The payload is read
        // and decoded once, by that reader, and used only after the nonce and the capability verified.
        $postData = null;
        $post = ABJ404_Solution_ServiceLocator::get('ajax_security_gate')->requireAdminWithNonce(
            'abj404UpdateOptions',
            'nonce',
            array('nonce_from' => function (RequestSource $unverified) use (&$postData) {
                $postData = self::decodeUpdateOptionsPayload($unverified);
                return $postData === null ? '' : self::nonceFromDecodedPostData($postData);
            })
        );
        if ($post === null) {
            return; // Refused: the gate has sent the error response.
        }

        if ($postData === null) {
            ABJ404_Solution_AjaxRequestContractValidator::requireValidPayload('ajax-update-options', array());
            return;
        }
        if (!ABJ404_Solution_AjaxRequestContractValidator::requireValidLivePayload('ajax-update-options', $postData)) {
            return;
        }

        // JSON can carry escaped control characters past the envelope reader. Keep tabs and line breaks in
        // the decoded text, normalize the line endings, and leave punctuation for the field policies.
        array_walk_recursive($postData, static function (&$value): void {
            if (is_string($value)) {
                $value = str_replace(array("\r\n", "\r"), "\n", $value);
                $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? $value;
            }
        });

        $settingsUpdate = $abj404logic->settingsUpdate();
        if (!method_exists($settingsUpdate, 'updateOptionsFromPayload')) {
            self::refuseWhileThePluginUpdates();
            return;
        }
        $result = $settingsUpdate->updateOptionsFromPayload($postData);
        if (!is_array($result) || !array_key_exists('success', $result)) {
            $keys = implode(',', array_keys($result));
            wp_send_json_error(array('message' => 'Server error (handler result array missing "success" key; keys present: ' . $keys . ')'), 500);
            return; // @phpstan-ignore deadCode.unreachable
        }

        if (!$result['success']) {
            $statusRaw = array_key_exists('status', $result) ? $result['status'] : 400;
            $status = is_scalar($statusRaw) ? intval($statusRaw) : 400;
            $messageRaw = array_key_exists('message', $result) ? $result['message'] : 'Server error';
            $message = is_scalar($messageRaw) ? (string)$messageRaw : 'Server error';
            wp_send_json_error(array('message' => $message), $status);
            return; // @phpstan-ignore deadCode.unreachable
        }

        $data = array_key_exists('data', $result) ? $result['data'] : array();
        wp_send_json_success($data, 200);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_UpdateOptions::class);
}
