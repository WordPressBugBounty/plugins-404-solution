<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Frontend request pipeline for 404 processing and redirects.
 *
 * Orchestrator: sequences strategies and delegates the work to focused
 * collaborators. The phases of a 404 request:
 *
 *   1. (process404 only) Self-heal stale DB_VERSION via FrontendDbVersionRecovery.
 *   2. Initialize ignore values + check do-not-process list.
 *   3. Lookup existing redirect for URL, evaluate via RedirectCandidateEvaluator.
 *   4. tryRegexRedirect (via RedirectDispatcher).
 *   5. Run matching engines (via MatchingEngineOrchestrator).
 *   6. WordPress 404-permalink-guess fallback (via WordPressGuessFallback).
 *   7. Emit 404 page (via NotFoundResponseService) and log "gave up".
 *
 * Construction accepts a dependency bundle so collaborator assembly stays out
 * of the request orchestration path.
 */
class ABJ404_Solution_FrontendRequestPipeline {

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_NotFoundResponseService */
    private $notFoundResponse;

    /** @var ABJ404_Solution_RequestIgnoreNormalizer */
    private $requestIgnoreNormalizer;

    /** @var ABJ404_Solution_FrontendPipelineTrace */
    private $trace;

    /** @var ABJ404_Solution_MatchingEngineOrchestrator */
    private $matchingEngineOrchestrator;

    /** @var ABJ404_Solution_WordPressGuessFallback */
    private $wpGuessFallback;

    /** @var ABJ404_Solution_RedirectDispatcher */
    private $dispatcher;

    /** @var ABJ404_Solution_FrontendDbVersionRecovery */
    private $dbVersionRecovery;

    /** @var ABJ404_Solution_FrontendPipelineTelemetry */
    private $telemetry;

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
     * @param ABJ404_Solution_FrontendPipelineDependencies $dependencies
     */
    function __construct(ABJ404_Solution_FrontendPipelineDependencies $dependencies) {
        $this->f = $dependencies->functions();
        $this->logger = $dependencies->logging();
        $this->notFoundResponse = $dependencies->notFoundResponse();
        $this->requestIgnoreNormalizer = $dependencies->requestIgnoreNormalizer();
        $this->trace = $dependencies->trace();
        $this->matchingEngineOrchestrator = $dependencies->matchingEngineOrchestrator();
        $this->telemetry = $dependencies->telemetry();
        $this->wpGuessFallback = $dependencies->wpGuessFallback();
        $this->dispatcher = $dependencies->dispatcher();
        $this->dbVersionRecovery = $dependencies->dbVersionRecovery();
        $this->hitRecorder = $dependencies->hitRecorder();
        $this->runtimeOptions = $dependencies->runtimeOptions();
        $this->existingRedirectLookup = $dependencies->existingRedirectLookup();
        $this->autoRedirectHandler = $dependencies->autoRedirectHandler();
        $this->canonicalPaginationRedirect = $dependencies->canonicalPaginationRedirect();
    }

    /**
     * Exposed for tests that need to exercise the engine fanout in isolation
     * (see ExclusionMetaTest). Production callers route through process404().
     *
     * @return ABJ404_Solution_MatchingEngineOrchestrator
     */
    function getMatchingEngineOrchestrator(): ABJ404_Solution_MatchingEngineOrchestrator {
        return $this->matchingEngineOrchestrator;
    }

