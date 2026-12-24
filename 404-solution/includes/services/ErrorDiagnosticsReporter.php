<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Formats and persists fatal-error diagnostics without leaking sensitive SQL values.
 */
class ABJ404_Solution_ErrorDiagnosticsReporter {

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
        return (new ABJ404_Solution_AjaxFailureLogger())->redactSqlShape($sql);
    }

    /**
     * @param string $line
     * @return bool
     */
    public function writeLine(string $line): bool {
        $cause = 'Error diagnostics logger unavailable';
        $loggingFailure = null;
        try {
            $logger = ABJ404_Solution_ServiceLocator::get('logging');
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
        if (is_callable(array(ABJ404_Solution_Logging::class, 'recordEmergencyLine'))) {
            ABJ404_Solution_Logging::recordEmergencyLine($line, $cause);
        } elseif (function_exists('abj404_logPhpFallback')) {
            abj404_logPhpFallback('logger-internal', $cause . ' (logger loaded before update): ' . $line);
        }
        return false;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ErrorDiagnosticsReporter::class);
}
