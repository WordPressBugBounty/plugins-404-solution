<?php
/** The typed failures and failed results of one delivery attempt. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Diagnostic;
use ABJ404_Solution_Vendor\Forethought\WpPluginShared\PackageError;
use Throwable;

/** @internal */
final class AttemptFailure
{
    /** The typed error for one failed step of the sending flow. */
    public static function error(string $code, string $key, string $message, ?Throwable $cause = null): PackageError
    {
        return new PackageError($code, 'sending.' . $key, $message, 'Check the configured sending callbacks and transport.', $cause);
    }

    /** Record a request that received no HTTP response and return its retryable result. */
    public static function result(array $claim, string $code, string $kind, Throwable $cause): AttemptResult
    {
        Diagnostic::write(self::error($code, $kind, 'The report attempt did not receive an HTTP response.', $cause));
        return new AttemptResult(
            0, AttemptResult::RETRYABLE, $claim['attempts'], $claim['request_id'], '', $code, self::causeCode($cause)
        );
    }

    /** The cause's own string code, or an empty string when it carries a numeric one. */
    public static function causeCode(Throwable $cause): string
    {
        $code = $cause->getCode();
        return is_string($code) ? $code : '';
    }
}
