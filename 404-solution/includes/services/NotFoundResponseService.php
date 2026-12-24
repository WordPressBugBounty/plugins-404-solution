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
 * Dispatches unresolved frontend requests to the configured 404 response path.
 */
class ABJ404_Solution_NotFoundResponseService {

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    private $redirectsRepo;

    /** @var ABJ404_Solution_LogWriteInterface */
    private $logsRepo;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_PluginLogicOptionsResolver */
    private $optionsRepository;

    /** @var ABJ404_Solution_PreviousRequestCookieTracker */
    private $previousRequestCookieTracker;

    /** @var ABJ404_Solution_RedirectLoopGuard */
    protected $loopGuard;

    /** @var ABJ404_Solution_NearMissRecorder */
    private $nearMissRecorder;

    /**
     * @param ABJ404_Solution_NotFoundResponseDependencies|null $deps
     */
    function __construct(?ABJ404_Solution_NotFoundResponseDependencies $deps = null) {
        $deps = $deps ?? new ABJ404_Solution_NotFoundResponseDependencies();
        $this->f = $deps->functions !== null ? $deps->functions : ABJ404_Solution_ServiceLocator::get('functions');
        $this->redirectsRepo = $deps->redirectsRepo !== null ? $deps->redirectsRepo : ABJ404_Solution_ServiceLocator::get('redirects_repository');
        $this->logsRepo = $deps->logsRepo !== null ? $deps->logsRepo : ABJ404_Solution_ServiceLocator::get('logs_repository');
        $this->logger = $deps->logging !== null ? $deps->logging : ABJ404_Solution_ServiceLocator::get('logging');
        $this->optionsRepository = $deps->optionsRepository !== null ? $deps->optionsRepository : ABJ404_Solution_ServiceLocator::get('options_repository');
        $this->previousRequestCookieTracker = $deps->previousRequestCookieTracker
            ?? ABJ404_Solution_ServiceLocator::get('previous_request_cookie_tracker');
        $this->nearMissRecorder = $deps->nearMissRecorder ?? ABJ404_Solution_ServiceLocator::get('near_miss_recorder');
        $this->loopGuard = new ABJ404_Solution_RedirectLoopGuard(
            $this->f, $this->logger, $this->previousRequestCookieTracker
        );
    }

    /**
     * Decide where a request that no rule answered is sent: the user-specified 404 page when the admin chose
     * one and it is published, otherwise nowhere (the theme answers 404). The one place the choice is made, so
     * a visit and the forecast of a visit ask the same question.
     *
     * @param array<string, mixed>|null $optionsOverride
     * @return array{options: array<string, mixed>, target: array{link: string, type: string, id: string, code: string}|null}
     *     options: the options the answer was decided from. target: the page to send the visitor to, or null.
     */
    protected function resolve404Answer(bool $useUserSpecified404, $optionsOverride): array {
        $options = $this->optionsAfterHealingSuggestionsPage(
            is_array($optionsOverride) ? $optionsOverride : $this->optionsRepository->getOptions()
        );

        $dest404pageRaw = isset($options['dest404page']) ? $options['dest404page'] : null;
        $dest404page = is_string($dest404pageRaw) ? $dest404pageRaw : (ABJ404_TYPE_404_DISPLAYED . '|' . ABJ404_TYPE_404_DISPLAYED);

        if (!$useUserSpecified404 || !$this->thereIsAUserSpecified404Page($dest404page)) {
            return array('options' => $options, 'target' => null);
        }

        $permalink = ABJ404_Solution_PermalinkResolver::permalinkInfoToArray($dest404page, 0, null, $options);
        if (!in_array($permalink['status'], array('publish', 'published'))) {
            $msg = __("The user specified 404 page wasn't found. Please update the user-specified 404 page on the Options page.",
                    '404-solution');
            $this->logger->infoMessage($msg);
            return array('options' => $options, 'target' => null);
        }

        return array('options' => $options, 'target' => array(
            'type' => is_scalar($permalink['type']) ? (string)$permalink['type'] : '',
            'id' => is_scalar($permalink['id']) ? (string)$permalink['id'] : '',
            'link' => is_scalar($permalink['link']) ? (string)$permalink['link'] : '',
            'code' => is_scalar($options['default_redirect']) ? (string)$options['default_redirect'] : '301',
        ));
    }

