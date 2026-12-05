<?php
/** Failure boundary for the redactor's regular expression engine. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Log;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\PackageError;

/** @internal */
final class RedactionError extends PackageError
{
    /** Require a successful replacement before any bytes may reach storage. */
    public static function checked(?string $result): string
    {
        if ($result === null) {
            throw self::patternFailure();
        }
        return $result;
    }

    /** Preserve the failed PCRE operation's diagnostic code. */
    public static function patternFailure(): self
    {
        return new self(
            'LOG_REDACTION_PATTERN_FAILED',
            'pcre.' . preg_last_error(),
            'A log redaction pattern could not complete.',
            'Check the PHP PCRE limits.'
        );
    }
}
