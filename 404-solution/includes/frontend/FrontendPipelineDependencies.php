<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Builds frontend pipeline collaborators while preserving legacy test doubles.
 */
class ABJ404_Solution_FrontendPipelineDependencies {

    /** @var mixed */
    private $logsRepository;

    /** @var ABJ404_Solution_Logging */
    private $logging;

    /** @var ABJ404_Solution_Functions */
    private $functions;

    /** @var ABJ404_Solution_NotFoundResponseService */
    private $notFoundResponse;

    /** @var ABJ404_Solution_RequestIgnoreNormalizer */
    private $requestIgnoreNormalizer;

    /** @var ABJ404_Solution_PreviousRequestCookieTracker */
    private $previousRequestCookieTracker;

    /** @var ABJ404_Solution_FrontendPipelineTrace */
    private $trace;

    /** @var ABJ404_Solution_RedirectExclusionPolicy */
    private $exclusionPolicy;

    /** @var ABJ404_Solution_MatchingEngineOrchestrator */
    private $matchingEngineOrchestrator;

    /** @var ABJ404_Solution_RedirectCandidateEvaluator */
    private $candidateEvaluator;

    /** @var ABJ404_Solution_FrontendPipelineTelemetry */
    private $telemetry;

    /** @var ABJ404_Solution_WordPressGuessFallback */
    private $wpGuessFallback;

    /** @var ABJ404_Solution_RedirectDispatcher */
    private $dispatcher;

    /** @var ABJ404_Solution_FrontendDbVersionRecovery */
    private $dbVersionRecovery;

    /** @var ABJ404_Solution_FrontendHitRecorder */
    private $hitRecorder;

    /** @var ABJ404_Solution_FrontendRuntimeOptions */
    private $runtimeOptions;

    /** @var ABJ404_Solution_ExistingRedirectLookup */
    private $existingRedirectLookup;

    /** @var ABJ404_Solution_AutoRedirectHandler */
    private $autoRedirectHandler;

    /** @var ABJ404_Solution_CanonicalPaginationRedirect */
    private $canonicalPaginationRedirect;

    /**
     * @param ABJ404_Solution_PluginLogic $pluginLogic
     * @param ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepository
     * @param ABJ404_Solution_Logging $logging
     * @param ABJ404_Solution_Functions $functions
     * @param ABJ404_Solution_SpellChecker $spellChecker
     * @param array<int, mixed> $matchingEngines
     * @param mixed|null $logsRepository
     * @param ABJ404_Solution_NotFoundResponseService|null $notFoundResponse
     * @param ABJ404_Solution_RequestIgnoreNormalizer|null $requestIgnoreNormalizer
     * @param ABJ404_Solution_PreviousRequestCookieTracker|null $previousRequestCookieTracker
     * @param ABJ404_Solution_FrontendPipelineOverrides|null $overrides The collaborators added after the ten above,
     *     named one by one; null (or none()) is the site's own for each. The ten above stay positional and in this
     *     order because a request that runs while the plugin updates can still hold the previous release's
     *     connector, which builds this class with exactly those ten.
     */
    function __construct(
        $pluginLogic,
        $redirectsRepository,
        $logging,
        $functions,
        $spellChecker,
        array $matchingEngines,
        $logsRepository,
        $notFoundResponse,
        $requestIgnoreNormalizer,
        $previousRequestCookieTracker,
        ?ABJ404_Solution_FrontendPipelineOverrides $overrides = null
    ) {
        $overrides = $overrides ?? ABJ404_Solution_FrontendPipelineOverrides::none();
        $this->logging = $logging;
        $this->functions = $functions;

        $adapters = new ABJ404_Solution_FrontendLegacyAdapters();
        $this->notFoundResponse = $adapters->resolveNotFoundResponse($notFoundResponse);
        $normalizerLogsRepo = ($logsRepository instanceof ABJ404_Solution_LogWriteInterface) ? $logsRepository : null;
        $this->requestIgnoreNormalizer = $adapters->resolveRequestIgnoreNormalizer(
            $requestIgnoreNormalizer,
            new ABJ404_Solution_RequestIgnoreNormalizerDependencies(
                ABJ404_Solution_ServiceLocator::get('options_repository'),
                $functions,
                $logging,
                $redirectsRepository,
                $normalizerLogsRepo,
                $this->notFoundResponse
            )
        );
        $this->previousRequestCookieTracker = $adapters->resolvePreviousRequestCookieTracker($previousRequestCookieTracker, $logging);
        $this->logsRepository = $adapters->resolveLogsRepository($logsRepository, $redirectsRepository);

        $this->trace = $overrides->trace() ?? new ABJ404_Solution_FrontendPipelineTrace();
        $this->exclusionPolicy = new ABJ404_Solution_RedirectExclusionPolicy();
        $this->matchingEngineOrchestrator = new ABJ404_Solution_MatchingEngineOrchestrator(
            $matchingEngines,
            $logging,
            $this->exclusionPolicy
        );
        $this->candidateEvaluator = new ABJ404_Solution_RedirectCandidateEvaluator($redirectsRepository, $overrides->deadDestinationChecker());
        $this->telemetry = new ABJ404_Solution_FrontendPipelineTelemetry($logging, $functions);
        $this->hitRecorder = new ABJ404_Solution_FrontendHitRecorder($this->logsRepository);
        $this->runtimeOptions = new ABJ404_Solution_FrontendRuntimeOptions();
        $this->wpGuessFallback = new ABJ404_Solution_WordPressGuessFallback(
            $pluginLogic->urlNormalization(),
            $redirectsRepository,
            $this->notFoundResponse,
            $this->exclusionPolicy,
            $this->logsRepository
        );
        $this->dispatcher = new ABJ404_Solution_RedirectDispatcher(
            $pluginLogic,
            $redirectsRepository,
            $logging,
            $functions,
            new ABJ404_Solution_RegexRedirectLookup($spellChecker, $this->candidateEvaluator),
            $this->notFoundResponse,
            $this->previousRequestCookieTracker,
            $this->telemetry,
            $this->logsRepository
        );
        $this->existingRedirectLookup = new ABJ404_Solution_ExistingRedirectLookup(
            $redirectsRepository,
            $this->candidateEvaluator,
            $this->dispatcher,
            $this->telemetry
        );
        $this->autoRedirectHandler = new ABJ404_Solution_AutoRedirectHandler(
            $redirectsRepository,
            $this->matchingEngineOrchestrator,
            $this->notFoundResponse,
            $this->hitRecorder
        );
        $this->canonicalPaginationRedirect = new ABJ404_Solution_CanonicalPaginationRedirect(
            $redirectsRepository,
            $logging,
            $this->hitRecorder,
            $this->notFoundResponse,
            $overrides->canonicalUrlResolver()
        );
        $this->dbVersionRecovery = new ABJ404_Solution_FrontendDbVersionRecovery($pluginLogic, $logging);
    }

