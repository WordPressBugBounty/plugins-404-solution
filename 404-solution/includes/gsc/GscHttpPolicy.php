<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * How requests to Google identify themselves and which answers mean "stop asking".
 *
 * A class of its own because two classes share these and ABJ404_Solution_GscConfig may already be loaded, without
 * them, in a request that is running while the plugin updates.
 */
final class ABJ404_Solution_GscHttpPolicy {

    public const USER_AGENT = '404-Solution (Google Search Console; +https://wordpress.org/plugins/404-solution/)';

    /** HTTP statuses with which Google refuses the caller, so a retry would only repeat the refusal. */
    public const REFUSAL_HTTP_CODES = [403, 429];

    /**
     * Send a grant exchange, refresh or redemption under the integration's identity.
     * @param array{body: array<string, string>|string, headers?: array<string, string>} $args The grant to send.
     * @return array<string, mixed>|WP_Error
     */
    public static function postTokenRequest(string $url, array $args) {
        $args['user-agent'] = self::USER_AGENT;
        $args['timeout'] = 15;
        return wp_remote_post($url, $args);
    }
}
