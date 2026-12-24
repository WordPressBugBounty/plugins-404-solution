<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Writes frontend redirect-hit log records when a compatible log writer exists.
 *
 * Whether a request's hit is logged at all is not decided here: the log repository decides it for every step that
 * records a hit (a request on the "Internal Process User Agents - Do Not Log" list leaves no row; see
 * ABJ404_Solution_LogsRepository::logRedirectHit() and ABJ404_Solution_RequestContext::$ignore_donotlog).
 */
class ABJ404_Solution_FrontendHitRecorder {

    /** @var mixed */
    private $logsRepository;

    /**
     * @param mixed $logsRepository Object exposing logRedirectHit().
     */
    function __construct($logsRepository) {
        $this->logsRepository = $logsRepository;
    }

    /**
     * @param string $requestedUrl
     * @param string $action
     * @param string $matchReason
     * @param string|null $requestedUrlDetail
     * @param list<array{step: string, outcome: string, detail: string}>|null $pipelineTrace
     */
    function record(string $requestedUrl, string $action, string $matchReason, ?string $requestedUrlDetail = null, ?array $pipelineTrace = null): void {
        if (!is_object($this->logsRepository) || !is_callable(array($this->logsRepository, 'logRedirectHit'))) {
            return;
        }
        call_user_func(array($this->logsRepository, 'logRedirectHit'), ABJ404_Solution_RedirectHitLogEntry::create($requestedUrl, $action, $matchReason, $requestedUrlDetail, $pipelineTrace));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FrontendHitRecorder::class);
}