    /**
     * Recreates a deleted suggestions page before the choice reads the options that name it; a method of its
     * own so the forecast of a visit, which repairs nothing, can skip it.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    protected function optionsAfterHealingSuggestionsPage(array $options): array {
        if (($options['dest404_behavior'] ?? '') !== 'suggest') {
            return $options;
        }
        $systemPage = ABJ404_Solution_SystemPage::getInstance();
        if ($systemPage->systemPageExists()) {
            return $options;
        }
        $systemPage->handleSystemPageDeleted();
        return $this->optionsRepository->getOptions(true);
    }

    /**
     * @param string $requestedURL
     * @param string $reason
     * @param bool $useUserSpecified404
     * @param array<string, mixed>|null $optionsOverride
     * @return void
     */
    function sendTo404Page(string $requestedURL, string $reason = '', bool $useUserSpecified404 = true, $optionsOverride = null): void {
        $answer = $this->resolve404Answer($useUserSpecified404, $optionsOverride);
        $options = $answer['options'];
        $target = $answer['target'];

        if ($target !== null) {
            $pLink = $target['link'];
            $this->captureNotFoundIfEnabled($options, array(
                'requestedURL' => $requestedURL,
                'type' => $target['type'],
                'finalDest' => $target['id'],
                'code' => $target['code'],
            ));

            $this->logsRepo->logRedirectHit(ABJ404_Solution_RedirectHitLogEntry::create($requestedURL, $pLink, 'user specified 404 page. ' . $reason));

            // A request that runs while the plugin updates can still hold the previous release's tracker, which sets this
            // cookie where the caller stood (through 4.4.2) and has no method for it. That one visitor's custom 404 page
            // then renders without the 404 status cookie; the redirect itself is unaffected.
            if (method_exists($this->previousRequestCookieTracker, 'markSentToCustom404Page')) {
                $this->previousRequestCookieTracker->markSentToCustom404Page();
            }

            if (!$this->forceRedirect(esc_url_raw($pLink), (int)$target['code'])) {
                // The redirect was refused (it would loop back to the page being asked for), so nothing
                // is sent and the theme shows its own 404. The row written above says the visitor was
                // redirected, and the log keeps one row per visit (the last hit wins), so it is replaced
                // by the one that describes the response the visitor got.
                $this->logsRepo->logRedirectHit(ABJ404_Solution_RedirectHitLogEntry::create($requestedURL, '404', trim('gave up. ' . $reason)));
            }
            return;
        }

        $defRedir2 = is_scalar($options['default_redirect'] ?? null) ? (string)$options['default_redirect'] : '301';
        $captureEnabled = $this->captureNotFoundIfEnabled($options, array(
            'requestedURL' => $requestedURL,
            'type' => (string)ABJ404_TYPE_404_DISPLAYED,
            'finalDest' => (string)ABJ404_TYPE_404_DISPLAYED,
            'code' => $defRedir2,
        ));
        if (!$captureEnabled) {
            $optionsJson = json_encode($options);
            $this->logger->debugMessage("No permalink found to redirect to. capture_404 is off. Requested URL: " . $requestedURL .
                    " | Redirect: (none)" . " | is_single(): " . is_single() . " | " .
                    "is_page(): " . is_page() . " | is_feed(): " . is_feed() . " | is_trackback(): " .
                    is_trackback() . " | is_preview(): " . is_preview() . " | options: " . wp_kses_post(is_string($optionsJson) ? $optionsJson : ''));
        }
    }

    /**
     * The one place a frontend 404 becomes a captured row, and the one place the
     * "Collect incoming 404 URLs" setting (`capture_404`) is honoured for it: an
     * admin who turned capture off is asking for no captured rows at all,
     * whether the visitor is then sent to a user-specified 404 page or shown the
     * default 404. A URL that already has a redirect row is not captured again.
     *
     * @param array<string, mixed> $options
     * @param array{requestedURL: string, type: string, finalDest: string, code: string} $fields
     * @return bool true when capture is enabled (a row was written if the URL had none), false when it is off
     */
    private function captureNotFoundIfEnabled(array $options, array $fields): bool {
        if (($options['capture_404'] ?? null) != '1') {
            return false;
        }

        $redirect = $this->redirectsRepo->getExistingRedirectForURL(
            ABJ404_Solution_ServiceLocator::get('query_string_helper')->routingKey($fields['requestedURL']));
        if (!isset($redirect['id']) || $redirect['id'] == 0) {
            $this->redirectsRepo->setupRedirectIfSourceAbsent($this->capturedRedirectSpec($fields));
        }
        return true;
    }

