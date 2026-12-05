<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Formats and persists fatal-error diagnostics without leaking sensitive SQL values.
 */
class ABJ_404_Solution_ErrorDiagnosticsReporter {

    /**
     * @param mixed $value
     * @return string
     */
    public function safeJsonEncode($value): string {
        $encoded = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($encoded === false) {
            return '(json_encode failed) ' . print_r($value, true);
        }
        return $encoded;
    }

    /**
     * @param mixed $sql
     * @return string
     */
    public function redactSqlShape($sql): string {
        if (!is_string($sql) || $sql === '') {
            return '';
        }

        $out = $sql;
        $out = preg_replace("~'(?:\\\\'|''|[^'])*'~", "?", $out) ?? $out;
        $out = preg_replace('~"(?:\\\\"|""|[^"])*"~', "?", $out) ?? $out;
        $out = preg_replace('~\\b0x[0-9A-Fa-f]+\\b~', '?', $out) ?? $out;
        $out = preg_replace('~\\b\\d+(?:\\.\\d+)?\\b~', '?', $out) ?? $out;
        $out = preg_replace('~\\(\\s*\\?\\s*(?:,\\s*\\?\\s*)+\\)~', '(?)', $out) ?? $out;
        $out = preg_replace('~\\bIN\\s*\\(\\?\\)\\b~i', 'IN (?)', $out) ?? $out;
        $out = preg_replace('~\\s+~', ' ', trim($out)) ?? $out;
        if (strlen($out) > 4000) {
            $out = substr($out, 0, 4000) . '...';
        }
        return $out;
    }

    /**
     * @param string $line
     * @return bool
     */
    public function writeLine(string $line): bool {
        $cause = 'Error diagnostics logger unavailable';
        $loggingFailure = null;
        try {
            $logger = ABJ_404_Solution_ServiceLocator::get('logging');
            if (is_object($logger) && method_exists($logger, 'writeLineToDebugFile')) {
                if ($logger->writeLineToDebugFile($line) !== false) {
                    return true;
                }
                $cause = 'Error diagnostics logger returned false';
            }
            if (is_object($logger) && method_exists($logger, 'sanitizeLogLine')) {
                $line = $logger->sanitizeLogLine($line);
            }
        } catch (Throwable $error) {
            $loggingFailure = $error;
        }
        if ($loggingFailure !== null) {
            $cause = 'Error diagnostics logger threw ' . get_class($loggingFailure) . ' code ' . $loggingFailure->getCode();
        }
        if (is_callable(array(ABJ_404_Solution_Logging::class, 'recordEmergencyLine'))) {
            ABJ_404_Solution_Logging::recordEmergencyLine($line, $cause);
        } elseif (function_exists('abj404_logPhpFallback')) {
            abj404_logPhpFallback('logger-internal', $cause . ' (logger loaded before update): ' . $line);
        }
        return false;
    }
}
