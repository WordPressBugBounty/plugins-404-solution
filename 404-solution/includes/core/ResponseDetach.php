<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron\AfterResponse;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Reports which SAPI finish function the AJAX diagnostics will invoke, and
 * adapts the shared detacher's result to the same function names.
 *
 * FPM and LiteSpeed both hold the response body in a SAPI-level buffer until
 * the PHP request ends, which includes every `shutdown` callback WordPress and
 * every active plugin registered. Post-response work therefore delays the page
 * the visitor is waiting on unless the response is detached first, and on a
 * buffering SAPI "delays" means the browser shows nothing at all for the
 * duration.
 *
 * The preference order is fastcgi, then litespeed, then neither, as in AfterResponse and
 * Symfony HttpFoundation's Response::send() (symfony/symfony#42293).
 * fastcgi_finish_request() is FPM-only: php-src deliberately disabled the alias
 * under the litespeed SAPI (commit ccf051c3), so on a LiteSpeed/LSAPI host the
 * FPM-only guard is a silent no-op and litespeed_finish_request() is the
 * equivalent. Both flush every response buffer themselves, so nothing here
 * touches the output-buffer stack; tearing down buffers this code does not own
 * is what ABJ404_Solution_OutputBufferDrain exists to avoid.
 *
 * Selection lives here rather than in each caller because a caller that gets
 * the order wrong fails silently on exactly the SAPI it was meant to protect.
 * ABJ404_Solution_AjaxResponseEmitter reads the selection from here and then
 * performs the call itself, because its call is wrapped in checkpoint
 * journaling and a diagnostic A/B skip this adapter has no business knowing
 * about.
 */
class ABJ404_Solution_ResponseDetach {

    /** @var string No SAPI function on this host can detach the response. */
    const FUNCTION_NONE = 'none';

    /**
     * Which SAPI function, if any, can detach the response on this host.
     *
     * @return string One of 'fastcgi_finish_request', 'litespeed_finish_request',
     *                or self::FUNCTION_NONE.
     */
    public static function availableFunction(): string {
        if (PhpRuntime::isFunctionAvailable('fastcgi_finish_request')) {
            return 'fastcgi_finish_request';
        }
        if (PhpRuntime::isFunctionAvailable('litespeed_finish_request')) {
            return 'litespeed_finish_request';
        }
        return self::FUNCTION_NONE;
    }

    /**
     * Deliver the response now, so whatever runs next cannot delay it.
     *
     * @return string The function that finished the response, or self::FUNCTION_NONE.
     */
    public static function detach(): string {
        $result = AfterResponse::detach();
        return $result === self::FUNCTION_NONE ? $result : $result . '_finish_request';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ResponseDetach::class);
}
