<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Detects plugin-admin fatal requests, stores the fatal state, and renders the fallback page.
 */
class ABJ404_Solution_AdminFatalErrorResponder {

    /**
     * Prevent duplicate shutdown fallback output when multiple handlers run.
     *
     * @var bool
     */
    private static $adminFatalPageRendered = false;

    /** @var int Output-buffer level inherited when this responder took control. */
    private $entryOutputBufferLevel;

    public function __construct() {
        $this->entryOutputBufferLevel = ABJ404_Solution_OutputBufferDrain::currentLevel();
    }

    /**
     * Detect whether the current request is the plugin admin page.
     *
     * @return bool
     */
    public function isPluginAdminPageRequest(): bool {
        if ($this->isCliRequest()) {
            return false;
        }

        $page = $this->getRequestValue('page');
        if ($page === '') {
            return false;
        }

        $pluginPage = defined('ABJ404_PP') ? (string)ABJ404_PP : 'abj404_solution';
        return $page === $pluginPage;
    }

    /**
     * Persist the last admin fatal so we can show a notice on the next request.
     *
     * @param array<string,mixed> $lasterror
     * @return void
     */
    public function stashAdminFatal(array $lasterror): void {
        $payload = array(
            'message' => array_key_exists('message', $lasterror) ? (is_string($lasterror['message']) ? $lasterror['message'] : '') : '',
            'file' => array_key_exists('file', $lasterror) ? (is_string($lasterror['file']) ? $lasterror['file'] : '') : '',
            'line' => array_key_exists('line', $lasterror) ? (is_int($lasterror['line']) ? $lasterror['line'] : 0) : 0,
            'type' => array_key_exists('type', $lasterror) ? (is_int($lasterror['type']) ? $lasterror['type'] : 0) : 0,
            'time' => $this->currentTime(),
            'page' => $this->getRequestValue('page'),
            'subpage' => $this->getRequestValue('subpage'),
        );

        $ttl = defined('HOUR_IN_SECONDS') ? HOUR_IN_SECONDS : 3600;
        if (function_exists('set_transient')) {
            // allow-cache-empty: admin fatal stashes must persist even when PHP omits message/file details from error_get_last().
            set_transient('abj404_admin_fatal', $payload, $ttl);
        }
    }

    /**
     * Render a small HTML fallback so fatal admin errors do not become a blank page.
     *
     * @param array<string,mixed> $lasterror
     * @return void
     */
    public function renderAdminFatalFallback(array $lasterror): void {
        if (self::$adminFatalPageRendered) {
            return;
        }
        self::$adminFatalPageRendered = true;

        $canShowDetails = $this->canShowDetails();
        $this->clearOutputBuffersIfAllowed();
        $this->sendFatalHeaders();
        $settingsUrl = $this->settingsUrl();

        $message = array_key_exists('message', $lasterror) ? (is_string($lasterror['message']) ? $lasterror['message'] : 'Fatal error') : 'Fatal error';
        $file = array_key_exists('file', $lasterror) ? (is_string($lasterror['file']) ? $lasterror['file'] : '(unknown file)') : '(unknown file)';
        $line = array_key_exists('line', $lasterror) ? (is_int($lasterror['line']) ? $lasterror['line'] : 0) : 0;

        $templatePath = dirname(__DIR__) . '/html/adminFatalErrorFallback.html';
        $templateContent = file_exists($templatePath) ? file_get_contents($templatePath) : false;
        if (!is_string($templateContent)) {
            echo '404 Solution: fatal error fallback template unavailable.';
            return;
        }

        // One pass (KD-596): the fatal error text in {details} is never re-scanned for {settings_url}.
        ABJ404_Solution_TemplateOutput::emit(strtr($templateContent, array(
            '{settings_url}' => htmlspecialchars($settingsUrl, ENT_QUOTES, 'UTF-8'),
            '{details}' => $canShowDetails ? $this->renderDetails($message, $file, $line) : '',
        )));
    }

    /** @return bool */
    private function canShowDetails(): bool {
        try {
            return ABJ404_Solution_PluginAdminAccessPolicy::currentUserCanAccessPluginAdmin();
        } catch (Throwable $e) {
            abj404_logPhpFallback(
                'fatal-handler-fallback',
                'admin fatal capability detection failed (code ' . $e->getCode() . '): ' . $e->getMessage()
            );
        }

        return false;
    }

    /** @return void */
    private function clearOutputBuffersIfAllowed(): void {
        $shouldManageOb = function_exists('apply_filters')
            ? apply_filters('abj404_should_manage_output_buffer', true, array('source' => 'renderAdminFatalFallback'))
            : true;
        if (!$shouldManageOb) {
            return;
        }

        // Bounded and ownership-scoped: discard only output created after this
        // responder took control. WordPress, PHP, and other-plugin buffers
        // below the captured entry level are inherited and must survive.
        ABJ404_Solution_OutputBufferDrain::drainTo($this->entryOutputBufferLevel, static function () {
            @ob_end_clean();
        });
    }

    /** @return void */
    private function sendFatalHeaders(): void {
        if (headers_sent()) {
            return;
        }

        if (function_exists('status_header')) {
            status_header(500);
        } elseif (function_exists('http_response_code')) {
            http_response_code(500);
        }
        header('Content-Type: text/html; charset=UTF-8');
    }

    /** @return string */
    private function settingsUrl(): string {
        $settingsUrl = '?page=' . (defined('ABJ404_PP') ? ABJ404_PP : 'abj404_solution') . '&subpage=abj404_options';
        if (function_exists('admin_url')) {
            return admin_url('options-general.php' . $settingsUrl);
        }

        return $settingsUrl;
    }

    /**
     * One query string value naming the admin screen, '' when absent.
     *
     * @param string $key
     * @return string
     */
    private function getRequestValue(string $key): string {
        // The query string only: the page and subpage that name the screen travel there.
        return trim(RequestInput::query()->line($key) ?? '');
    }

    /**
     * @return string
     */
    private function renderDetails(string $message, string $file, int $line): string {
        $templatePath = dirname(__DIR__) . '/html/adminFatalErrorDetails.html';
        $templateContent = file_exists($templatePath) ? file_get_contents($templatePath) : false;
        if (!is_string($templateContent)) {
            return '';
        }

        return strtr($templateContent, array(
            '{error_details}' => htmlspecialchars($message . "\n" . $file . ':' . (string)$line, ENT_QUOTES, 'UTF-8'),
        ));
    }

    /** @return int */
    private function currentTime(): int {
        if (class_exists('ABJ404_Solution_ServiceContainer')) {
            $clock = ABJ404_Solution_ServiceContainer::safeGet('clock');
            if (is_object($clock) && method_exists($clock, 'now')) {
                try {
                    return (int)$clock->now();
                } catch (Throwable $e) {
                    abj404_logPhpFallback(
                        'fatal-handler-fallback',
                        'admin fatal clock lookup failed (code ' . $e->getCode() . '): ' . $e->getMessage()
                    );
                }
            }
        }

        return ABJ404_Solution_ServiceLocator::clock()->now();
    }

    /** @return bool */
    private function isCliRequest(): bool {
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            return false;
        }

        // Real extension point: unusual hosts and test harnesses may need to
        // exercise wp-admin request handling while PHP reports a CLI-like SAPI.
        $allowAdminFatalDetection = function_exists('apply_filters')
            ? apply_filters('abj404_error_handler_allow_admin_fatal_detection_in_cli', false)
            : false;
        return !$allowAdminFatalDetection;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AdminFatalErrorResponder::class);
}
