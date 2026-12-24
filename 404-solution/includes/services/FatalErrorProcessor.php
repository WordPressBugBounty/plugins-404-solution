<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Capability\PhpRuntime;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Reacts to a PHP fatal after the shared capture job has recorded it (log, crash
 * beacon and report belong to the job): the plugin's own diagnostics line, the
 * time-limit breakdown, the admin-page stash and fallback page, and the AJAX
 * failure response. Registered as a capture-job fatal observer, so it receives
 * the job's own snapshot of the fatal and reads no PHP error state itself.
 */
class ABJ404_Solution_FatalErrorProcessor {

    /** @var ABJ404_Solution_ErrorTypeClassifier */
    private $classifier;

    /** @var ABJ404_Solution_ErrorDiagnosticsReporter */
    private $diagnostics;

    /** @var ABJ404_Solution_AdminFatalErrorResponder */
    private $adminResponder;

    /** @var ABJ404_Solution_AjaxFatalErrorResponder */
    private $ajaxResponder;

    /** @var callable */
    private $resourceUsageProvider;

    /**
     * @param ABJ404_Solution_ErrorTypeClassifier|null $classifier
     * @param ABJ404_Solution_ErrorDiagnosticsReporter|null $diagnostics
     * @param ABJ404_Solution_AdminFatalErrorResponder|null $adminResponder
     * @param ABJ404_Solution_AjaxFatalErrorResponder|null $ajaxResponder
     * @param callable|null $resourceUsageProvider returns getrusage()-shaped array or null; injectable for tests
     */
    public function __construct($classifier = null, $diagnostics = null, $adminResponder = null, $ajaxResponder = null, $resourceUsageProvider = null) {
        $this->classifier = $classifier !== null ? $classifier : new ABJ404_Solution_ErrorTypeClassifier();
        $this->diagnostics = $diagnostics !== null ? $diagnostics : new ABJ404_Solution_ErrorDiagnosticsReporter();
        $this->adminResponder = $adminResponder !== null ? $adminResponder : new ABJ404_Solution_AdminFatalErrorResponder();
        $this->ajaxResponder = $ajaxResponder !== null ? $ajaxResponder : new ABJ404_Solution_AjaxFatalErrorResponder($this->diagnostics);
        $this->resourceUsageProvider = is_callable($resourceUsageProvider) ? $resourceUsageProvider : array(PhpRuntime::class, 'resourceUsage');
    }

    /**
     * The capture job's fatal observer.
     *
     * @param array<string,mixed> $fatal The job's snapshot: type, message, file, line.
     * @return void
     */
    public static function observe(array $fatal): void {
        (new self())->process($fatal);
    }

    /**
     * @param array<string,mixed>|null $lasterror
     * @return bool
     */
    public function process($lasterror): bool {
        if (!$this->isProcessableFatal($lasterror) || !is_array($lasterror)) {
            return false;
        }

        $lasterror = $this->truncateLargeMessage($lasterror);
        $ctx = $this->currentAjaxContext();

        if ($this->isPluginScopeFatal($lasterror)) {
            // A PHP time-limit fatal in our files: put the per-component
            // breakdown in the PHP error log and on the plugin's admin
            // screen, so the component that spent the time is named where
            // the blame lands (c305). No-op for every other fatal.
            if (class_exists('ABJ404_Solution_TimeLimitFatalReporter', false)) {
                $timeLimitBreakdown = ABJ404_Solution_TimeLimitFatalReporter::breakdownFor($lasterror);
                if ($timeLimitBreakdown !== null) {
                    ABJ404_Solution_TimeLimitFatalRecorder::record($timeLimitBreakdown);
                }
            }
        }

        $isPluginAdminPage = $this->adminResponder->isPluginAdminPageRequest();
        if ($isPluginAdminPage) {
            $this->adminResponder->stashAdminFatal($lasterror);
        }

        if ($this->ajaxResponder->isAjaxContext($ctx)) {
            return $this->ajaxResponder->process($lasterror, is_array($ctx) ? $ctx : array());
        }

        $this->logDefaultFatal($lasterror, $isPluginAdminPage);

        if ($isPluginAdminPage) {
            $this->adminResponder->renderAdminFatalFallback($lasterror);
        }

        return false;
    }

    /**
     * @param mixed $lasterror
     * @return bool
     */
    private function isProcessableFatal($lasterror): bool {
        if ($lasterror == null || !is_array($lasterror) || !array_key_exists('type', $lasterror) ||
            !array_key_exists('file', $lasterror)) {
            return false;
        }

        $errorType = $lasterror['type'];
        return $this->classifier->isFatalType(is_int($errorType) ? $errorType : (is_scalar($errorType) ? (int)$errorType : 0));
    }

    /**
     * @return array<string,mixed>|null
     */
    private function currentAjaxContext() {
        if (!isset($GLOBALS['abj404_ajax_context']) || !is_array($GLOBALS['abj404_ajax_context'])) {
            return null;
        }

        $context = array();
        foreach ($GLOBALS['abj404_ajax_context'] as $key => $value) {
            if (is_string($key)) {
                $context[$key] = $value;
            }
        }
        return $context;
    }

