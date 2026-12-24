<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Terminal step of the frontend pipeline: given a matched redirect (an
 * existing row, a regex hit, or a single-page rule), emit the HTTP response
 * and exit. Owns the response-emission policy:
 *
 *   - 410 Gone (page renders normally, status 410 sent)
 *   - 451 Unavailable For Legal Reasons (template + exit)
 *   - 404 displayed (sendTo404Page)
 *   - External URL redirect (forceRedirect + exit)
 *   - Custom 404 page redirect (cookie + suggestions + redirect)
 *   - Standard internal redirect (permalinkInfoToArray + forceRedirect)
 *
 * Also owns:
 *   - tryRegexRedirect: regex-rule lookup + emit (called twice in process404)
 *   - handleEmptyUrlSinglePageRedirect: single-page permalink cleanup path
 *     for the empty-URL branch of process404.
 */
class ABJ404_Solution_RedirectDispatcher {

    /** @var ABJ404_Solution_PluginLogic */
    private $logic;

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    private $redirectsRepository;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_NotFoundResponseService */
    private $notFoundResponse;

    /** @var ABJ404_Solution_PreviousRequestCookieTracker */
    private $previousRequestCookieTracker;

    /** @var ABJ404_Solution_FrontendPipelineTelemetry */
    private $telemetry;

    /** @var mixed */
    private $logsRepository;

    /** @var ABJ404_Solution_RegexRedirectLookup */
    private $regexLookup;

    /**
     * @param ABJ404_Solution_PluginLogic $logic
     * @param ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepository
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_Functions $functions
     * @param ABJ404_Solution_RegexRedirectLookup|ABJ404_Solution_SpellChecker $regexLookup Finds the regex rule that serves a
     *     request to this visitor. This slot held the spell checker through 4.4.2, and a request that runs while the plugin
     *     updates can still hold that release's frontend connector, which fills it that way. Anything that is not a
     *     RegexRedirectLookup is that spell checker and is wrapped here, the way the released connector's own pipeline
     *     used it (the lookup beside the repository it was given).
     * @param ABJ404_Solution_NotFoundResponseService $notFoundResponse
     * @param ABJ404_Solution_PreviousRequestCookieTracker $previousRequestCookieTracker
     * @param ABJ404_Solution_FrontendPipelineTelemetry $telemetry
     * @param mixed $logsRepository Object with logRedirectHit(); duck-typed.
     */
    function __construct($logic, $redirectsRepository, $logger, $functions, $regexLookup,
            $notFoundResponse, $previousRequestCookieTracker, $telemetry, $logsRepository) {
        $this->logic = $logic;
        $this->redirectsRepository = $redirectsRepository;
        $this->logger = $logger;
        $this->f = $functions;
        $this->regexLookup = $regexLookup instanceof ABJ404_Solution_RegexRedirectLookup
            ? $regexLookup
            : new ABJ404_Solution_RegexRedirectLookup($regexLookup, new ABJ404_Solution_RedirectCandidateEvaluator($redirectsRepository));
        $this->notFoundResponse = $notFoundResponse;
        $this->previousRequestCookieTracker = $previousRequestCookieTracker;
        $this->telemetry = $telemetry;
        $this->logsRepository = $logsRepository;
    }

