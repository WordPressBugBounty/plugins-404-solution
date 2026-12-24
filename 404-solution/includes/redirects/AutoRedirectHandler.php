<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Promotes matching-engine results into automatic redirects and emits them.
 */
class ABJ404_Solution_AutoRedirectHandler {

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    private $redirectsRepository;

    /** @var ABJ404_Solution_MatchingEngineOrchestrator */
    private $matchingEngineOrchestrator;

    /** @var ABJ404_Solution_NotFoundResponseService */
    private $notFoundResponse;

    /** @var ABJ404_Solution_FrontendHitRecorder */
    private $hitRecorder;

    /**
     * @param ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepository
     * @param ABJ404_Solution_MatchingEngineOrchestrator $matchingEngineOrchestrator
     * @param ABJ404_Solution_NotFoundResponseService $notFoundResponse
     * @param ABJ404_Solution_FrontendHitRecorder $hitRecorder
     */
    function __construct($redirectsRepository, $matchingEngineOrchestrator, $notFoundResponse, $hitRecorder) {
        $this->redirectsRepository = $redirectsRepository;
        $this->matchingEngineOrchestrator = $matchingEngineOrchestrator;
        $this->notFoundResponse = $notFoundResponse;
        $this->hitRecorder = $hitRecorder;
    }

    /**
     * @param string $requestedURL
     * @param string $urlSlugOnly
     * @param array<string, mixed> $options
     * @param ABJ404_Solution_FrontendPipelineTrace $trace
     * @return bool True when a matching engine produced and emitted a redirect.
     */
    function promoteAndRedirectIfMatched(
        string $requestedURL,
        string $urlSlugOnly,
        array $options,
        ABJ404_Solution_FrontendPipelineTrace $trace
    ): bool {
        $matchRequest = new ABJ404_Solution_MatchRequest($requestedURL, $urlSlugOnly, $options);
        $matchResult = $this->matchingEngineOrchestrator->run($matchRequest, $trace);
        if ($matchResult === null) {
            return false;
        }

        $defaultRedirect = isset($options['default_redirect']) && is_scalar($options['default_redirect']) ? (string)$options['default_redirect'] : '';
        $this->redirectsRepository->setupRedirect(ABJ404_Solution_RedirectSpec::fromArray(array(
            'fromURL' => $requestedURL,
            'status' => (string)ABJ404_STATUS_AUTO,
            'type' => $matchResult->getType(),
            'finalDest' => $matchResult->getId(),
            'code' => $defaultRedirect,
            'disabled' => 0,
            'engine' => $matchResult->getEngineName(),
            'score' => $matchResult->getScore(),
        )));

        $resolvedLink = $this->resolveMatchLink($matchResult);
        $this->hitRecorder->record($requestedURL, $resolvedLink, $matchResult->getEngineName(), null, $trace->getSteps());
        ABJ404_Solution_ForecastRule::record(
            $trace,
            array('kind' => 'auto', 'id' => 0, 'pattern' => '', 'status' => (int)ABJ404_STATUS_AUTO)
        );
        return $this->notFoundResponse->forceRedirect(esc_url_raw($resolvedLink), (int)$defaultRedirect);
    }

    /**
     * @param ABJ404_Solution_MatchResult $matchResult
     * @return string
     */
    private function resolveMatchLink(ABJ404_Solution_MatchResult $matchResult): string {
        $resolvedLink = $matchResult->getLink();
        if ($matchResult->getId() === '' || $matchResult->getId() === '0') {
            return $resolvedLink;
        }

        $permalink = ABJ404_Solution_PermalinkResolver::permalinkInfoToArray(
            $matchResult->getId() . '|' . $matchResult->getType(),
            0
        );
        if (is_array($permalink) && !empty($permalink['link']) && is_string($permalink['link']) && $permalink['link'] !== 'dunno') {
            return $permalink['link'];
        }
        return $resolvedLink;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_AutoRedirectHandler::class);
}
