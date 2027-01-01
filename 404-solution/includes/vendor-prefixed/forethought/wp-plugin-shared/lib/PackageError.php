<?php
/** Common diagnostic data for shared runtime failures. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared;

use RuntimeException;
use Throwable;

/**
 * A failure with a stable string code, context key, hint and optional cause.
 *
 * The key is escaped here. Any other dynamic text is escaped where it is built: see docs/exception-escaping.md.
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
        // Not esc_html(): it can send SQL on the connection whose failure this describes, and it runs plugin filters.
        $this->key = htmlspecialchars($key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
        $this->hint = $hint;
    }
}