    /** @return ABJ404_Solution_Logging */
    function logging(): ABJ404_Solution_Logging {
        return $this->logging;
    }

    /** @return ABJ404_Solution_Functions */
    function functions(): ABJ404_Solution_Functions {
        return $this->functions;
    }

    /** @return ABJ404_Solution_NotFoundResponseService */
    function notFoundResponse(): ABJ404_Solution_NotFoundResponseService {
        return $this->notFoundResponse;
    }

    /** @return ABJ404_Solution_RequestIgnoreNormalizer */
    function requestIgnoreNormalizer(): ABJ404_Solution_RequestIgnoreNormalizer {
        return $this->requestIgnoreNormalizer;
    }

    /** @return ABJ404_Solution_FrontendPipelineTrace */
    function trace(): ABJ404_Solution_FrontendPipelineTrace {
        return $this->trace;
    }

    /** @return ABJ404_Solution_MatchingEngineOrchestrator */
    function matchingEngineOrchestrator(): ABJ404_Solution_MatchingEngineOrchestrator {
        return $this->matchingEngineOrchestrator;
    }

    /** @return ABJ404_Solution_FrontendPipelineTelemetry */
    function telemetry(): ABJ404_Solution_FrontendPipelineTelemetry {
        return $this->telemetry;
    }

    /** @return ABJ404_Solution_WordPressGuessFallback */
    function wpGuessFallback(): ABJ404_Solution_WordPressGuessFallback {
        return $this->wpGuessFallback;
    }

    /** @return ABJ404_Solution_RedirectDispatcher */
    function dispatcher(): ABJ404_Solution_RedirectDispatcher {
        return $this->dispatcher;
    }

    /** @return ABJ404_Solution_FrontendDbVersionRecovery */
    function dbVersionRecovery(): ABJ404_Solution_FrontendDbVersionRecovery {
        return $this->dbVersionRecovery;
    }

    /** @return ABJ404_Solution_FrontendHitRecorder */
    function hitRecorder(): ABJ404_Solution_FrontendHitRecorder {
        return $this->hitRecorder;
    }

    /** @return ABJ404_Solution_FrontendRuntimeOptions */
    function runtimeOptions(): ABJ404_Solution_FrontendRuntimeOptions {
        return $this->runtimeOptions;
    }

    /** @return ABJ404_Solution_ExistingRedirectLookup */
    function existingRedirectLookup(): ABJ404_Solution_ExistingRedirectLookup {
        return $this->existingRedirectLookup;
    }

    /** @return ABJ404_Solution_AutoRedirectHandler */
    function autoRedirectHandler(): ABJ404_Solution_AutoRedirectHandler {
        return $this->autoRedirectHandler;
    }

    /** @return ABJ404_Solution_CanonicalPaginationRedirect */
    function canonicalPaginationRedirect(): ABJ404_Solution_CanonicalPaginationRedirect {
        return $this->canonicalPaginationRedirect;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FrontendPipelineDependencies::class);
}