    /** @return void */
    function processRedirectAllRequests() {
        $this->trace->reset();
        $options = $this->runtimeOptions->get();

        $userRequest = ABJ404_Solution_UserRequest::getInstance();
        if ($userRequest === null) {
            return;
        }
        $pathOnly = $userRequest->getPath();
        $urlSlugOnly = $userRequest->getOnlyTheSlug();

        $this->requestIgnoreNormalizer->initializeIgnoreValues($pathOnly, $urlSlugOnly);
        if (ABJ404_Solution_ServiceLocator::get('request_context')->ignore_donotprocess) {
            // SAFE_BAIL: the Files and Folders list or the Internal Process User Agents list names this
            // request, exactly as process404() leaves it alone; "redirect all requests" widens which
            // requests reach a regex rule, never which requests the admin put off limits.
            $this->trace->add('Ignore list', 'Matched - request ignored', '');
            ABJ404_Solution_ForecastTrace::noteEnd($this->trace, ABJ404_Solution_ForecastTrace::END_IGNORED);
            return;
        }
        $requestedURL = $userRequest->getPathWithSortedQueryString();

        if (!$this->dispatcher->tryRegexRedirect($options, $requestedURL, $this->trace)) {
            ABJ404_Solution_ForecastTrace::noteEnd($this->trace, ABJ404_Solution_ForecastTrace::END_SERVED);
        } elseif ($this->forecastHasAnswered()) {
            return;
        }

        if (is_admin() || !is_404()) {
            $this->logger->warn('If REDIRECT_ALL_REQUESTS is turned on then a regex redirect must be in place.');
        }
    }

    /**
     * Process the 404 path.
     * @return void
     */
    function process404() {
        if (!is_404() || is_admin()) {
            // SAFE_BAIL: not a 404 or in wp-admin - nothing for us to do.
            return;
        }
        ABJ404_Solution_RequestPhaseTimeline::stamp('abj404:404');

        // Read whether core's canonical redirect was still going to run, HERE,
        // because here is the only place the answer is true: this is inside
        // template_redirect, on a real front-end 404, ahead of core's priority
        // 10. Taking the same reading when the support report is assembled
        // would read an admin-ajax request, and a suppressor guarded by
        // `if (!is_admin())` is invisible from there. Bounded by construction:
        // the hot path computes a fingerprint and returns, and only a changed
        // (or day-old) hook set costs a write. See
        // ABJ404_Solution_CanonicalRedirectHookCensus.
        ABJ404_Solution_CanonicalRedirectHookCensus::recordFromFrontend404();

        // Self-heal a stale DB_VERSION on the frontend so end users get redirects
        // without needing an admin visit (task 233). If recovery cannot close the
        // gap (lock held, cooldown active, or migration repeatedly throws), fall
        // through to a degraded redirect lookup (task 234) so manual redirects
        // keep serving instead of every 404 falling to the theme 404 page.
        $degradedMode = false;
        if (defined('ABJ404_VERSION')) {
            $options = $this->runtimeOptions->get(true);
            if (isset($options['DB_VERSION']) && $options['DB_VERSION'] != ABJ404_VERSION) {
                $options = $this->dbVersionRecovery->recoverIfStale($options);
                if (!isset($options['DB_VERSION']) || $options['DB_VERSION'] != ABJ404_VERSION) {
                    $degradedMode = true;
                }
            }
        }

        ABJ404_Solution_ServiceLocator::get('request_context')->process_start_time = ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        $userRequest = ABJ404_Solution_UserRequest::getInstance();
        if ($userRequest === null) {
            // SAFE_BAIL: no user request context - cannot resolve a URL to look up.
            return;
        }

        $this->answer404($userRequest, $degradedMode);
    }

