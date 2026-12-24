<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

// abj404-update-window-unreachable-file: only ABJ404_Solution_RedirectForecast builds it, and that class is itself unreachable from a request that began on a release before it
/**
 * The 404 response service of a forecast: it makes every decision the real one makes and records what it
 * would have sent instead of sending it.
 *
 * Everything that decides what the visitor gets (the destination, its translation, the request's query and
 * comment page appended to it, the loop guard, the user-specified 404 page) lives in
 * {@see ABJ404_Solution_NotFoundResponseService} and is inherited unchanged. What it writes goes to the
 * collaborators it is built over, which store nothing (a read-only redirects repository, a log writer that
 * discards, a cookie tracker that sets nothing); the leaves that would answer the visitor record the answer
 * and return success to the pipeline. A redirect the loop guard refuses records only the refusal and is
 * answered by whatever step comes next, exactly as a visit carries on after a refusal. The loop guard is asked
 * for its verdict only: the log line and the admin notice a visit gets are not written.
 */
class ABJ404_Solution_ForecastNotFoundResponse extends ABJ404_Solution_NotFoundResponseService {

    const REDIRECTED = 'redirected';
    const GONE = 'gone';
    const NOT_FOUND_PAGE = 'not_found_page';

    /** @var array{kind: string, location: string, status: int}|null */
    private $outcome = null;

    /** @var array{location: string, status: int}|null The last redirect the loop guard refused. */
    private $refusal = null;

    /**
     * @param ABJ404_Solution_PreviousRequestCookieTracker $tracker Shared with the dispatcher of the forecast.
     * @param ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepo The repository the capture of the
     *     404 would be written through.
     * @param ABJ404_Solution_LogWriteInterface $logsRepo The writer the hit of the 404 page would go to.
     */
    function __construct(ABJ404_Solution_PreviousRequestCookieTracker $tracker,
            ABJ404_Solution_RedirectsRepositoryInterface $redirectsRepo, ABJ404_Solution_LogWriteInterface $logsRepo) {
        parent::__construct(new ABJ404_Solution_NotFoundResponseDependencies(
            null, $redirectsRepo, $logsRepo, null, null, $tracker
        ));
    }

    /**
     * @return array{kind: string, location: string, status: int}|null What the visitor would have got, or null
     *     when nothing was sent. kind is REDIRECTED (location and status are the Location header and its
     *     status), GONE (status is 410 or 451) or NOT_FOUND_PAGE (the theme's 404 page, status 404).
     */
    function outcome(): ?array {
        return $this->outcome;
    }

    /**
     * @return array{location: string, status: int}|null The redirect the loop guard refused, when one was
     *     (the destination it would have sent the visitor to and the status), else null.
     */
    function refusal(): ?array {
        return $this->refusal;
    }

    /**
     * The verdict a visit gets, without the log line or the admin notice it also writes. What is refused is
     * remembered, so a report can say the redirect was refused because it loops rather than that none matched.
     */
    protected function terminatingDestination(string $finalDestination, string $location, int $status) {
        $destination = $this->loopGuard->judge(array(
            'finalDestination' => $finalDestination,
            'location' => $location,
        ))['destination'];
        if ($destination === false) {
            $this->refusal = array('location' => $finalDestination, 'status' => $status);
        }
        return $destination;
    }

    /** The canonical destination's verdict, with no notice queued for a refusal. */
    protected function permitsCanonicalDestination(string $canonicalUrl): bool {
        return $this->terminatingDestination($canonicalUrl, $canonicalUrl, 301) !== false;
    }

    /**
     * A forecast repairs nothing: a deleted suggestions page is not recreated, the options are read as stored.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    protected function optionsAfterHealingSuggestionsPage(array $options): array {
        return $options;
    }

    /**
     * Where a request that no rule answered is sent, when it is sent anywhere: the same choice a visit makes
     * (the capture row and the hit it writes go to the collaborators that store nothing). A redirect to the
     * custom 404 page that the loop guard refuses belongs to no rule, so it is not kept as the refusal of the
     * rule that came before; the theme's page is the answer then.
     */
    function sendTo404Page(string $requestedURL, string $reason = '', bool $useUserSpecified404 = true, $optionsOverride = null): void {
        $ruleRefusal = $this->refusal;
        $this->outcome = null;
        parent::sendTo404Page($requestedURL, $reason, $useUserSpecified404, $optionsOverride);
        $this->refusal = $ruleRefusal;
        if ($this->outcome === null) {
            $this->outcome = array('kind' => self::NOT_FOUND_PAGE, 'location' => '', 'status' => 404);
        }
    }

    /** A script or a header would carry the redirect on a visit; the forecast always reports the header one. */
    protected function responseHeadersOpen(): bool {
        return true;
    }

    protected function sendGoneStatusResponse(int $status, string $templateFile, string $heading, string $message): bool {
        return $this->answered(array('kind' => self::GONE, 'location' => '', 'status' => $status));
    }

    /** A meta refresh is a 200 page that moves the visitor on. */
    protected function sendMetaRefreshResponse(string $location): bool {
        return $this->answered(array('kind' => self::REDIRECTED, 'location' => $location, 'status' => 200));
    }

    protected function sendHeaderRedirect(string $finalDestination, int $status): bool {
        return $this->answered(array('kind' => self::REDIRECTED, 'location' => $finalDestination, 'status' => $status));
    }

    protected function sendCanonicalLocation(string $canonicalUrl): bool {
        return $this->answered(array('kind' => self::REDIRECTED, 'location' => $canonicalUrl, 'status' => 301));
    }

    /**
     * Keep what the visitor would have received and tell the pipeline the request was answered.
     *
     * @param array{kind: string, location: string, status: int} $outcome
     * @return bool True when the answer is recorded.
     * @throws ABJ404_Solution_ForecastRequestEnded For an already-loaded 4.4.3 caller.
     */
    private function answered(array $outcome): bool {
        $this->outcome = $outcome;
        if (!class_exists(ABJ404_Solution_ReleaseBoundary::class, false)) {
            // A pipeline loaded by 4.4.3 relies on the signal to stop before its later redirect steps.
            throw new ABJ404_Solution_ForecastRequestEnded();
        }
        return true;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ForecastNotFoundResponse::class);
}
