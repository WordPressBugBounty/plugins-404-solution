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
 * Decides whether a computed redirect destination can actually terminate.
 *
 * Destination-mapping redirects pass through
 * {@see ABJ404_Solution_NotFoundResponseService::forceRedirect()}, which
 * resolves a target and then appends the current request's comment-page and
 * query-string parts to it. Both of those steps can produce a destination that
 * sends the visitor straight back to the request being answered. This class is
 * the decision layer in front of the emission: hand it the destination and the
 * resolved target, and it answers with a destination that terminates, or false
 * meaning "emit no redirect at all".
 *
 * A destination that does not use http or https (a stored `javascript:` or `data:` address) is refused
 * before any loop is looked for: no header, meta refresh or script ever carries it. The rule is
 * {@see ABJ404_Solution_RedirectDestinationScheme::permits()}, shared with every writer.
 *
 * Four independent loops are recognized, because they are visible in different
 * places:
 *   - The stored-rule chain: same-site destinations lead back to an earlier
 *     request, even without a cookie.
 *   - The cookie loop (avoidInfiniteRedirect): request A redirects to B and B
 *     redirects back to A. Only visible across requests, via the previous
 *     request cookie.
 *   - The self loop (avoidSelfRedirect): the destination IS the request. Visible
 *     within the single request being answered, with no cookie involved.
 *   - A repeated source within a short window, even when another owner emits
 *     every other hop. Direct canonical/admin emitters consult this guard too.
 *
 * The verdict and what is done about it are separate: {@see self::judge()} answers without acting and
 * lists what a visit should say about it (a log line, an admin notice for a cycle), and
 * {@see self::terminatingDestination()} is the verdict plus saying it. A forecast of a visit judges only.
 *
 * Business logic only: no data access, no response writing.
 *
 * // allow-no-test-found: exercised by RedirectSelfLoopGuardTest
 */
class ABJ404_Solution_RedirectLoopGuard {

    /** @var ABJ404_Solution_Functions */
    private $functions;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_PreviousRequestCookieTracker */
    private $previousRequestCookieTracker;

    /** @var ABJ404_Solution_RedirectChainWalker|null */
    private $chainWalker;

    /** @var list<array{level: string, message: string, cycle: list<string>}> What the judgement in progress found. */
    private $findings = array();

    /**
     * @param ABJ404_Solution_Functions|null $functions
     * @param ABJ404_Solution_Logging|null $logging
     * @param ABJ404_Solution_PreviousRequestCookieTracker|null $previousRequestCookieTracker
     * @param ABJ404_Solution_RedirectChainWalker|null $chainWalker
     */
    function __construct($functions = null, $logging = null, $previousRequestCookieTracker = null, $chainWalker = null) {
        $this->functions = $functions !== null ? $functions : ABJ404_Solution_ServiceLocator::get('functions');
        $this->logger = $logging !== null ? $logging : ABJ404_Solution_ServiceLocator::get('logging');
        $this->previousRequestCookieTracker = $previousRequestCookieTracker !== null
            ? $previousRequestCookieTracker
            : ABJ404_Solution_ServiceLocator::get('previous_request_cookie_tracker');
        $resolvedChainWalker = $chainWalker !== null ? $chainWalker
            : (class_exists('ABJ404_Solution_ServiceLocator') ? ABJ404_Solution_ServiceLocator::optional('redirect_chain_walker') : null);
        $this->chainWalker = $resolvedChainWalker instanceof ABJ404_Solution_RedirectChainWalker
            ? $resolvedChainWalker : null;
    }

    /**
     * Reduce a destination to one that terminates, and say what was found (a log line, an admin notice).
     *
     * @param array{finalDestination: string, location: string} $request
     * @return string|false a destination that does not loop, or false when no
     *                      redirect can terminate and none should be sent.
     */
    function terminatingDestination(array $request) {
        $verdict = $this->judge($request);
        foreach ($verdict['findings'] as $finding) {
            if ($finding['level'] === 'warn') {
                $this->logger->warn($finding['message']);
            } else {
                $this->logger->infoMessage($finding['message']);
            }
            if ($finding['cycle'] !== array() && class_exists('ABJ404_Solution_WPNotices')) {
                ABJ404_Solution_WPNotices::queueRedirectCycle($finding['cycle']);
            }
        }
        return $verdict['destination'];
    }

    /**
     * The verdict of {@see self::terminatingDestination()} without saying anything about it: no log line, no
     * notice. What a visit would say is returned beside the destination, in the order it would say it.
     *
     * @param array{finalDestination: string, location: string} $request
     * @return array{destination: string|false, findings: list<array{level: string, message: string, cycle: list<string>}>}
     *     destination: as terminatingDestination() returns it. findings: level 'warn' or 'info', the message, and
     *     the cycle's addresses when the finding is a loop that earns an admin notice (else an empty list).
     */
    function judge(array $request): array {
        $this->findings = array();
        $destination = $this->terminate($request);
        $findings = $this->findings;
        $this->findings = array();
        return array('destination' => $destination, 'findings' => $findings);
    }

