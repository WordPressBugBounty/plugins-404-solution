<?php
/** PHP error log boundary for runtime configuration failures. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared;

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

/** @internal */
final class Diagnostic
{
    /**
     * Write one escaped line. Include cause text only when the caller can verify it is safe.
     * @param array{cause?: string, causeCode?: string, causeMessage?: string} $knownCause
     */
    public static function write(PackageError $error, array $knownCause = []): void
    {
        $fields = ['code' => $error->getCode(), 'key' => $error->key];
        $cause = $error->getPrevious();
        if ($cause !== null) {
            $fields['cause'] = get_class($cause);
            $fields['causeCode'] = $cause->getCode();
        }
        // The PHP error log is the final sink.
        PhpRuntime::writeErrorLog('[wp-plugin-shared] ' . json_encode($fields + $knownCause, JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