    /**
     * Build the insert for a captured 404, stamped with the confidence score of
     * the best match the engines found and rejected for this URL.
     *
     * A captured row is not a manual redirect: when automatic matching ran and
     * came close, the score is the one number that tells the admin why the URL
     * was captured rather than redirected, and the Captured tab has had a
     * Confidence column, a badge template and two covering indexes waiting for
     * it. When no near miss was recorded -- automatic matching is off, or
     * nothing scored at all -- score and engine stay null, which is the honest
     * answer and what the Score column's no-score branch renders.
     *
     * @param array{requestedURL: string, type: string, finalDest: string, code: string} $fields
     * @return ABJ404_Solution_RedirectSpec
     */
    private function capturedRedirectSpec(array $fields): ABJ404_Solution_RedirectSpec {
        $nearMiss = $this->nearMissRecorder->getBestFor($fields['requestedURL']);

        return ABJ404_Solution_RedirectSpec::fromArray(array(
            'fromURL' => $fields['requestedURL'],
            'status' => (string)ABJ404_STATUS_CAPTURED,
            'type' => $fields['type'],
            'finalDest' => $fields['finalDest'],
            'code' => $fields['code'],
            'disabled' => 0,
            'engine' => $nearMiss !== null ? $nearMiss->getEngineName() : null,
            'score' => $nearMiss !== null ? $nearMiss->getScore() : null,
        ));
    }

    /** @param string|null $dest404page @return bool */
    function thereIsAUserSpecified404Page($dest404page): bool {
        return $dest404page != null
            && $dest404page !== (ABJ404_TYPE_404_DISPLAYED . '|' . ABJ404_TYPE_404_DISPLAYED)
            && $dest404page !== (string)ABJ404_TYPE_404_DISPLAYED;
    }

    /** @return string */
    function getCommentPartAndQueryPartOfRequest() {
        $requestUri = RequestInput::server()->literal('REQUEST_URI') ?? '';
        if ($requestUri !== '' &&
                strpos($requestUri, '?') === false &&
                strpos($requestUri, '/comment-page-') === false) {
            return '';
        }

        $userRequest = ABJ404_Solution_UserRequest::getInstance();
        if ($userRequest === null) {
            return '';
        }
        $queryString = $userRequest->getQueryString();
        $queryParts = ABJ404_Solution_ServiceLocator::get('query_string_helper')->removePageIDFromQueryString(is_string($queryString) ? $queryString : '');
        $queryParts = ($queryParts == '') ? '' : '?' . $queryParts;
        $commentPart = $userRequest->getCommentPagePart();
        return (is_string($commentPart) ? $commentPart : '') . $queryParts;
    }