    /**
     * @param array{finalDestination: string, location: string} $request
     * @return string|false
     */
    private function terminate(array $request) {
        $finalDestination = $request['finalDestination'];
        $location = $request['location'];
        if (!ABJ404_Solution_RedirectDestinationScheme::permits($finalDestination)) {
            // Never name the destination: a stored one is the contents of a record, and a log is not allowed to hold them.
            $this->finding('warn', 'A redirect was refused: its destination (' . strlen($finalDestination)
                . ' characters) does not use http or https. Request: ' . (RequestInput::server()->literal('REQUEST_URI') ?? ''));
            return false;
        }
        $chainSafeDestination = $this->avoidRedirectChain($finalDestination, $location);
        if ($chainSafeDestination === false) {
            return false;
        }
        $loopSafeDestination = $this->avoidInfiniteRedirect(array(
            'finalDestination' => $chainSafeDestination,
            'location' => $location,
        ));
        if ($loopSafeDestination === false) {
            return false;
        }

        $destination = $this->avoidSelfRedirect(array(
            'finalDestination' => $loopSafeDestination,
            'location' => $location,
        ));
        // A destination refused by another guard is not a redirect answer.
        if ($destination === false || $this->repeatedSource($destination)) {
            return false;
        }
        return $destination;
    }

    /**
     * @param string $level 'warn' or 'info'.
     * @param list<string> $cycle The addresses of a loop that earns an admin notice, else none.
     */
    private function finding(string $level, string $message, array $cycle = array()): void {
        $this->findings[] = array('level' => $level, 'message' => $message, 'cycle' => $cycle);
    }

    /**
     * The authority (host, and the port when it is not the default) the request being answered was made to.
     * A process with no HTTP request of its own (WP-CLI, cron, a forecast run from either) has no HTTP_HOST, so
     * the site's own address stands in for it: a destination spelled as an absolute address on this site is the
     * address of this site there too, and a loop through it is found as it is in a visit.
     */
    private function requestAuthority(): string {
        $host = RequestInput::server()->literal('HTTP_HOST') ?? '';
        if ($host !== '') {
            return $host;
        }
        $home = parse_url((string)home_url());
        if (!is_array($home) || !isset($home['host']) || !is_string($home['host'])) {
            return '';
        }
        return $home['host'] . (isset($home['port']) ? ':' . (int)$home['port'] : '');
    }

    /**
     * Decision boundary for direct emitters that must not append request query
     * parts (canonical normalization and admin post/action destinations).
     *
     * @param string $destination Exact destination about to be emitted.
     * @return bool Whether the emitter may send its redirect.
     */
    public static function permitsDestination(string $destination): bool {
        $guard = new self();
        $permitted = $guard->terminatingDestination(array(
            'finalDestination' => $destination, 'location' => $destination,
        )) !== false;
        if (!$permitted && class_exists('ABJ404_Solution_WPNotices')) {
            $source = RequestInput::server()->literal('REQUEST_URI') ?? '';
            ABJ404_Solution_WPNotices::queueRedirectCycle(array($source, $destination, $source));
        }
        return $permitted;
    }

    /** @return bool Whether this request's source has become a bounce loop. */
    private function repeatedSource(string $destination): bool {
        $uri = RequestInput::server()->literal('REQUEST_URI') ?? '';
        if ($uri === '' || $destination === '') {
            return false;
        }
        $authority = $this->normalizeAuthority($this->requestAuthority());
        $sourceKey = $this->urlIdentityKey(array('url' => $uri, 'requestAuthority' => $authority));
        if (!is_object($this->previousRequestCookieTracker)
            || !method_exists($this->previousRequestCookieTracker, 'repeatedRedirectSource')
            || !$this->previousRequestCookieTracker->repeatedRedirectSource($sourceKey)) {
            return false;
        }
        $this->finding('warn', 'A redirect loop was stopped: repeated source within '
            . ABJ404_Solution_PreviousRequestCookieTracker::LOOP_WINDOW_SECONDS . ' seconds: ' . $uri,
            array($uri, $destination, $uri));
        return true;
    }

