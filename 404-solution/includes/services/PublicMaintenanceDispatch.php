<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron\RecoveryEndpoint;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Http;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * The signed loopback request that starts the automatic public maintenance
 * worker, and the check the worker endpoint applies to it.
 *
 * One class owns both halves so the signed string, the site binding and the
 * freshness window cannot drift apart. The sender (MaintenanceDrain, after an
 * ordinary public response) and the verifier (the admin-ajax endpoint that
 * WordPressHookRegistrar wires) are different layers, and neither may depend
 * on the other: this class is the shared contract between them. The request
 * carries no policy and no target; the worker reads its authority exclusively
 * from the saved maintenance pass.
 */
final class ABJ404_Solution_PublicMaintenanceDispatch {
    /** The admin-ajax action the worker endpoint is registered under. */
    public const ACTION = 'abj404_public_maintenance';
    /** A dispatch older (or further in the future) than this many seconds is refused. */
    private const MAX_AGE_SECONDS = 300;
    /** Request headers carrying the dispatch time and signature (server variables HTTP_X_ABJ404_*). */
    private const TIMESTAMP_HEADER = 'X-ABJ404-Timestamp';
    private const SIGNATURE_HEADER = 'X-ABJ404-Signature';

    /**
     * Start the automatic worker without keeping the visitor's connection open.
     *
     * The dispatch time and signature travel as request headers, so the worker endpoint reads them from the
     * server variables; only the admin-ajax routing action is in the body.
     *
     * The shared HTTP adapter sends it, because on cURL WordPress returns a non-blocking request as sent even when
     * the connection was refused; the adapter reads the refusal from the cURL handle, so a loopback that never left
     * is a WP_Error here on every transport and is logged.
     */
    public static function send(): void {
        $timestamp = (string)ABJ404_Solution_ServiceLocator::clock()->now();
        $result = Http::post(admin_url('admin-ajax.php'), array(
            'timeout' => 0.5,
            'blocking' => false,
            'headers' => array(
                self::TIMESTAMP_HEADER => $timestamp,
                self::SIGNATURE_HEADER => RecoveryEndpoint::sign(self::ACTION, $timestamp),
            ),
            'body' => array('action' => self::ACTION),
        ));
        if (is_wp_error($result)) {
            ABJ404_Solution_ServiceLocator::get('logging')->warn('Public maintenance dispatch failed: ' . $result->get_error_code()
                . ': ' . $result->get_error_message());
        }
    }

    /**
     * Whether the current request is a fresh dispatch this site signed for itself.
     *
     * The two header values are read here, each cleaned at the line it is read. The format checks and the HMAC
     * comparison are the authority, so a value that cleaning changed cannot authenticate anything the signature
     * does not cover. WordPress routes the request to the worker endpoint by its action; this check only proves
     * the caller could sign.
     */
    public static function isAuthenticRequest(): bool {
        $server = RequestInput::server();
        $timestamp = $server->line('HTTP_X_ABJ404_TIMESTAMP');
        $signature = $server->line('HTTP_X_ABJ404_SIGNATURE');
        if ($timestamp === null
            || preg_match('/\A[1-9][0-9]{0,18}\z/D', $timestamp) !== 1
            || (string)(int)$timestamp !== $timestamp || $signature === null
            || preg_match('/\A[0-9a-f]{64}\z/D', $signature) !== 1) { return false; }
        if (abs(ABJ404_Solution_ServiceLocator::clock()->now() - (int)$timestamp) > self::MAX_AGE_SECONDS) { return false; }
        return hash_equals(RecoveryEndpoint::sign(self::ACTION, $timestamp), $signature);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PublicMaintenanceDispatch::class);
}
