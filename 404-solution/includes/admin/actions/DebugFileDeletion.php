<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Deletes the debug file and describes the outcome, for the settings save's deleteDebugFile request (whose nonce and
 * capability the AJAX gate already verified).
 *
 * It is a class of its own, not a method on UpdateOptionsHandler, because that handler shipped before the settings
 * save called it directly: a request that began on 4.4.2 keeps that release's handler in memory and would be asked
 * for a method it does not declare. Delete with 4.4.2 update support.
 */
final class ABJ404_Solution_DebugFileDeletion {

    /**
     * @param ABJ404_Solution_Logging $logger
     * @return string Human-readable result message.
     */
    public static function run($logger): string {
        $filepath = $logger->getDebugFilePath();
        // A logger that booted on 4.4.2 and is still in memory while an update replaces the files has no buffer to
        // ask; it has nothing buffered. Delete with 4.4.2 update support.
        $bufferedLines = is_callable(array($logger, 'getBufferedDebugLines')) ? $logger->getBufferedDebugLines() : array();
        if (!file_exists($filepath) && $bufferedLines === array()) {
            /* translators: %s: the path of the debug file. */
            return sprintf(__("Debug file not found. (%s)", '404-solution'), $filepath);
        } else if ($logger->deleteDebugFile()) {
            /* translators: %s: the path of the debug file. */
            return sprintf(__("Debug file(s) deleted. (%s)", '404-solution'), $filepath);
        } else {
            /* translators: %s: the path of the debug file. */
            return sprintf(__("Issue deleting debug file. (%s)", '404-solution'), $filepath);
        }
    }
}
