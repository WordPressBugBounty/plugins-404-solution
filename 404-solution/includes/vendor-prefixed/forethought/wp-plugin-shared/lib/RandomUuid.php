<?php
/** Native random boundary for report replay ids. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

use Throwable;

/** @internal */
final class RandomUuid
{
    /** Generate a canonical random version 4 UUID. */
    public static function generate(): string
    {
        try {
            $bytes = random_bytes(16);
        } catch (Throwable $cause) {
            // Built before the throw because WPCS cannot escape a Throwable argument; its text is escaped (docs/exception-escaping.md).
            $failure = new InvalidReport(
                'REPORT_ID_GENERATION_FAILED',
                'id',
                'The report id could not be generated.',
                'Supply a UUID or check the PHP random source.',
                $cause
            );
            throw $failure;
        }
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20)
        );
    }
}
