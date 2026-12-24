<?php
/** Mask absolute filesystem paths in free-form error text. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log;

/** Path-only redaction also used by the crash beacon before autoloading is available. */
final class HostPathRedactor
{
    /** Return null if PCRE cannot safely replace the paths. */
    public static function redact(string $text): ?string
    {
        // Quoted names and open_basedir lists can contain spaces. Bare paths
        // can contain spaces in directory names and end before the surrounding text.
        $pattern = '~
    (?:
        https?://[^\\s\'"<>]+ (*SKIP)(*F)
      | (?<quote>[\'"])\\K (?&root) [^\\r\\n]*? (?=\\k<quote>|\\r?$)
      | (?<=[(:;]) (?&root) [^\\r\\n\'":;()<>]* (?=[:;)]|\\r?$)
      | (?<![\\w./\\\\\\x80-\\xff-]) (?&root) (?:(?&word)(?:\\h+(?&word))*[/\\\\]+)*+ (?&word)?
    )
    (?(DEFINE)
        (?<root> [a-z]:[/\\\\]+ | \\\\{2,}(?:[.?]\\\\+(?:[a-z]:[/\\\\]+)?)? | /+ )
        (?<word> [^\\s:/\\\\\'"<>()\\[\\]{},;]+ )
    )
~imx';

        return preg_replace($pattern, '[path]', $text);
    }
}
