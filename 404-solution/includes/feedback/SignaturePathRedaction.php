<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Log\HostPathRedactor;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Path redaction for an error signature.
 *
 * It is a class of its own because a request that began on 4.4.x can hold the
 * released signature scanner, which has no such method.
 */
// allow-no-test-found: covered through the signature normalizer and the payload schema guard tests.
final class ABJ404_Solution_SignaturePathRedaction {

    /** Keep PHP filenames that distinguish recurring failures, then mask other host paths. */
    public static function redact(string $text): string {
        // Restrict the basename fold to plain POSIX paths at whitespace
        // boundaries. The shared pass handles URLs and other path shapes.
        $text = preg_replace('~(?<!\S)/(?:[A-Za-z0-9_.-]+/)+([A-Za-z0-9_-]+\.php)(?=[\s:),\]]|$)~', '$1', $text)
            ?? $text;
        return HostPathRedactor::redact($text) ?? '[Path redaction failed]';
    }
}
