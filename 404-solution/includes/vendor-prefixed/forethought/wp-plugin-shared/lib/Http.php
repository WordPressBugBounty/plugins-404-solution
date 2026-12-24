<?php
/** WordPress HTTP boundary shared by report delivery and local cron dispatch. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared;

/** @internal */
final class Http
{
    /**
     * Post through WordPress. A non-blocking request that never left this host returns a WP_Error on every transport.
     *
     * WordPress reports a non-blocking request that could not be sent only on the streams transport. On cURL, Requests
     * returns before its own error check (`Transport\Curl::process_response`, WordPress 5.0 through 7.1.5), so a refused
     * connection would look like a sent request. The cURL handle's own result is read while the handle is still open.
     *
     * @return array|\WP_Error The response observed by WordPress.
     */
    public static function post(string $url, array $options)
    {
        if (($options['blocking'] ?? true) !== false) {
            return \wp_remote_post($url, $options);
        }
        $handle = null;
        $unsent = null;
        // WordPress hands each cURL request's handle, arguments and URL to `http_api_curl` just before it sends it.
        $capture = static function ($curl, $arguments = [], $target = '') use (&$handle, $url): void {
            $handle = $target === $url ? $curl : null;
        };
        // Requests closes the handle when its transport is released, so the result is read right after curl_exec.
        $observe = static function () use (&$handle, &$unsent): void {
            if ($handle !== null) {
                $unsent = self::unsentCurlRequest($handle);
                $handle = null;
            }
        };
        \add_action('http_api_curl', $capture, PHP_INT_MAX, 3);
        \add_action('requests-curl.after_send', $observe, PHP_INT_MAX, 0);
        try {
            $response = \wp_remote_post($url, $options);
        } finally {
            \remove_action('http_api_curl', $capture, PHP_INT_MAX);
            \remove_action('requests-curl.after_send', $observe, PHP_INT_MAX);
        }
        return $unsent !== null && !\is_wp_error($response) ? $unsent : $response;
    }

    /**
     * The error for a cURL request that failed before any of it was sent, or null when the request went out.
     *
     * A cURL error with no request bytes sent means the connection was never made: refused (CURLE_COULDNT_CONNECT, 7),
     * no such host (6), a connect timeout or a TLS handshake failure. A timeout after the request was sent
     * (CURLE_OPERATION_TIMEDOUT, 28) means the receiver got it and is still answering. libcurl 8.7 reports no request
     * bytes for a transfer it gave up on, so a timeout also counts as sent once the pre-transfer time is set, which
     * happens only after the connection and any TLS handshake are complete.
     *
     * @param resource|\CurlHandle $handle
     */
    private static function unsentCurlRequest($handle): ?\WP_Error
    {
        // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_errno,WordPress.WP.AlternativeFunctions.curl_curl_getinfo,WordPress.WP.AlternativeFunctions.curl_curl_error -- reads WordPress's own cURL handle inside http_api_curl, because Requests returns before checking it for a non-blocking post and offers no other way to learn whether any request bytes went out
        $code = \curl_errno($handle);
        $requestBytes = \curl_getinfo($handle, CURLINFO_REQUEST_SIZE);
        $pretransfer = \curl_getinfo($handle, CURLINFO_PRETRANSFER_TIME);
        $message = \curl_error($handle);
        // phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_errno,WordPress.WP.AlternativeFunctions.curl_curl_getinfo,WordPress.WP.AlternativeFunctions.curl_curl_error
        if ($code === 0 || $requestBytes > 0 || ($code === CURLE_OPERATION_TIMEDOUT && $pretransfer > 0)) {
            return null;
        }
        // The same code and message shape WordPress gives a cURL failure on a blocking request.
        return new \WP_Error('http_request_failed', sprintf('cURL error %d: %s', $code, $message));
    }
}