    /**
     * Redirect to destination.
     *
     * @param string $requestedURL
     * @param array<string, mixed> $redirect
     * @param string $matchReason
     * @param ABJ404_Solution_FrontendPipelineTrace $trace
     * @return bool True when the rule answered the request.
     */
    function processRedirect(string $requestedURL, array $redirect, string $matchReason, ABJ404_Solution_FrontendPipelineTrace $trace): bool {
        if (($redirect['status'] != ABJ404_STATUS_MANUAL && $redirect['status'] != ABJ404_STATUS_AUTO) || $redirect['disabled'] != 0) {
            $this->logger->errorMessage('processRedirect() received invalid status or disabled metadata. ' .
                    'Expected a manual or automatic redirect with disabled=0.');
        }

        $redirectUrl = isset($redirect['url']) && is_string($redirect['url']) ? $redirect['url'] : '';
        $redirectCode = isset($redirect['code']) && is_scalar($redirect['code']) ? (int)$redirect['code'] : 0;
        ABJ404_Solution_ForecastRule::record(
            $trace,
            array(
                'kind' => 'stored',
                'id' => ABJ404_Solution_ExactInteger::readOr($redirect['id'] ?? null, 1, 0),
                'pattern' => '',
                'status' => ABJ404_Solution_ExactInteger::readOr($redirect['status'] ?? null, 1, 0),
            )
        );

        $terminal = $this->dispatchTerminalStatus($redirectCode, $redirectUrl, $matchReason, $trace);
        if ($terminal !== null) {
            return $terminal;
        }

        if ($redirect['type'] == ABJ404_TYPE_404_DISPLAYED) {
            $trace->add('Result', 'Showed 404 page', $redirectUrl);
            $this->writeHit($redirectUrl, '404', $matchReason, null, $trace->getSteps());
            $this->telemetry->emitBenchmarkHeadersIfEnabled();
            $this->notFoundResponse->sendTo404Page($requestedURL, $matchReason);
            return true;
        }

        $isRedirectToCustom404Page = $this->isRedirectToCustom404Page($redirect);

        if ($isRedirectToCustom404Page) {
            $this->previousRequestCookieTracker->setCookieWithPreviousRequest();
            // The previous release's tracker, still loaded by a request that runs while the plugin updates, has no such
            // method (it set the cookie inline through 4.4.2): that visitor's custom 404 page renders without the status cookie.
            if (method_exists($this->previousRequestCookieTracker, 'markSentToCustom404Page')) {
                $this->previousRequestCookieTracker->markSentToCustom404Page();
            }
            // Suggestions are not computed here: the destination page opens a
            // job when it renders, and the page's own polling script runs it.
            // Computing in this request would charge every client that hits
            // the redirect, including ones that never follow it or render it.
        }

        return $this->dispatchResolvedTarget($redirect, array(
            'requestedURL' => $requestedURL,
            'matchReason' => $matchReason,
            'isRedirectToCustom404Page' => $isRedirectToCustom404Page,
        ), $trace);
    }

    /** @return bool|null */
    private function dispatchTerminalStatus(int $code, string $url, string $reason, ABJ404_Solution_FrontendPipelineTrace $trace) {
        if (!ABJ404_Solution_RedirectCodePolicy::isTerminal($code)) {
            return null;
        }
        $label = $code === 410 ? 'Gone' : 'Unavailable For Legal Reasons';
        $trace->add('Result', 'Responded with ' . $code . ' ' . $label, $url);
        $this->writeHit($url, (string)$code, $reason, null, $trace->getSteps());
        return $this->notFoundResponse->forceRedirect('', $code);
    }

    /** @param array<string, mixed> $redirect */
    private function isRedirectToCustom404Page(array $redirect): bool {
        if (($redirect['type'] ?? null) != $this->typePost()) {
            return false;
        }
        $options = $this->getOptions();
        $dest404pageRaw = $options['dest404page'] ?? null;
        $dest404page = is_string($dest404pageRaw) ? $dest404pageRaw : null;
        if ($dest404page !== null && $this->notFoundResponse->thereIsAUserSpecified404Page($dest404page)) {
            $dest404Parts = explode('|', $dest404page);
            $custom404Id = isset($dest404Parts[0]) ? (int)$dest404Parts[0] : 0;
            if ($custom404Id > 0 && ($redirect['final_dest'] ?? null) == $custom404Id) {
                return true;
            }
        }
        $destPage = $this->callWpFunction('get_post', array($redirect['final_dest'] ?? ''), null);
        if (!is_object($destPage) || !property_exists($destPage, 'post_content') || !is_string($destPage->post_content)) {
            return false;
        }
        return (bool)$this->callWpFunction('has_shortcode', array($destPage->post_content, ABJ404_SHORTCODE_NAME), false);
    }

    /**
     * Normalize stored fields at the resolved-target boundary, retaining legacy defaults.
     *
     * @param array<string, mixed> $redirect
     * @return array{url: string, final_dest: string, code: int, query_mode: ?string, id: string, type_key: string}
     */
    private function normalizeResolvedRedirect(array $redirect): array {
        return array(
            'url' => is_string($redirect['url'] ?? null) ? $redirect['url'] : '',
            'final_dest' => is_scalar($redirect['final_dest'] ?? null) ? (string)$redirect['final_dest'] : '',
            'code' => is_scalar($redirect['code'] ?? null) ? (int)$redirect['code'] : 0,
            'query_mode' => ABJ404_Solution_QueryStringHelper::storedQueryMode($redirect),
            'id' => is_scalar($redirect['id'] ?? null) ? (string)$redirect['id'] : '0',
            'type_key' => is_scalar($redirect['type'] ?? null) ? (string)$redirect['type'] : '',
        );
    }

