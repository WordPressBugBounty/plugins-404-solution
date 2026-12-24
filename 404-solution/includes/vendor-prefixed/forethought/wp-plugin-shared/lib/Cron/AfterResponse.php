<?php
/** Release whoever is waiting for the response before in-process recovery runs. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Cron;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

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
     *
     * This opens no output buffer, so it closes none: a buffer open here belongs to whichever component opened it,
     * and its level and handler stay as that component left them. Whatever such a buffer holds follows the declared
     * empty response, and the caller has already stopped reading by then. fastcgi_finish_request() itself ends every
     * buffer as PHP does at the end of any request, which no caller of this class can prevent.
     */
    public static function acknowledge(int $status): void
    {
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
