<?php
/** Signed site-local loopback transport for public recovery. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Cron;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Http;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;
use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

final class RecoveryEndpoint
{
    private const MAX_AGE_SECONDS = 300;
    private const TIMESTAMP_HEADER = 'X-Forethought-Cron-Timestamp';
    private const SIGNATURE_HEADER = 'X-Forethought-Cron-Signature';

    /** Send only the action and the signed time; the endpoint selects work locally. */
    public static function dispatch(string $action): void
    {
        $timestamp = (string) time();
        $response = Http::post(\admin_url('admin-ajax.php'), [
            'timeout' => 0.5,
            'blocking' => false,
            'redirection' => 0,
            'headers' => [self::TIMESTAMP_HEADER => $timestamp, self::SIGNATURE_HEADER => self::sign($action, $timestamp)],
            'body' => ['action' => $action],
        ]);
        if (\is_wp_error($response)) {
            Diagnostic::write(new PackageError('CRON_LOOPBACK_FAILED', (string) $response->get_error_code(),
                'Could not start the cron recovery loopback.', 'Check the WordPress HTTP transport.'));
        }
    }

    /** Check the POST method, exact field shapes, site signature and symmetric freshness window. */
    public static function authentic(string $action): bool
    {
        $server = RequestInput::server();
        $timestamp = $server->line('HTTP_X_FORETHOUGHT_CRON_TIMESTAMP');
        $signature = $server->line('HTTP_X_FORETHOUGHT_CRON_SIGNATURE');
        return RequestInput::method() === 'POST' && $timestamp !== null && $signature !== null
            && preg_match('/^[1-9][0-9]{0,18}$/D', $timestamp) === 1 && (string) (int) $timestamp === $timestamp
            && abs(time() - (int) $timestamp) <= self::MAX_AGE_SECONDS && preg_match('/^[0-9a-f]{64}$/D', $signature) === 1
            && hash_equals(self::sign($action, $timestamp), $signature);
    }

    /** Sign a fixed local action for the current site with WordPress's nonce secret. */
    public static function sign(string $action, string $timestamp): string
    {
        return hash_hmac('sha256', $action . '|' . \get_current_blog_id() . '|' . $timestamp, \wp_salt('nonce'));
    }
}
