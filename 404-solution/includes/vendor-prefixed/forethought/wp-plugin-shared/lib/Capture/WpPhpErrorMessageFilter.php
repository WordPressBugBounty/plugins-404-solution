<?php
/** Preserve the original fatal passed to WordPress recovery-page rendering. */

declare(strict_types=1);

namespace ABJ_404_Solution_Vendor\Forethought\WpPluginShared\Capture;

/** Adapt the 5.2+ recovery filter without changing its response. */
final class WpPhpErrorMessageFilter
{
    /** @param callable(array): void $snapshot Receives the error when the filter fires. */
    public static function register(callable $snapshot): void
    {
        \add_filter('wp_php_error_message', static function ($message, $error = null) use ($snapshot) {
            if (is_array($error)) {
                $snapshot($error);
            }
            return $message;
        }, PHP_INT_MIN, 2);
    }
}