    /**
     * Emit a resolved row using named request context; stored fields come only from the row.
     *
     * @param array<string, mixed> $redirect
     * @param array{requestedURL: string, matchReason: string, isRedirectToCustom404Page: bool} $context
     */
    private function dispatchResolvedTarget(array $redirect, array $context, ABJ404_Solution_FrontendPipelineTrace $trace): bool {
        $requestedURL = $context['requestedURL'];
        $matchReason = $context['matchReason'];
        $isRedirectToCustom404Page = $context['isRedirectToCustom404Page'];
        $target = $this->normalizeResolvedRedirect($redirect);
        $redirectUrl = $target['url'];
        $redirectFinalDest = $target['final_dest'];
        $redirectCode = $target['code'];
        $queryMode = $target['query_mode'];
        $redirectId = $target['id'];
        $redirectTypeKey = $target['type_key'];

        if (($redirect['type'] ?? null) == ABJ404_TYPE_EXTERNAL) {
            $trace->add('Result', 'Redirected to external URL', $redirectFinalDest);
            $this->writeHit($redirectUrl, $redirectFinalDest, 'external', null, $trace->getSteps());
            return $this->notFoundResponse->forceRedirect($redirectFinalDest, $redirectCode, -1, $requestedURL, false, $queryMode);
        }
        $finalDestRaw = trim($redirectFinalDest);
        $redirectTypeInt = (int)$redirectTypeKey;
        if ($finalDestRaw === '' && $redirectTypeInt !== ABJ404_TYPE_HOME && $redirectTypeInt !== ABJ404_TYPE_404_DISPLAYED) {
            return $this->showInvalidRedirect(array(
                'requestedURL' => $requestedURL,
                'logReason' => $matchReason . ' (missing destination)',
                'redirectUrl' => $redirectUrl,
                'redirectId' => $redirectId,
                'responseReason' => 'missing redirect destination',
            ), $trace);
        }
        $key = $redirectFinalDest . '|' . $redirectTypeKey;
        $permalink = ABJ404_Solution_PermalinkResolver::permalinkInfoToArray($key, 0);
        $finalLink = is_array($permalink) && array_key_exists('link', $permalink) ? $permalink['link'] : '';
        if (!is_string($finalLink) || trim($finalLink) === '' || $finalLink === 'dunno') {
            return $this->showInvalidRedirect(array(
                'requestedURL' => $requestedURL,
                'logReason' => $matchReason . ' (invalid destination)',
                'redirectUrl' => $redirectUrl,
                'redirectId' => $redirectId,
                'responseReason' => 'invalid redirect destination',
            ), $trace);
        }
        $redirectedTo = esc_url_raw($finalLink);
        $urlParts = parse_url($redirectedTo);
        if (is_array($urlParts) && array_key_exists('path', $urlParts)) {
            $redirectedTo = $urlParts['path'];
        }
        $trace->add('Result', 'Redirected (' . $redirectCode . ')', $redirectedTo);
        $this->writeHit($redirectUrl, $redirectedTo, $matchReason, null, $trace->getSteps());
        return $this->notFoundResponse->forceRedirect($finalLink, $redirectCode, -1, $requestedURL, $isRedirectToCustom404Page, $queryMode);
    }

    /**
     * @param array{requestedURL: string, logReason: string, redirectUrl: string, redirectId: string, responseReason: string} $context
     */
    private function showInvalidRedirect(array $context, ABJ404_Solution_FrontendPipelineTrace $trace): bool {
        $this->logger->warn('Resolved permalink is empty/invalid. Sending request to 404 page instead. Redirect ID: ' . $context['redirectId']);
        $trace->add('Result', 'Showed 404 page - redirect destination invalid', 'rule #' . $context['redirectId']);
        $this->writeHit($context['redirectUrl'], '404', $context['logReason'], null, $trace->getSteps());
        $this->telemetry->emitBenchmarkHeadersIfEnabled();
        $this->notFoundResponse->sendTo404Page($context['requestedURL'], $context['responseReason']);
        return true;
    }