    /**
     * @param array<string,mixed> $lasterror
     * @return void
     */
    private function logDefaultFatal(array $lasterror, bool $isPluginAdminPage): void {
        try {
            $isPluginScopeFatal = $this->isPluginScopeFatal($lasterror);

            if (!$isPluginScopeFatal && !$isPluginAdminPage) {
                return;
            }

            $extraInfo = "(none)";
            $ctxDebugInfo = ABJ404_Solution_ServiceLocator::get('request_context')->debug_info;
            if ($ctxDebugInfo !== '') {
                $extraInfo = stripcslashes(wp_kses_post((string)json_encode($ctxDebugInfo)));
            }
            $elapsedFragment = '';
            $anchor = ABJ404_Solution_MatchingTimeBudget::resolveAnchor();
            if ($anchor !== null) {
                $elapsedFragment = ', request_elapsed_s: ' . number_format(ABJ404_Solution_ServiceLocator::clock()->nowFloat() - $anchor, 3, '.', '');
            }
            $resourceFragment = $this->buildResourceFragment($lasterror);
            $contextPrefix = $isPluginScopeFatal
                ? 'ABJ404-SOLUTION Fatal error handler: '
                : 'ABJ404-SOLUTION Fatal error handler (plugin admin page, foreign scope): ';

            $errmsg = $contextPrefix .
                stripcslashes(wp_kses_post((string)json_encode($lasterror))) .
                ", \nAdditional info: " . $extraInfo . ", mbstring: " .
                (extension_loaded('mbstring') ? 'true' : 'false') . $elapsedFragment . $resourceFragment;

            $abj404logging = ABJ404_Solution_ServiceLocator::get('logging');
            if ($abj404logging != null) {
                $abj404logging->errorMessage($errmsg);
            } else {
                echo esc_html($errmsg);
            }
        } catch (Throwable $ex) {
            abj404_logPhpFallback(
                'fatal-handler-fallback',
                'error handler itself failed (code ' . $ex->getCode() . '): ' . $ex->getMessage()
            );
        }
    }

    /**
     * Split getrusage() output into user/sys CPU seconds, or null unless the
     * input is an array with all four numeric utime/stime fields.
     *
     * @param mixed $u
     * @return array{0: float, 1: float}|null
     */
    private static function cpuPair($u): ?array {
        if (!is_array($u)
            || !isset($u['ru_utime.tv_sec'], $u['ru_utime.tv_usec'], $u['ru_stime.tv_sec'], $u['ru_stime.tv_usec'])
            || !is_numeric($u['ru_utime.tv_sec']) || !is_numeric($u['ru_utime.tv_usec'])
            || !is_numeric($u['ru_stime.tv_sec']) || !is_numeric($u['ru_stime.tv_usec'])) {
            return null;
        }
        $user = (float)$u['ru_utime.tv_sec'] + ((float)$u['ru_utime.tv_usec'] / 1000000.0);
        $sys = (float)$u['ru_stime.tv_sec'] + ((float)$u['ru_stime.tv_usec'] / 1000000.0);
        return array($user, $sys);
    }

    /**
     * CPU usage plus the running WordPress hook stack, for fatal diagnostics.
     * process_cpu_s is cumulative for the worker process (getrusage() counts
     * the whole process, and one mod_php/FPM/LiteSpeed worker serves many
     * requests); cpu_since_plugin_boot_s is this request's CPU after the
     * plugin loaded, with page-fault and context-switch deltas and the
     * plugin-boot offset. Any fragment may be absent (getrusage() disabled,
     * no boot snapshot, no anchor, no hooks on the stack).
     *
     * @param array<string,mixed> $lasterror The fatal being processed.
     * @return string
     */
    private function buildResourceFragment(array $lasterror): string {
        $fragment = '';
        $usage = call_user_func($this->resourceUsageProvider);
        $now = self::cpuPair($usage);
        if ($now !== null) {
            $fragment .= ', process_cpu_s: ' . number_format($now[0] + $now[1], 3, '.', '') . ' (user ' . number_format($now[0], 3, '.', '') . ', sys ' . number_format($now[1], 3, '.', '') . ')';
            $snap = ABJ404_Solution_BootResourceSnapshot::read();
            $boot = self::cpuPair($snap['usage']);
            if ($boot !== null) {
                $du = $now[0] - $boot[0];
                $ds = $now[1] - $boot[1];
                $fragment .= ', cpu_since_plugin_boot_s: ' . number_format($du + $ds, 3, '.', '') . ' (user ' . number_format($du, 3, '.', '') . ', sys ' . number_format($ds, 3, '.', '') . ')';
                foreach (array('ru_minflt', 'ru_majflt', 'ru_nivcsw', 'ru_nvcsw') as $key) {
                    if (is_array($usage) && is_array($snap['usage']) && isset($usage[$key], $snap['usage'][$key]) && is_numeric($usage[$key]) && is_numeric($snap['usage'][$key])) {
                        $fragment .= ', ' . substr($key, 3) . '_since_boot: ' . (string)(int)($usage[$key] - $snap['usage'][$key]);
                    }
                }
            }
        }
        $snap = ABJ404_Solution_BootResourceSnapshot::read();
        $anchor = ABJ404_Solution_MatchingTimeBudget::resolveAnchor();
        if ($snap['wall'] !== null && $anchor !== null) {
            $fragment .= ', plugin_boot_at_s: ' . number_format($snap['wall'] - $anchor, 3, '.', '');
        }
        if (isset($GLOBALS['wp_current_filter']) && is_array($GLOBALS['wp_current_filter'])
            && $GLOBALS['wp_current_filter'] !== array()) {
            $names = array();
            foreach ($GLOBALS['wp_current_filter'] as $hook) {
                if (is_string($hook)) {
                    $names[] = $hook;
                }
            }
            $names = array_slice($names, -10);
            $hooks = array();
            foreach ($names as $hook) {
                $cleaned = preg_replace('/[^A-Za-z0-9_\-\/.:]/', '', $hook);
                if (is_string($cleaned) && $cleaned !== '') {
                    $hooks[] = $cleaned;
                }
            }
            if ($hooks !== array()) {
                $fragment .= ', wp_hooks: ' . implode('>', $hooks);
            }
        }
        return $fragment . self::buildTimelineFragment($lasterror);
    }

