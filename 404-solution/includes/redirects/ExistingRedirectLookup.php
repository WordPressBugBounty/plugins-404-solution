<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolves existing redirect rows and dispatches non-auto matches immediately.
 */
class ABJ404_Solution_ExistingRedirectLookup {

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    private $redirectsRepository;

    /** @var ABJ404_Solution_RedirectCandidateEvaluator */
    private $candidateEvaluator;

    /** @var ABJ404_Solution_RedirectDispatcher */
    private $dispatcher;

    /** @var ABJ404_Solution_FrontendPipelineTelemetry */
    private $telemetry;

    /**
     * @param ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepository
     * @param ABJ404_Solution_RedirectCandidateEvaluator $candidateEvaluator
     * @param ABJ404_Solution_RedirectDispatcher $dispatcher
     * @param ABJ404_Solution_FrontendPipelineTelemetry $telemetry
     */
    function __construct($redirectsRepository, $candidateEvaluator, $dispatcher, $telemetry) {
        $this->redirectsRepository = $redirectsRepository;
        $this->candidateEvaluator = $candidateEvaluator;
        $this->dispatcher = $dispatcher;
        $this->telemetry = $telemetry;
    }

    /**
     * Dispatch the admin's own rule for the URL, or find the automatic row to serve after the regex rules.
     *
     * A manual rule is the admin's last word. When the rule answers the request, `answered` is true and the
     * caller stops. If no rule matches or its redirect is refused, the caller carries on looking.
     *
     * @param string $requestedURL
     * @param string $requestedURLWithoutComments
     * @param array<string, mixed> $options
     * @param bool $degradedMode
     * @param ABJ404_Solution_FrontendPipelineTrace $trace
     * @return array{answered: bool, deferredAuto: array<string, mixed>|null} deferredAuto: the automatic
     *     redirect that should wait until after the regex lookup.
     */
    function dispatchManualOrFindDeferredAutoOutcome(
        string $requestedURL,
        string $requestedURLWithoutComments,
        array $options,
        bool $degradedMode,
        ABJ404_Solution_FrontendPipelineTrace $trace
    ): array {
        $deferredAutoRedirect = null;

        $redirect = $this->lookup($requestedURL, $degradedMode);
        $this->telemetry->logAReallyLongDebugMessage($options, $requestedURL, $redirect);
        $matched = $this->candidateEvaluator->evaluate($redirect, '', $options, $trace);
        if ($matched !== null) {
            if ($this->candidateEvaluator->isAutoRedirect($matched)) {
                $deferredAutoRedirect = $matched;
            } else {
                $answered = $this->dispatcher->processRedirect($requestedURL, $matched, 'existing', $trace);
                return array('answered' => $answered, 'deferredAuto' => $deferredAutoRedirect);
            }
        }

        if ($requestedURLWithoutComments == $requestedURL) {
            return array('answered' => false, 'deferredAuto' => $deferredAutoRedirect);
        }

        $wcRedirect = $this->lookup($requestedURLWithoutComments, $degradedMode);
        $matched = $this->candidateEvaluator->evaluate($wcRedirect, ' (without comments)', $options, $trace);
        if ($matched === null) {
            return array('answered' => false, 'deferredAuto' => $deferredAutoRedirect);
        }

        if ($this->candidateEvaluator->isAutoRedirect($matched)) {
            return array('answered' => false, 'deferredAuto' => $deferredAutoRedirect === null ? $matched : $deferredAutoRedirect);
        }

        $answered = $this->dispatcher->processRedirect($requestedURL, $matched, 'existing', $trace);
        return array('answered' => $answered, 'deferredAuto' => $deferredAutoRedirect);
    }

    /**
     * The released name and answer of dispatchManualOrFindDeferredAutoOutcome(): only the automatic redirect that
     * should wait until after the regex lookup, or null. A request that runs while the plugin updates can still hold
     * the previous release's frontend pipeline, which calls this name and treats any non-null answer as that
     * redirect. Giving it the outcome array instead sent that array to processRedirect() and ended the visit
     * without a response, so the old name keeps the old answer and the current pipeline asks for the outcome.
     *
     * @param string $requestedURL
     * @param string $requestedURLWithoutComments
     * @param array<string, mixed> $options
     * @param bool $degradedMode
     * @param ABJ404_Solution_FrontendPipelineTrace $trace
     * @return array<string, mixed>|null Auto redirect that should defer until after regex lookup.
     */
    function dispatchManualOrFindDeferredAuto(
        string $requestedURL,
        string $requestedURLWithoutComments,
        array $options,
        bool $degradedMode,
        ABJ404_Solution_FrontendPipelineTrace $trace
    ): ?array {
        return $this->dispatchManualOrFindDeferredAutoOutcome(
            $requestedURL,
            $requestedURLWithoutComments,
            $options,
            $degradedMode,
            $trace
        )['deferredAuto'];
    }

    /**
     * @param string $requestedURL
     * @param array<string, mixed> $options
     * @param bool $degradedMode
     * @return array<string, mixed>
     */
    function lookupForEmptyUrl(string $requestedURL, array $options, bool $degradedMode): array {
        $redirect = $this->lookup($requestedURL, $degradedMode);
        $this->telemetry->logAReallyLongDebugMessage($options, $requestedURL, $redirect);
        return $redirect;
    }

    /**
     * @param string $requestedURL
     * @param bool $degradedMode
     * @return array<string, mixed>
     */
    private function lookup(string $requestedURL, bool $degradedMode): array {
        $lookupStart = ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        $redirect = $this->redirectsRepository->getActiveRedirectForURL($requestedURL, $degradedMode);
        $this->telemetry->recordRedirectLookupTiming($lookupStart);
        return is_array($redirect) ? $redirect : array('id' => '0', 'final_dest' => '0');
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ExistingRedirectLookup::class);
}
