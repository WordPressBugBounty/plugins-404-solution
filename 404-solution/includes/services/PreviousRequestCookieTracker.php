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
 * Tracks the prior frontend request used by redirect loop prevention.
 */
class ABJ404_Solution_PreviousRequestCookieTracker {

    const LOOP_WINDOW_SECONDS = 10;
    const LOOP_SOURCE_LIMIT = 5;
    const LOOP_HISTORY_LIMIT = 8;

    /** @var array<string, bool> One decision per source per PHP request. */
    private $sourceDecisions = array();

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_Logging|null $logging
     */
    function __construct($logging = null) {
        $this->logger = $logging !== null ? $logging : ABJ404_Solution_ServiceLocator::get('logging');
    }

    /** @return string */
    function readCookieWithPreviousRqeuestShort(): string {
        $cookieName = ABJ404_PP . '_REQUEST_URI';
        $cookieNameShort = $cookieName . '_SHORT';

        $previous = RequestInput::cookie()->literal($cookieName);
        if (RequestInput::cookie()->has($cookieNameShort) && $previous !== null) {
            return $previous;
        }

        return '';
    }

    /**
     * Catch HTTP, JavaScript and meta-refresh loops for any client that keeps
     * cookies, whoever owns the other hops; page renders do not clear history.
     * Five source visits with gaps under ten seconds stop 2-, 3- and 4-hop HTTP
     * cycles at hops 9, 13 and 17, before browsers' roughly 20-redirect limit;
     * a fifth fast repeat is rarer in legitimate use than a fourth.
     * Cookie-less clients, cycles taking ten seconds or more, and cycles with
     * more than eight sources fail open. A person or script with a cookie jar
     * hitting one redirecting source five times with gaps under ten seconds
     * gets a refusal, cleared after ten seconds of quiet.
     *
     * @param string $sourceKey Normalized source identity from RedirectLoopGuard.
     * @return bool Whether this source has exhausted its short bounce window.
     */
    public function repeatedRedirectSource(string $sourceKey): bool {
        $source = hash('sha256', $sourceKey);
        if (array_key_exists($source, $this->sourceDecisions)) {
            return $this->sourceDecisions[$source];
        }
        $now = ABJ404_Solution_ServiceLocator::clock()->now();
        $cookieName = ABJ404_PP . '_REDIRECT_SOURCES';
        // wp_magic_quotes() escapes COOKIE before template/admin callbacks: the reader unslashes, so this
        // decodes the original JSON bytes, not WordPress's escaped copy.
        $raw = RequestInput::cookie()->literal($cookieName);
        $history = $raw !== null && strlen($raw) <= 2048
            ? json_decode($raw, true) : null;
        $clean = array();
        if (is_array($history)) {
            foreach (array_slice($history, -self::LOOP_HISTORY_LIMIT, null, true) as $key => $entry) {
                if (is_string($key) && preg_match('/\A[a-f0-9]{64}\z/D', $key) === 1
                    && is_array($entry) && isset($entry['last'], $entry['count'])
                    && is_int($entry['last']) && is_int($entry['count'])
                    && $entry['last'] <= $now && $now - $entry['last'] < self::LOOP_WINDOW_SECONDS
                    && $entry['count'] > 0 && $entry['count'] <= self::LOOP_SOURCE_LIMIT) {
                    $clean[$key] = $entry;
                }
            }
        }
        $entry = $clean[$source] ?? array('last' => $now, 'count' => 0);
        $entry['last'] = $now;
        $entry['count'] = min(self::LOOP_SOURCE_LIMIT, $entry['count'] + 1);
        unset($clean[$source]);
        $clean[$source] = $entry;
        $clean = array_slice($clean, -self::LOOP_HISTORY_LIMIT, null, true);
        if (!headers_sent()) {
            setcookie($cookieName, (string)json_encode($clean), array(
                'expires' => $now + self::LOOP_WINDOW_SECONDS, 'path' => '/',
                'httponly' => true, 'samesite' => 'Lax',
            ));
        }
        return $this->sourceDecisions[$source] = $entry['count'] >= self::LOOP_SOURCE_LIMIT;
    }

    /**
     * Tell the custom 404 page the visitor is on its way there, so the page answers with a 404 status
     * when it renders (read back by the Frontend404Listener). Lives for twenty seconds.
     *
     * @return void
     */
    function markSentToCustom404Page(): void {
        // After output has started no header can be added; that one custom 404 page renders without the status cookie.
        if (headers_sent()) {
            return;
        }
        setcookie(ABJ404_PP . '_STATUS_404', 'true', ABJ404_Solution_ServiceLocator::clock()->now() + 20, '/');
    }

    /** @return void */
    function setCookieWithPreviousRequest(): void {
        $requestUri = RequestInput::server()->literal('REQUEST_URI') ?? '';
        $requestedUrlRaw = ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($requestUri);
        $requestedUrlCleaned = preg_replace('/\?.*$/', '', $requestedUrlRaw);
        $requestedUrl = is_string($requestedUrlCleaned) ? $requestedUrlCleaned : $requestedUrlRaw;

        $cookieName = ABJ404_PP . '_REQUEST_URI';
        if (headers_sent()) {
            // setcookie() cannot work once output has started, so the browser sets the cookie itself.
            $this->emitPreviousRequestCookieScript($cookieName, $requestedUrl);
        } else {
            $expires = ABJ404_Solution_ServiceLocator::clock()->now() + (60 * 4);
            setcookie($cookieName, $requestedUrl, $expires, "/");
            setcookie($cookieName . '_SHORT', $requestedUrl, ABJ404_Solution_ServiceLocator::clock()->now() + (5), "/");

            // An ordinary landing can leave an older cookie in the browser. Refresh it for this redirect.
            setcookie($cookieName . '_UPDATE_URL', $requestedUrl, $expires, "/");
        }

        ABJ404_Solution_ServiceLocator::get('request_context')->requested_url = $requestedUrl;
    }

    /** Write the previous-request cookie from the page, for a response whose headers are already gone. */
    private function emitPreviousRequestCookieScript(string $cookieName, string $requestedUrl): void {
        $this->logger->debugMessage('Headers were already sent; setting the previous request cookie by script.');
        $expireTime = date("D, d M Y H:i:s T", ABJ404_Solution_ServiceLocator::clock()->now() + (60 * 4));
        $template = ABJ404_Solution_FileSystemService::readFileContents(
            dirname(__DIR__) . '/html/previousRequestCookieFallbackScript.html',
            false
        );
        // Match setcookie() so PHP decodes the same cookie value from either writer.
        $cookieValue = rawurlencode($requestedUrl);
        $flags = ABJ404_Solution_TemplateOutput::JSON_HEX_FLAGS;
        ABJ404_Solution_TemplateOutput::emit("\n" . strtr($template, array(
            '{cookie_name}' => (string)wp_json_encode($cookieName, $flags),
            '{requested_url}' => (string)wp_json_encode($cookieValue, $flags),
            '{expires}' => (string)wp_json_encode($expireTime, $flags),
        )) . "\n");
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_PreviousRequestCookieTracker::class);
}