    /**
     * The request's phase timeline (every stamp in the order reached, as ms
     * since plugin boot, then the plugin's own query count and time), so a
     * max_execution_time fatal says which window spent the time instead of
     * only the line the timer landed on (plmcb.fr reports 505/506). Stamp
     * names are the timeline's bounded [A-Za-z0-9_:] vocabulary. '' before
     * plugin boot or when the timeline class is not loaded; never autoloads
     * from inside the fatal handler.
     *
     * @param array<string,mixed> $lasterror The fatal being processed.
     */
    private static function buildTimelineFragment(array $lasterror): string {
        if (!class_exists('ABJ404_Solution_RequestPhaseTimeline', false)
            || ABJ404_Solution_RequestPhaseTimeline::encode() === '') {
            return '';
        }
        $timeline = ABJ404_Solution_RequestPhaseTimeline::toArray();
        $stamps = $timeline['t'];
        asort($stamps);
        $parts = array();
        foreach ($stamps as $name => $ms) {
            $parts[] = $name . '=' . $ms;
        }
        return ', phase_ms_since_boot: ' . implode('>', $parts)
            . ', plugin_queries: ' . $timeline['db']['n'] . ' (' . $timeline['db']['ms'] . ' ms)'
            . self::buildTimeBreakdownFragment($lasterror);
    }

    /**
     * The per-component time breakdown of a time-limit fatal (the same line
     * the PHP error log gets), so the developer report names the component
     * that spent the time too. '' for every other fatal, or when the
     * reporter never loaded.
     *
     * @param array<string,mixed> $lasterror The fatal being processed.
     * @return string
     */
    private static function buildTimeBreakdownFragment(array $lasterror): string {
        if (!class_exists('ABJ404_Solution_TimeLimitFatalReporter', false)) {
            return '';
        }
        $breakdown = ABJ404_Solution_TimeLimitFatalReporter::breakdownFor($lasterror);
        return $breakdown === null ? ''
            : ', time_breakdown: ' . ABJ404_Solution_TimeLimitReportRenderer::logLine($breakdown);
    }

    /**
     * @param array<string,mixed> $lasterror
     * @return array<string,mixed>
     */
    private function truncateLargeMessage(array $lasterror): array {
        if (isset($lasterror['message']) && is_string($lasterror['message'])
            && strlen($lasterror['message']) > 8192) {
            $lasterror['message'] = substr($lasterror['message'], 0, 8192)
                . '... (truncated; original length ' . strlen($lasterror['message']) . ' bytes)';
        }
        return $lasterror;
    }

    /**
     * Whether the fatal occurred under this plugin's directory. PHP reports
     * the resolved file path, so resolve the directory too. Use only native
     * path and string operations during shutdown.
     *
     * @param array<string,mixed> $lasterror
     * @return bool
     */
    private function isPluginScopeFatal(array $lasterror): bool {
        $errfile = $lasterror['file'] ?? '';
        if (!is_string($errfile) || $errfile === '') {
            return false;
        }

        $resolvedDir = function_exists('realpath') ? realpath(ABJ404_PATH) : false;
        $pluginDir = $resolvedDir === false ? ABJ404_PATH : $resolvedDir;
        if (DIRECTORY_SEPARATOR === '\\') {
            $errfile = str_replace('\\', '/', $errfile);
            $pluginDir = str_replace('\\', '/', $pluginDir);
        }

        return strpos($errfile, rtrim($pluginDir, '/') . '/') === 0;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FatalErrorProcessor::class);
}