    /**
     * @param string $location
     * @param int $status
     * @param int|string $type only 0 for sending to a 404 page
     * @param string $requestedURL
     * @param bool $isCustom404
     * @return bool true if the user is sent to the default 404 page.
     */
    function forceRedirect(string $location, int $status = 302, $type = -1, string $requestedURL = '', bool $isCustom404 = false, ?string $queryMode = null): bool {
        if ($status === 410) {
            return $this->sendGoneStatusResponse(
                410,
                'gone410.html',
                esc_html__('This content has been permanently removed.', '404-solution'),
                esc_html__('The page you requested no longer exists and has not been moved to a new location.', '404-solution')
            );
        }

        if ($status === 451) {
            return $this->sendGoneStatusResponse(
                451,
                'gone451.html',
                esc_html__('451 Unavailable For Legal Reasons', '404-solution'),
                esc_html__('This content is unavailable due to a legal demand.', '404-solution')
            );
        }

        $pluginLogic = ABJ404_Solution_ServiceLocator::get('plugin_logic');
        if ($status === 0) {
            $finalDestination = $location;
        } else if (is_object($pluginLogic) && method_exists($pluginLogic, 'pageOrdering')) {
            $finalDestination = $pluginLogic->pageOrdering()
                ->buildFinalRedirectDestination($location, $requestedURL, $isCustom404, $queryMode);
        } else {
            $finalDestination = ABJ404_Solution_DestinationUrlSuffix::appendRequestSuffix(
                (string)$location,
                $this->getCommentPartAndQueryPartOfRequest(),
                $queryMode
            );
        }

        $finalDestination = $this->terminatingDestination($finalDestination, $location, $status);
        if ($finalDestination === false) {
            return false;
        }

        if ($status === 0 && $finalDestination !== '') {
            return $this->sendMetaRefreshResponse($finalDestination);
        }

        if ($type == ABJ404_TYPE_404_DISPLAYED) {
            $this->sendTo404Page($requestedURL, '', false);
            return true;
        }

        if (is_object($this->previousRequestCookieTracker)) {
            $this->previousRequestCookieTracker->setCookieWithPreviousRequest();
        }
        if ($this->responseHeadersOpen()) {
            return $this->sendHeaderRedirect($finalDestination, $status);
        }

        return $this->sendJavaScriptRedirectFallback($finalDestination);
    }

    /**
     * Emit the canonical pagination 301 ({@see ABJ404_Solution_CanonicalPaginationRedirect}), not through
     * forceRedirect(), which would re-attach the `?page=1` it exists to remove. True when the Location was accepted.
     */
    public function sendCanonicalRedirect(string $canonicalUrl): bool {
        if (!$this->responseHeadersOpen()) {
            $this->logger->warn('Canonical pagination redirect to "' . $canonicalUrl . '" skipped: headers were already sent.');
            return false;
        }
        if (function_exists('abj404_benchmark_emit_headers')) {
            abj404_benchmark_emit_headers();
        }
        if (!$this->permitsCanonicalDestination($canonicalUrl)) {
            return false;
        }
        return $this->sendCanonicalLocation($canonicalUrl);
    }

    /** The loop guard's verdict on the canonical destination, with the notice a visit queues on a refusal. */
    protected function permitsCanonicalDestination(string $canonicalUrl): bool {
        return ABJ404_Solution_RedirectLoopGuard::permitsDestination($canonicalUrl);
    }

    /** The write of the canonical 301, a method of its own so the forecast of a visit records it instead. */
    protected function sendCanonicalLocation(string $canonicalUrl): bool {
        if (wp_safe_redirect($canonicalUrl, 301, ABJ404_NAME) === false) {
            $this->logger->warn('Canonical pagination redirect to "' . $canonicalUrl .
                '" was rejected by WordPress; continuing normal 404 handling. Status: 301, source: ' . ABJ404_NAME . '.');
            return false;
        }
        $this->logger->debugMessage('WordPress canonical redirect: ' . $canonicalUrl);
        return true;
    }

    /**
     * The loop guard's verdict, with what a visit says about a refusal (a log line, an admin notice); the
     * forecast of a visit judges without saying anything.
     *
     * @return string|false The destination that terminates, or false when the redirect is refused.
     */
    protected function terminatingDestination(string $finalDestination, string $location, int $status) {
        return $this->loopGuard->terminatingDestination(array(
            'finalDestination' => $finalDestination,
            'location' => $location,
        ));
    }

    /** Whether the response head can still be written (a header redirect, else the script fallback). */
    protected function responseHeadersOpen(): bool {
        return !headers_sent();
    }

    /**
     * The three protected methods that follow write the response and end the request (exit) in production;
     * the forecast of a visit records what they would send, so the decision above them stays single.
     *
     * @return bool Never returns in production (the request ends).
     */
    protected function sendGoneStatusResponse(int $status, string $templateFile, string $heading, string $message): bool {
        status_header($status);
        $templatePath = dirname(__DIR__) . '/html/' . $templateFile;
        if (file_exists($templatePath)) {
            $siteName = function_exists('get_bloginfo') ? get_bloginfo('name') : '';
            $siteUrl  = function_exists('home_url') ? home_url('/') : '/';
            $templateContent = file_get_contents($templatePath);
            if (is_string($templateContent)) {
                // One pass (KD-596): a site name holding another token is shown as typed.
                ABJ404_Solution_TemplateOutput::emit(strtr($templateContent, array(
                    '{site_name}' => esc_html($siteName),
                    '{site_url}' => esc_url($siteUrl),
                    '{heading}' => $heading,
                    '{message}' => $message,
                    '{back_home}' => esc_html__('Back to home page', '404-solution'),
                )));
            }
        }
        exit;
    }

