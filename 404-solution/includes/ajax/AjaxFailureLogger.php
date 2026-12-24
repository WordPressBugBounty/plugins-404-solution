<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * AJAX failure-logging utilities used by the AJAX handler classes.
 */
class ABJ404_Solution_AjaxFailureLogger {

    /**
     * A comment (captured, kept) or a quoted value, read left to right so that a
     * quote inside one never opens the other. A value cut off before its closing
     * quote runs to the end. Possessive throughout: a repetition that can
     * backtrack runs out of PCRE stack on a long value.
     */
    private const SQL_COMMENT_OR_VALUE = '~(/\\*.*?\\*/|(?:--(?=\\s)|#)[^\\n]*+)'
        . '|\'[^\'\\\\]*+(?:(?:\\\\.|\'\')[^\'\\\\]*+)*+(?:\'|\\\\?\\z)'
        . '|"[^"\\\\]*+(?:(?:\\\\.|"")[^"\\\\]*+)*+(?:"|\\\\?\\z)~s';

    /** @var object|null */
    private $logger;

    /** @var callable(string, callable): mixed|null */
    private $operationTracer = null;

    /** @param object|null $logger */
    public function __construct($logger = null) {
        $this->logger = $logger;
    }

    /** @param callable(string, callable): mixed $operationTracer */
    public function setOperationTracer(callable $operationTracer): void {
        $this->operationTracer = $operationTracer;
    }

    /**
     * @param mixed $value
     * @return string
     */
    public function safeJsonEncode($value) {
        $encoded = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($encoded === false) {
            return '(json_encode failed) ' . print_r($value, true);
        }
        return $encoded;
    }

    /**
     * The statement with every value replaced by `?`, safe to log and to report.
     * `$wpdb->last_query` is a final SQL string, so its values can be anything a
     * visitor sent. A pass PCRE cannot finish keeps none of the statement.
     *
     * @param mixed $sql
     * @return string
     */
    public function redactSqlShape($sql) {
        if (!is_string($sql) || $sql === '') {
            return '';
        }

        $out = preg_replace_callback(self::SQL_COMMENT_OR_VALUE, static function (array $match): string {
            return ($match[1] ?? '') !== '' ? $match[1] : '?';
        }, $sql);

        $passes = array(
            // Hex literals and numbers.
            '~\\b0x[0-9A-Fa-f]+\\b~' => '?',
            '~\\b\\d+(?:\\.\\d+)?\\b~' => '?',
            // Long IN (...) / value lists become one placeholder.
            '~\\(\\s*+\\?\\s*+(?:,\\s*+\\?\\s*+)++\\)~' => '(?)',
            '~\\bIN\\s*\\(\\?\\)\\b~i' => 'IN (?)',
            '~\\s+~' => ' ',
        );
        foreach ($passes as $pattern => $replacement) {
            if ($out === null) {
                break;
            }
            $out = preg_replace($pattern, $replacement, trim($out));
        }
        if ($out === null) {
            return '[SQL omitted: shaping failed (pcre.' . preg_last_error() . ')]';
        }

        // Shape only, so cap the length.
        return strlen($out) > 4000 ? substr($out, 0, 4000) . '...' : $out;
    }

    /**
     * The 12-hex identity (`sql_id`) of a shape returned by redactSqlShape().
     *
     * The only definition of it. AjaxQueryTimeline records it and query error
     * log lines carry it, and a reader joins the two on it, so both take it
     * from here: a second copy of the hash could drift and the join would
     * silently stop matching.
     *
     * @param string $shape
     * @return string
     */
    public function sqlIdForShape(string $shape): string {
        return substr(hash('sha256', $shape), 0, 12);
    }

    /**
     * @param string $summary
     * @param mixed $details
     * @param \Throwable|null $throwable
     * @return void
     */
    public function safeLogAjaxFailure($summary, $details = null, $throwable = null) {
        $line = $this->traceOperation(
            'line_construction',
            static fn() => date('c', ABJ404_Solution_ServiceLocator::clock()->now()) . ' (ERROR): ' . $summary
        );
        if ($details !== null) {
            $encodedDetails = $this->traceOperation(
                'details_encoding',
                fn() => $this->safeJsonEncode($details)
            );
            $line .= ' Details: ' . $encodedDetails;
        }
        if ($throwable instanceof Throwable) {
            $line = $this->traceOperation(
                'exception_encoding',
                static fn() => $line . ' Exception: ' . $throwable->getMessage()
                    . ' @ ' . $throwable->getFile() . ':' . $throwable->getLine()
                    . ' Trace: ' . $throwable->getTraceAsString()
            );
        }

        $cause = 'AJAX failure logger unavailable';
        $loggingFailure = null;
        $logger = $this->resolveLogger();
        if (is_object($logger) && method_exists($logger, 'writeLineToDebugFile')) {
            try {
                $result = $this->traceOperation(
                    'logger_write_return',
                    static fn() => $logger->writeLineToDebugFile($line)
                );
                if ($result !== false) {
                    return;
                }
                $cause = 'AJAX failure logger returned false';
            } catch (Throwable $error) {
                $loggingFailure = $error;
            }
        }
        if ($loggingFailure !== null) {
            $cause = 'AJAX failure logger threw ' . get_class($loggingFailure) . ' code ' . $loggingFailure->getCode();
        }

        if (is_object($logger) && method_exists($logger, 'sanitizeLogLine')) {
            try {
                $line = $this->traceOperation(
                    'fallback_sanitize',
                    static fn() => $logger->sanitizeLogLine($line)
                );
            } catch (Throwable $error) {
                $this->reportFailure(
                    'fallback sanitizer threw ' . get_class($error) . ' code '
                        . (int)$error->getCode()
                );
            }
        }
        $this->traceOperation(
            'fallback_write_flush_return',
            function () use ($line, $cause): void {
                if (is_callable(array(ABJ404_Solution_Logging::class, 'recordEmergencyLine'))) {
                    ABJ404_Solution_Logging::recordEmergencyLine((string)$line, $cause);
                    return;
                }
                $this->reportFailure($cause . ' (logger loaded before update): ' . $line);
            }
        );
    }

    /**
     * If the captured throwable is an ABJ404_Solution_ViewQueryFailureException
     * (or a wrapped version of one), return its diagnostics payload. Otherwise
     * return null.
     *
     * @param Throwable $throwable
     * @return array<string, mixed>|null
     */
    public function extractViewQueryDiagnostics(Throwable $throwable) {
        $current = $throwable;
        $depth = 0;
        while ($current !== null && $depth < 5) {
            if ($current instanceof ABJ404_Solution_ViewQueryFailureException) {
                return $current->getDiagnostics();
            }
            $current = $current->getPrevious();
            $depth++;
        }
        return null;
    }

    /** @return object|null */
    private function resolveLogger() {
        if (is_object($this->logger)) {
            return $this->logger;
        }
        if (class_exists('ABJ404_Solution_ServiceLocator')) {
            $resolved = ABJ404_Solution_ServiceLocator::optional('logging');
            return is_object($resolved) ? $resolved : null;
        }
        return null;
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function traceOperation(string $operation, callable $work) {
        if (!is_callable($this->operationTracer)) {
            return $work();
        }
        return call_user_func($this->operationTracer, $operation, $work);
    }

    private function reportFailure(string $message): void {
        if (function_exists('abj404_logPhpFallback')) {
            abj404_logPhpFallback('ajax-failure-logger', $message);
        }
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AjaxFailureLogger::class);
}