    /**
     * Refuse a same-site redirect whose next hops return to an earlier URL.
     * Same-resource destinations are deliberately left for avoidSelfRedirect:
     * that check can drop an appended query and preserve the configured target.
     *
     * @param string $finalDestination
     * @param string $location Resolved target before request suffixes are appended.
     * @return string|false
     */
    private function avoidRedirectChain(string $finalDestination, string $location) {
        $requestUri = RequestInput::server()->literal('REQUEST_URI') ?? '';
        if ($finalDestination === '' || $requestUri === '') {
            return $finalDestination;
        }
        $authority = $this->requestAuthority();
        if ($this->targetsCurrentRequest(array(
            'requestUri' => $requestUri, 'authority' => $authority,
            'targets' => array($finalDestination, $location),
        ))) {
            return $finalDestination;
        }
        $walker = $this->chainWalker;
        if (!is_object($walker) || !method_exists($walker, 'walk')) {
            return $finalDestination;
        }
        $requestUrl = $authority === '' ? $requestUri : '//' . $authority . $requestUri;
        $result = $walker->walk($finalDestination, array($requestUrl));
        // An 'unverifiable' walk keeps the redirect: admission already refused
        // to store an unchecked one, and failing closed here would turn every
        // redirect into a 404 while a collaborator is down.
        if (!is_array($result) || ($result['status'] ?? '') !== 'cycle') {
            return $finalDestination;
        }

        $path = isset($result['path']) && is_array($result['path']) ? $result['path'] : array();
        if (count($path) === 2) {
            // The self-loop guard owns this case because dropping an appended
            // request query can still reach the configured target.
            return $finalDestination;
        }
        $display = array();
        foreach ($path as $part) {
            if (is_scalar($part)) {
                $display[] = (string)$part;
            }
        }
        $this->finding('warn', 'A redirect loop was stopped: ' . implode(' -> ', $display), $display);
        return false;
    }