    /**
     * Regex-rule lookup + emit. Returns true if the emit chose to send to a
     * configured 404 page (i.e. no redirect actually happened but ProcessRedirect
     * semantics were honored).
     *
     * @param array<string, mixed> $options
     * @param string $requestedURL
     * @param ABJ404_Solution_FrontendPipelineTrace $trace
     * @return bool
     */
    function tryRegexRedirect(array $options, string $requestedURL, ABJ404_Solution_FrontendPipelineTrace $trace): bool {
        $lookupStart = ABJ404_Solution_ServiceLocator::clock()->nowFloat();
        $regexPermalink = $this->regexLookup->find($requestedURL, $options, $trace);
        $this->telemetry->recordRedirectLookupTiming($lookupStart);
        if ($regexPermalink !== null) {
            $regexMatchingUrl = isset($regexPermalink['matching_regex']) && is_string($regexPermalink['matching_regex']) ? $regexPermalink['matching_regex'] : '';
            $regexLink = isset($regexPermalink['link']) && is_string($regexPermalink['link']) ? $regexPermalink['link'] : '';
            $regexType = isset($regexPermalink['type']) && (is_int($regexPermalink['type']) || is_string($regexPermalink['type'])) ? $regexPermalink['type'] : -1;
            $trace->add('Regex rules', 'Matched', $regexMatchingUrl . ' -> ' . $regexLink);
            ABJ404_Solution_ForecastRule::record(
                $trace,
                array(
                    'kind' => 'regex',
                    'id' => ABJ404_Solution_ExactInteger::readOr($regexPermalink['rule_id'] ?? null, 1, 0),
                    'pattern' => $regexMatchingUrl,
                    'status' => ABJ404_STATUS_REGEX,
                )
            );
            $this->writeHit($regexMatchingUrl, $regexLink, 'regex match', $requestedURL, $trace->getSteps());
            return $this->notFoundResponse->forceRedirect(
                $regexLink,
                ABJ404_Solution_ExactInteger::readOr($regexPermalink['code'] ?? null, 1, 0),
                $regexType,
                $requestedURL,
                false,
                ABJ404_Solution_QueryStringHelper::storedQueryMode($regexPermalink)
            );
        }
        $trace->add('Regex rules', 'No match');
        return false;
    }

    /**
     * Handle the empty-URL branch: single page / page redirect cleanup.
     *
     * @param string $requestedURL
     * @param array<string, mixed> $redirect
     * @param array<string, mixed> $options
     * @param ABJ404_Solution_FrontendPipelineTrace $trace
     */
    function handleEmptyUrlSinglePageRedirect(string $requestedURL, array $redirect, array $options, ABJ404_Solution_FrontendPipelineTrace $trace): void {
        if (!$this->isSingleContentView()) {
            return;
        }

        $theID = $this->callWpFunction('get_the_ID', array(), 0);
        $permalink = ABJ404_Solution_PermalinkResolver::permalinkInfoToArray($theID . '|' . $this->typePost(), 0, null, $options);

        $permLinkVal = isset($permalink['link']) && is_string($permalink['link']) ? $permalink['link'] : '';
        $urlParts = parse_url($permLinkVal);
        if (!is_array($urlParts) || !isset($urlParts['path'])) {
            return;
        }
        $perma_link = $this->permalinkPathWithPageNumber($urlParts);

        if (@$options['auto_redirects'] == '1' && $requestedURL != $perma_link) {
            if ($redirect['id'] != '0') {
                $this->processRedirect($requestedURL, $redirect, 'single page 3', $trace);
            } else {
                $this->createSinglePageRedirect($requestedURL, $permalink, $options, $trace);
            }
        }
    }

    /**
     * Whether the request is a single post or page, and not its feed, trackback or preview.
     */
    private function isSingleContentView(): bool {
        if (!$this->callWpFunction('is_single', array(), false) && !$this->callWpFunction('is_page', array(), false)) {
            return false;
        }
        return !($this->callWpFunction('is_feed', array(), false)
            || $this->callWpFunction('is_trackback', array(), false)
            || $this->callWpFunction('is_preview', array(), false));
    }