    /**
     * What a visit to the request gets, decided the way the front end's listener decides it
     * ({@see abj404_404listener()}): the 404 walk when WordPress found nothing at the address, the regex rules
     * alone when it found something and the "redirect all requests" setting is on, and nothing else, so the
     * visitor gets the page WordPress found. A rule stored for an address a page answers is never reached by a
     * visit, so a caller that asks what a visit would get must not walk it. For a visit the listener is the
     * caller of these methods; a tool that only asks calls this, over collaborators that record instead of act.
     *
     * @param ABJ404_Solution_UserRequest $userRequest The request being answered.
     * @param bool $degradedMode See {@see answer404()}.
     * @return void
     */
    function answerRequest(ABJ404_Solution_UserRequest $userRequest, bool $degradedMode) {
        if (is_404()) {
            $this->answer404($userRequest, $degradedMode);
            return;
        }
        // The released options reader an update can leave in memory has no such method; read the same boot flag.
        $bootFlags = $GLOBALS['abj404_frontend_runtime_flags'] ?? null;
        $redirectsEveryRequest = method_exists($this->runtimeOptions, 'redirectsEveryRequest')
            ? $this->runtimeOptions->redirectsEveryRequest()
            : is_array($bootFlags) && !empty($bootFlags['redirect_all_requests']);
        if ($redirectsEveryRequest) {
            $this->processRedirectAllRequests();
            return;
        }
        $this->trace->reset();
        $this->trace->add('WordPress', 'Not a 404 - the page WordPress found is served', '');
        ABJ404_Solution_ForecastTrace::noteEnd($this->trace, ABJ404_Solution_ForecastTrace::END_SERVED);
    }