    /**
     * Keep immediate self targets at the existing query-recovery boundary.
     *
     * @param array{requestUri: string, authority: string, targets: string[]} $request
     * @return bool
     */
    private function targetsCurrentRequest(array $request): bool {
        $authority = $this->normalizeAuthority($request['authority']);
        $requestKey = $this->urlIdentityKey(array(
            'url' => $request['requestUri'], 'requestAuthority' => $authority,
        ));
        foreach ($request['targets'] as $target) {
            if ($target !== '' && $this->urlIdentityKey(array(
                'url' => $target, 'requestAuthority' => $authority,
            )) === $requestKey) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array{finalDestination: string, location: string} $request
     * @return string|false
     */
    private function avoidInfiniteRedirect(array $request) {
        $finalDestination = $request['finalDestination'];
        $location = $request['location'];
        $previousRequest = is_object($this->previousRequestCookieTracker)
            ? $this->previousRequestCookieTracker->readCookieWithPreviousRqeuestShort()
            : '';
        if (empty($previousRequest)) {
            return $finalDestination;
        }

        $finalDestNoHome = $this->redirectPathOnly($finalDestination);
        $locationNoHome = $this->redirectPathOnly($location);
        if ($previousRequest == $finalDestNoHome && $previousRequest != $locationNoHome) {
            $this->finding('info', "Maybe avoided infite redirects to/from: " . $previousRequest);
            return $location;
        }

        if ($previousRequest == $finalDestination) {
            $this->finding('info', "Avoided infite redirects to/from: " . $previousRequest);
            return false;
        }

        return $finalDestination;
    }

    /**
     * Never answer a request with a redirect back to that same request.
     *
     * The destination handed to forceRedirect() is the resolved target with
     * the current request's comment-page and query-string parts appended
     * (buildFinalRedirectDestination). When the target's own path is already
     * the requested path, appending the request's query reconstructs the
     * requested URL exactly and the 301 sends the visitor straight back. That
     * is what a homepage 404 destination does to a request like `/?page=1`:
     * `get_home_url()` has no trailing slash, so the destination becomes
     * "https://site.com" . "?page=1", which is the request. Every trip round
     * the loop is a fresh WordPress 404, so the captured-404 row's hit count
     * climbs by one per iteration until the browser gives up.
     *
     * avoidInfiniteRedirect() cannot see this: its cookie deliberately stores
     * the request with the query string stripped, so a loop that exists only
     * because of the query string is invisible to it. This check compares the
     * outgoing Location against the request being answered directly, with no
     * cookie involved, so it also holds on the very first request, for
     * cookie-less clients (crawlers, curl), and behind caches that drop
     * Set-Cookie.
     *
     * Scheme is deliberately not part of the comparison. A destination that
     * differs from the request only by scheme still 404s on arrival and loops
     * one hop later; dropping the appended query fixes the loop and the scheme
     * in a single redirect.
     *
     * @param array{finalDestination: string, location: string} $request the
     *        destination including appended comment-page/query parts and the
     *        resolved target before those parts were appended.
     * @return string|false a destination that is not the current request, or
     *                      false when no redirect can terminate.
     */
    private function avoidSelfRedirect(array $request) {
        $finalDestination = $request['finalDestination'];
        $location = $request['location'];
        if ($finalDestination === '') {
            return $finalDestination;
        }

        $requestAuthority = $this->normalizeAuthority($this->requestAuthority());
        $requestUri = RequestInput::server()->literal('REQUEST_URI') ?? '';
        if ($requestUri === '') {
            // No request context (CLI, WP-Cron): nothing to compare against.
            return $finalDestination;
        }

        $requestKey = $this->urlIdentityKey(array(
            'url' => $requestUri,
            'requestAuthority' => $requestAuthority,
        ));
        $destinationIsRequest = ($this->urlIdentityKey(array(
            'url' => $finalDestination,
            'requestAuthority' => $requestAuthority,
        )) === $requestKey);
        $targetIsRequest = ($location !== '' && $this->urlIdentityKey(array(
            'url' => $location,
            'requestAuthority' => $requestAuthority,
        )) === $requestKey);

        if ($targetIsRequest || ($destinationIsRequest && $location === '')) {
            // The configured target IS the requested URL. Dropping the appended
            // parts cannot help, so emit no redirect and let WordPress answer
            // the request it already resolved.
            $this->finding('warn', 'Skipped a redirect whose destination is the URL being requested: ' .
                $finalDestination);
            return false;
        }

        if ($destinationIsRequest) {
            // The appended query/comment part is what turned the target back
            // into the request. Honor the configured destination without it.
            $this->finding('info', 'Dropped the request query string from a redirect destination that ' .
                'would otherwise have pointed back at the request. Destination: ' . $location);
            return $location;
        }

        return $finalDestination;
    }

    /**
     * Reduce a URL to the parts that decide whether two URLs are the same
     * resource: authority (host plus non-default port), path, and the query as
     * an order-independent set.
     *
     * Empty paths normalize to "/" ("https://site.com" and "https://site.com/"
     * are one URL). Trailing slashes are otherwise left alone, because
     * "/foo" and "/foo/" are different URLs and redirecting between them
     * terminates. A URL with no host of its own is read as host-relative and
     * takes the request's authority.
     *
     * The port has to be in the key and has to be normalized on both sides:
     * $_SERVER['HTTP_HOST'] carries it inline ("localhost:8888") while
     * parse_url() splits it into its own component, so comparing bare hosts
     * silently never matches on any site not served from port 80/443.
     *
     * @param array{url: string, requestAuthority: string} $request
     * @return string comparison key; never treat it as a URL.
     */
    private function urlIdentityKey(array $request): string {
        $url = $request['url'];
        $requestAuthority = $request['requestAuthority'];
        $parts = parse_url($url);
        if (!is_array($parts)) {
            // Unparseable URLs are only ever equal to themselves.
            return "\0unparseable\0" . $url;
        }

        $authority = $requestAuthority;
        if (isset($parts['host']) && is_string($parts['host']) && $parts['host'] !== '') {
            $port = isset($parts['port']) ? (int)$parts['port'] : 0;
            $authority = $this->normalizeAuthority(
                $parts['host'] . ($port > 0 ? ':' . $port : '')
            );
        }

        $path = isset($parts['path']) && is_string($parts['path']) && $parts['path'] !== ''
            ? $parts['path'] : '/';
        $query = isset($parts['query']) && is_string($parts['query']) ? $parts['query'] : '';

        $pairs = ($query === '') ? array() : explode('&', $query);
        sort($pairs);

        return $authority . '|' . $path . '|' . implode('&', $pairs);
    }

    /**
     * Lowercase a host[:port] pair and drop the ports browsers leave implicit,
     * so "Site.com:443" and "site.com" compare equal.
     *
     * @param string $authority
     * @return string
     */
    private function normalizeAuthority(string $authority): string {
        $normalized = strtolower(trim($authority));
        if ($normalized === '') {
            return '';
        }
        $colonPos = strrpos($normalized, ':');
        if ($colonPos === false) {
            return $normalized;
        }
        $port = $this->functions->substr($normalized, $colonPos + 1);
        if ($port === '80' || $port === '443') {
            return $this->functions->substr($normalized, 0, $colonPos);
        }
        return $normalized;
    }

    private function redirectPathOnly(string $url): string {
        $schemePos = $this->functions->strpos($url, '://');
        $withoutHost = ($schemePos !== false)
            ? $this->functions->substr($url, $schemePos + 3) : $url;
        $slashPos = $this->functions->strpos($withoutHost, '/');
        return ($slashPos !== false) ? $this->functions->substr($withoutHost, $slashPos) : '/';
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RedirectLoopGuard::class);
}