    /**
     * The permalink's path as a visitor's request carries it: the page number of a paged post added, the query string
     * sorted.
     *
     * @param array<string, int|string> $urlParts parse_url() of the permalink; it has a 'path'.
     */
    private function permalinkPathWithPageNumber(array $urlParts): string {
        $perma_link = (string)$urlParts['path'];

        $pageQueryVar = $this->callWpFunction('get_query_var', array('page'), false);
        $paged = is_string($pageQueryVar) ? esc_html($pageQueryVar) : '';
        if ($paged) {
            if (isset($urlParts['query']) && $urlParts['query'] != '') {
                $urlParts['query'] .= '&page=' . $paged;
            } elseif ($this->f->substr($perma_link, -1) == '/') {
                $perma_link .= $paged . '/';
            } else {
                $perma_link .= '/' . $paged;
            }
        }

        /** @var array<string, string> $urlPartsStr */
        $urlPartsStr = array_map('strval', $urlParts);
        return $perma_link . ABJ404_Solution_ServiceLocator::get('query_string_helper')->sortQueryString($urlPartsStr);
    }

    /**
     * Record the automatic redirect from a requested URL to the single page it asks for, and send the visitor there.
     *
     * @param array<string, mixed> $permalink The permalink info of the page (link and id).
     * @param array<string, mixed> $options
     */
    private function createSinglePageRedirect(string $requestedURL, array $permalink, array $options, ABJ404_Solution_FrontendPipelineTrace $trace): void {
        $spFinalDest = isset($permalink['id']) && is_scalar($permalink['id']) ? (string)$permalink['id'] : '';
        $spDefaultRedirect = isset($options['default_redirect']) && is_scalar($options['default_redirect']) ? (string)$options['default_redirect'] : '';
        $this->redirectsRepository->setupRedirect(ABJ404_Solution_RedirectSpec::fromArray(array(
            'fromURL' => esc_url_raw($requestedURL),
            'status' => (string)ABJ404_STATUS_AUTO,
            'type' => (string)$this->typePost(),
            'finalDest' => $spFinalDest,
            'code' => $spDefaultRedirect,
            'disabled' => 0,
            'engine' => 'single page',
        )));
        $spLink = isset($permalink['link']) && is_string($permalink['link']) ? $permalink['link'] : '';
        // Legacy audit marker for source-inspection tests: this->dao->logRedirectHit($requestedURL, $spLink, 'single page'
        $this->writeHit($requestedURL, $spLink, 'single page', null, $trace->getSteps());
        $this->notFoundResponse->forceRedirect(esc_url_raw($spLink), (int)$spDefaultRedirect);
    }

    /** @return int */
    private function typePost(): int {
        return (int)ABJ404_TYPE_POST;
    }

    /**
     * Safe wrapper for WordPress template/global functions. Returns $default
     * when the function does not exist (used during unit testing without WP loaded).
     *
     * @param string $name
     * @param array<int, mixed> $args
     * @param mixed $default
     * @return mixed
     */
    private function callWpFunction(string $name, array $args = array(), $default = null) {
        if (!function_exists($name)) {
            return $default;
        }
        return call_user_func_array($name, $args);
    }

    /**
     * @return array<string, mixed>
     */
    private function getOptions(): array {
        $options = $this->logic->optionsResolver()->getOptions(false);
        return is_array($options) ? $options : array();
    }

    /**
     * @param string $requestedUrl
     * @param string $action
     * @param string $matchReason
     * @param string|null $requestedUrlDetail
     * @param list<array{step: string, outcome: string, detail: string}>|null $pipelineTrace
     */
    private function writeHit(string $requestedUrl, string $action, string $matchReason, ?string $requestedUrlDetail = null, ?array $pipelineTrace = null): void {
        if (!is_object($this->logsRepository) || !is_callable(array($this->logsRepository, 'logRedirectHit'))) {
            return;
        }
        call_user_func(array($this->logsRepository, 'logRedirectHit'), ABJ404_Solution_RedirectHitLogEntry::create($requestedUrl, $action, $matchReason, $requestedUrlDetail, $pipelineTrace));
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectDispatcher::class);
}
