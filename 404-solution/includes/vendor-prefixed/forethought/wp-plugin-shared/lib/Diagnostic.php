<?php
/** PHP error log boundary for runtime configuration failures. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared;

use ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

/** @internal */
final class Diagnostic
{
    /** Write a single escaped line without logging configuration values or cause messages. */
    public static function write(PackageError $error): void
    {
        $fields = ['code' => $error->getCode(), 'key' => $error->key];
        $cause = $error->getPrevious();
        if ($cause !== null) {
            $fields['cause'] = get_class($cause);
            $fields['causeCode'] = $cause->getCode();
        }
        // The PHP error log is the final sink.
        PhpRuntime::writeErrorLog('[wp-plugin-shared] ' . json_encode($fields, JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