    /**
     * The visit's walk: the ordered steps that decide what a 404 request gets. Every step decides its answer
     * and then hands it to the collaborators that act on it (the response service sends it, the hit recorder
     * writes the log line), so a caller that builds this pipeline over collaborators that only record, as the
     * forecast does ({@see ABJ404_Solution_RedirectForecast}), walks the same steps in the same order without
     * acting. The walk leaves what it found on the trace: the rule that answered, or how it ended when none did.
     *
     * @param ABJ404_Solution_UserRequest $userRequest The request being answered.
     * @param bool $degradedMode True when the database version could not be brought up to date, so only the
     *     admin's own rules are looked up.
     * @return void
     */
    function answer404(ABJ404_Solution_UserRequest $userRequest, bool $degradedMode) {
        $pathOnly = $userRequest->getPath();
        $urlSlugOnly = $userRequest->getOnlyTheSlug();
        $this->requestIgnoreNormalizer->initializeIgnoreValues($pathOnly, $urlSlugOnly);
        $this->trace->reset();

        if (ABJ404_Solution_ServiceLocator::get('request_context')->ignore_donotprocess) {
            $this->trace->add('Ignore list', 'Matched - request ignored', '');
            ABJ404_Solution_ForecastTrace::noteEnd($this->trace, ABJ404_Solution_ForecastTrace::END_IGNORED);
            $this->hitRecorder->record($pathOnly, '404', 'ignore_donotprocess', null, $this->trace->getSteps());
            $this->telemetry->emitBenchmarkHeadersIfEnabled();
            // SAFE_BAIL: ignore_donotprocess matched - admin opted this UA out.
            return;
        }
        $this->trace->add('Ignore list', 'Not ignored');

        $requestedURL = $userRequest->getPathWithSortedQueryString();
        $requestedURLWithoutComments = $requestedURL;
        if ($this->f->strpos($requestedURL, '/comment-page-') !== false) {
            $withoutComments = $userRequest->getRequestURIWithoutCommentsPage();
            if (is_string($withoutComments)) {
                $requestedURLWithoutComments = $withoutComments;
            }
        }

        $options = $this->runtimeOptions->get();
        $autoRedirectsAreOn = !array_key_exists('auto_redirects', $options) || $options['auto_redirects'] == '1';

        if ($requestedURL != '') {
            if (method_exists($this->existingRedirectLookup, 'dispatchManualOrFindDeferredAutoOutcome')) {
                $existing = $this->existingRedirectLookup->dispatchManualOrFindDeferredAutoOutcome(
                    $requestedURL,
                    $requestedURLWithoutComments,
                    $options,
                    $degradedMode,
                    $this->trace
                );
                if ($existing['answered']) {
                    // The admin's own rule answered the request. Stop before a regex rule or an automatic guess
                    // can override it. The rule's hit is already logged, one row for the visit.
                    return;
                }
                $deferredAutoRedirect = $existing['deferredAuto'];
            } else {
                // The released lookup has only the old name. It ends the request itself when a manual rule answers.
                $deferredAutoRedirect = $this->existingRedirectLookup->dispatchManualOrFindDeferredAuto(
                    $requestedURL,
                    $requestedURLWithoutComments,
                    $options,
                    $degradedMode,
                    $this->trace
                );
            }

            $sentTo404Page = $this->dispatcher->tryRegexRedirect($options, $requestedURL, $this->trace);
            if ($sentTo404Page) {
                if (!$this->forecastHasAnswered()) {
                    $this->telemetry->emitBenchmarkHeadersIfEnabled();
                }
                return;
            }

            // Ranked between the admin's own rules and the plugin's guesses.
            // Manual and regex rules above have already dispatched and exited,
            // so admin intent still wins; below this line every candidate is
            // something the plugin inferred, and WordPress's own canonical
            // answer beats an inference. Running here also means a stale AUTO
            // row invented for one of these URLs before the class was
            // recognized stops being served, without the admin deleting it.
            if ($this->canonicalPaginationRedirect->redirectIfCanonicalizable($requestedURL, $options, $this->trace)) {
                if (!$this->forecastHasAnswered()) {
                    $this->telemetry->emitBenchmarkHeadersIfEnabled();
                }
                return;
            }

            if ($deferredAutoRedirect !== null) {
                // A loop refusal falls through to the normal 404 path. An accepted response ends the walk.
                if ($this->dispatcher->processRedirect($requestedURL, $deferredAutoRedirect, 'existing', $this->trace)) {
                    return;
                }
            }

            if ($autoRedirectsAreOn) {
                $this->autoRedirectHandler->promoteAndRedirectIfMatched($requestedURL, $urlSlugOnly, $options, $this->trace);
            }
        } else {
            $redirect = $this->existingRedirectLookup->lookupForEmptyUrl($requestedURL, $options, $degradedMode);
            $this->dispatcher->handleEmptyUrlSinglePageRedirect($requestedURL, $redirect, $options, $this->trace);
        }
        if ($this->forecastHasAnswered()) {
            return;
        }

        ABJ404_Solution_RequestPhaseTimeline::stamp('abj404:after_match');
        $this->wpGuessFallback->tryFallback($autoRedirectsAreOn, $requestedURL, $options, $this->trace);
        if ($this->forecastHasAnswered()) {
            return;
        }

        // tryNormalPostQuery() creates an AUTO redirect for a ?p=N request, so it
        // belongs to the same option as the other redirect-creating steps above.
        if ($autoRedirectsAreOn) {
            $this->requestIgnoreNormalizer->tryNormalPostQuery($options, $this->trace);
            if ($this->forecastHasAnswered()) {
                return;
            }
        }
        $this->trace->add('Result', 'No redirect - showed 404 page');
        ABJ404_Solution_ForecastTrace::noteEnd($this->trace, ABJ404_Solution_ForecastTrace::END_NO_RULE);
        // Recording the hit is independent of auto_redirects: the option only
        // decides whether the plugin may create redirects. Every plain 404
        // therefore reaches the Logs tab through this one call.
        $this->hitRecorder->record($requestedURL, '404', 'gave up.', null, $this->trace->getSteps());
        $this->telemetry->emitBenchmarkHeadersIfEnabled();
        $this->notFoundResponse->sendTo404Page(
            $requestedURL,
            $autoRedirectsAreOn ? '' : 'Do not create redirects per the options.',
            true,
            $options
        );
    }

    /**
     * A recorded answer ends a forecast at the same step that would end a visit.
     *
     * @phpstan-impure The redirect fallbacks can record an outcome between calls.
     */
    private function forecastHasAnswered(): bool {
        return $this->notFoundResponse instanceof ABJ404_Solution_ForecastNotFoundResponse
            && $this->notFoundResponse->outcome() !== null;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FrontendRequestPipeline::class);
}
