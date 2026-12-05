<?php
/** Common diagnostic data for shared runtime failures. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

use RuntimeException;
use Throwable;

/**
 * A failure with a stable string code, context key, hint and optional cause.
 *
 * Throw sites escape their dynamic text so the release gate's EscapeOutput sniff passes: see docs/exception-escaping.md.
 */
class PackageError extends RuntimeException
{
    /** The configuration key, field or operation that failed. */
    public string $key;

    /** Action a developer can take to resolve the failure. */
    public string $hint;

    /**
     * Record the cause as the exception's previous throwable.
     *
     * The stable package code is available through getCode().
     */
    public function __construct(string $code, string $key, string $message, string $hint, ?Throwable $cause = null)
    {
        parent::__construct($message, 0, $cause);
        $this->code = $code;
        $this->key = $key;
        $this->hint = $hint;
    }
}
