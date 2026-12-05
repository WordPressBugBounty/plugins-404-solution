<?php
/** Release whoever is waiting for the response before in-process recovery runs. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Cron;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

final class AfterResponse
{
    /** Finish the response if possible and return fastcgi, litespeed or none. */
    public static function detach(): string
    {
        PhpRuntime::ignoreUserAbort(true);
        if (PhpRuntime::finishFastcgiRequest()) {
            return 'fastcgi';
        }
        return PhpRuntime::finishLitespeedRequest() ? 'litespeed' : 'none';
    }

    /**
     * Answer a request whose whole response is its status, so the caller stops waiting while this script runs on.
     *
     * A SAPI that cannot detach (mod_php, CGI) keeps the connection until the script ends, but a caller that has read
     * the declared zero bytes is done: that is what releases it there.
     */
    public static function acknowledge(int $status): void
    {
        // Buffered output would follow a response already declared empty.
        while (((int) (\ob_get_status()['flags'] ?? 0) & PHP_OUTPUT_HANDLER_REMOVABLE) !== 0) {
            \ob_end_clean();
        }
        if (!\headers_sent()) {
            \status_header($status);
            \header('Content-Length: 0');
            \header('Connection: close');
        }
        if (self::detach() === 'none') {
            \flush();
        }
    }
}