    /** @return bool Never returns in production (the request ends). */
    protected function sendMetaRefreshResponse(string $location): bool {
        status_header(200);
        $templatePath = dirname(__DIR__) . '/html/metaRefresh.html';
        $templateContent = file_exists($templatePath) ? file_get_contents($templatePath) : false;
        if (is_string($templateContent)) {
            // One pass (KD-596): the redirect destination in {url} is never re-scanned for {title} or {message}.
            ABJ404_Solution_TemplateOutput::emit(strtr($templateContent, array(
                '{url}' => esc_url($location),
                '{delay}' => '0',
                '{title}' => esc_html__('Redirecting...', '404-solution'),
                '{message}' => esc_html__('You are being redirected. Click the link if not redirected automatically.', '404-solution'),
            )));
        }
        exit;
    }

    protected function sendHeaderRedirect(string $finalDestination, int $status): bool {
        if (function_exists('abj404_benchmark_emit_headers')) {
            try {
                abj404_benchmark_emit_headers();
            } catch (Throwable $e) {
                $this->warnBenchmarkHeaderFailure($e);
            }
        }

        $allowedRedirectHostFilter = $this->addAllowedRedirectHostFilter($finalDestination);
        try {
            wp_safe_redirect($finalDestination, $status, ABJ404_NAME);
        } finally {
            if ($allowedRedirectHostFilter !== null) {
                remove_filter('allowed_redirect_hosts', $allowedRedirectHostFilter, 10);
            }
        }
        if (!apply_filters('abj404_should_exit', true, array('source' => 'forceRedirect_header'))) {
            return false;
        }
        exit;
    }

    private function addAllowedRedirectHostFilter(string $finalDestination): ?callable {
        $destHost = parse_url($finalDestination, PHP_URL_HOST);
        if (!is_string($destHost) || $destHost === '') {
            return null;
        }

        $allowedRedirectHostFilter = static function($hosts) use ($destHost) {
            $normalizedHosts = array();
            if (is_array($hosts)) {
                foreach ($hosts as $host) {
                    if (is_scalar($host) || $host === null || (is_object($host) && method_exists($host, '__toString'))) {
                        $normalizedHosts[] = (string)$host;
                    }
                }
            }
            $normalizedHosts[] = strtolower($destHost);
            return array_values(array_unique($normalizedHosts));
        };
        ABJ404_Solution_GuardedHooks::addFilter('allowed_redirect_hosts', $allowedRedirectHostFilter, 10, 1);

        return $allowedRedirectHostFilter;
    }

    private function sendJavaScriptRedirectFallback(string $finalDestination): bool {
        if (function_exists('abj404_benchmark_emit_headers')) {
            abj404_benchmark_emit_headers();
        }
        $template = ABJ404_Solution_FileSystemService::readFileContents(
            dirname(__DIR__) . '/html/notFoundRedirectFallback.html',
            false
        );
        ABJ404_Solution_TemplateOutput::emit($this->f->str_replace(
            array('{destination_json}', '{destination_url}', '{destination_label}'),
            array(
                (string)wp_json_encode($finalDestination, ABJ404_Solution_TemplateOutput::JSON_HEX_FLAGS),
                esc_url($finalDestination),
                esc_html($finalDestination),
            ),
            $template
        ));
        if (!apply_filters('abj404_should_exit', true, array('source' => 'forceRedirect_js'))) {
            return false;
        }
        exit;
    }

    private function warnBenchmarkHeaderFailure(Throwable $e): void {
        $message = 'abj404_benchmark_emit_headers failed: ' . $e->getMessage();
        if (is_object($this->logger) && method_exists($this->logger, 'warn')) {
            $this->logger->warn($message);
            return;
        }

        abj404_logPhpFallback('service-resolution-fallback', $message);
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NotFoundResponseService::class);
}
