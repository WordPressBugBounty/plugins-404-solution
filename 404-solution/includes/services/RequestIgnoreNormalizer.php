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
 * Normalizes frontend ignore state and the WordPress normal post query fallback.
 */
class ABJ404_Solution_RequestIgnoreNormalizer {

    /** @var mixed Object exposing getOptions(). */
    private $optionsProvider;

    /** @var ABJ404_Solution_Functions */
    private $f;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_RedirectsRepositoryInterface */
    private $redirectsRepo;

    /** @var ABJ404_Solution_LogWriteInterface */
    private $logsRepo;

    /** @var ABJ404_Solution_NotFoundResponseService */
    private $notFoundResponse;

    /**
     * @param ABJ404_Solution_RequestIgnoreNormalizerDependencies|null $deps
     */
    function __construct(?ABJ404_Solution_RequestIgnoreNormalizerDependencies $deps = null) {
        $deps = $deps ?? new ABJ404_Solution_RequestIgnoreNormalizerDependencies();
        $this->optionsProvider = $deps->optionsProvider !== null ? $deps->optionsProvider : ABJ404_Solution_ServiceLocator::get('options_repository');
        $this->f = $deps->functions !== null ? $deps->functions : ABJ404_Solution_ServiceLocator::get('functions');
        $this->logger = $deps->logging !== null ? $deps->logging : ABJ404_Solution_ServiceLocator::get('logging');
        $this->redirectsRepo = $deps->redirectsRepo !== null ? $deps->redirectsRepo : ABJ404_Solution_ServiceLocator::get('redirects_repository');
        $this->logsRepo = $deps->logsRepo !== null ? $deps->logsRepo : ABJ404_Solution_ServiceLocator::get('logs_repository');
        $this->notFoundResponse = $deps->notFoundResponse !== null ? $deps->notFoundResponse : ABJ404_Solution_ServiceLocator::get('not_found_response');
    }

    /**
     * @param string $urlRequest the requested URL
     * @param string $urlSlugOnly only the slug
     * @return void
     */
    function initializeIgnoreValues(string $urlRequest, string $urlSlugOnly): void {
        $options = $this->getOptions();
        $httpUserAgent = $this->f->strtolower(RequestInput::server()->literal('HTTP_USER_AGENT') ?? '');

        $ignoreReasonDoNotProcess = $this->getAdminIgnoreReason($urlRequest);
        $doNotLogReason = $this->getUserAgentDoNotProcessReason($options, $httpUserAgent, $urlRequest);
        if ($doNotLogReason !== null) {
            $ignoreReasonDoNotProcess = $doNotLogReason;
        }
        $ignoreReasonDoNotProcess = $this->getFolderIgnoreReason($options, $urlSlugOnly, $ignoreReasonDoNotProcess);
        $requestContext = ABJ404_Solution_ServiceLocator::get('request_context');
        $requestContext->ignore_donotprocess = is_string($ignoreReasonDoNotProcess) ? $ignoreReasonDoNotProcess : false;
        // Only the user-agent list is headed "Do Not Log"; the folder list and the admin URLs are not.
        $requestContext->ignore_donotlog = $doNotLogReason !== null;

        $ignoreReasonDoProcess = $this->getUserAgentDoProcessReason($options, $httpUserAgent, $urlRequest);
        ABJ404_Solution_ServiceLocator::get('request_context')->ignore_doprocess = is_string($ignoreReasonDoProcess) ? $ignoreReasonDoProcess : false;
    }

    /**
     * Forward to a real page for queries like ?p=10.
     *
     * @param array<string, mixed> $options
     * @param ABJ404_Solution_FrontendPipelineTrace|null $trace Told which rule answered, as every other
     *     redirecting step of the walk does.
     * @return void
     */
    function tryNormalPostQuery(array $options, ?ABJ404_Solution_FrontendPipelineTrace $trace = null): void {
        global $wp_query;

        $query = is_object($wp_query) && isset($wp_query->query) && is_array($wp_query->query) ? $wp_query->query : array();
        if (!isset($query['p'])) {
            return;
        }
        $pageidRaw = $query['p'];
        if (!is_scalar($pageidRaw)) {
            return;
        }
        $pageid = (int)$pageidRaw;
        if (!empty($pageid)) {
            $rawPermalink = get_permalink($pageid);
            $permalink = ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($rawPermalink !== false ? $rawPermalink : null);
            $status = get_post_status($pageid);
            if (($permalink != false) &&
                    (in_array($status, array('publish', 'published')))) {
                $homeURL = get_home_url();
                if ($homeURL == null) {
                    $homeURL = '';
                }
                $urlHomeDirectory = parse_url($homeURL, PHP_URL_PATH);
                if ($urlHomeDirectory == null) {
                    $urlHomeDirectory = '';
                }
                $urlHomeDirectory = rtrim($urlHomeDirectory, '/');
                $fromURL = $urlHomeDirectory . '/?p=' . $pageid;
                $redirect = $this->redirectsRepo->getExistingRedirectForURL($fromURL);
                $defaultRedirect = is_scalar($options['default_redirect'] ?? null) ? (string)$options['default_redirect'] : '301';
                if (!isset($redirect['id']) || $redirect['id'] == 0) {
                    $this->redirectsRepo->setupRedirect(ABJ404_Solution_RedirectSpec::fromArray(array(
                        'fromURL' => $fromURL,
                        'status' => (string)ABJ404_STATUS_AUTO,
                        'type' => (string)ABJ404_TYPE_POST,
                        'finalDest' => (string)$pageid,
                        'code' => $defaultRedirect,
                        'disabled' => 0,
                        'engine' => 'page ID',
                    )));
                }
                $this->logsRepo->logRedirectHit(ABJ404_Solution_RedirectHitLogEntry::create($fromURL, $permalink, 'page ID'));
                if ($trace !== null) {
                    ABJ404_Solution_ForecastRule::record(
                        $trace,
                        array('kind' => 'page_id', 'id' => 0, 'pattern' => '', 'status' => (int)ABJ404_STATUS_AUTO)
                    );
                }
                $this->notFoundResponse->forceRedirect($permalink, (int)$defaultRedirect);
                return;
            }
        }
    }

    /** @return array<string, mixed> */
    private function getOptions(): array {
        if (is_object($this->optionsProvider) && method_exists($this->optionsProvider, 'getOptions')) {
            $options = $this->optionsProvider->getOptions();
            return is_array($options) ? $options : array();
        }
        return array();
    }

    /** @return string|null */
    private function getAdminIgnoreReason(string $urlRequest) {
        $adminURLRaw = parse_url(admin_url(), PHP_URL_PATH);
        $adminURL = is_string($adminURLRaw) ? $adminURLRaw : '/wp-admin/';
        if (is_admin() || $this->f->substr($urlRequest, 0, $this->f->strlen($adminURL)) == $adminURL) {
            $this->logger->debugMessage("Ignoring admin URL: " . $urlRequest);
            return 'Admin URL';
        }
        return null;
    }

    /**
     * The "Internal Process User Agents - Do Not Log" list.
     *
     * @param array<string, mixed> $options
     * @return string|null why the request is ignored, or null when the agent is not on the list
     */
    private function getUserAgentDoNotProcessReason(array $options, string $httpUserAgent, string $urlRequest) {
        $ignoreDontProcess = is_string($options['ignore_dontprocess'] ?? null) ? $options['ignore_dontprocess'] : '';
        foreach ($this->f->explodeNewline($ignoreDontProcess) as $agentToIgnore) {
            if (stripos($httpUserAgent, trim($agentToIgnore)) !== false) {
                $ua = $this->currentUserAgent();
                $this->logger->debugMessage("Ignoring user agent (do not redirect): " .
                        esc_html($ua) . " for URL: " . esc_html($urlRequest));
                return 'User agent (do not redirect): ' . esc_html($ua);
            }
        }
        return null;
    }

    /**
     * A list entry is matched against the slug whether or not the slug keeps its leading slash. The
     * slug keeps it on a site in the domain root and loses it on a site in a subdirectory, while the
     * settings page documents the entries without one ("wp-content/cache/*"); an entry written with a
     * leading slash applies as well. Without this the listed folders matched nothing on a domain-root site.
     *
     * @param array<string, mixed> $options
     * @param string|null $currentReason
     * @return string|null
     */
    private function getFolderIgnoreReason(array $options, string $urlSlugOnly, $currentReason) {
        $patternsToIgnore = ABJ404_Solution_WildcardLineRegexes::fromText($this->f, $options['folders_files_ignore'] ?? null);
        $slugForms = array(ltrim($urlSlugOnly, '/'), '/' . ltrim($urlSlugOnly, '/'));
        foreach ($patternsToIgnore as $patternToIgnore) {
            ABJ404_Solution_ServiceLocator::get('request_context')->debug_info = 'Applying regex pattern to ignore\"' .
                $patternToIgnore . '" to URL slug: ' . $urlSlugOnly;
            foreach ($slugForms as $slugForm) {
                $matches = array();
                // The list is lowercased when it is read; a request keeps the capitals it was made with.
                if ($this->f->regexMatchi($patternToIgnore, $slugForm, $matches)) {
                    $this->logger->debugMessage("Ignoring file/folder (do not redirect) for URL: " .
                            esc_html($urlSlugOnly) . ", pattern used: " . $patternToIgnore);
                    $currentReason = 'Files and folders (do not redirect) pattern: ' .
                        esc_html($patternToIgnore);
                    break;
                }
            }
            ABJ404_Solution_ServiceLocator::get('request_context')->debug_info = 'Cleared after regex pattern to ignore.';
        }
        return $currentReason;
    }

    /**
     * @param array<string, mixed> $options
     * @return string|null
     */
    private function getUserAgentDoProcessReason(array $options, string $httpUserAgent, string $urlRequest) {
        $ignoreDoProcess = is_string($options['ignore_doprocess'] ?? null) ? $options['ignore_doprocess'] : '';
        foreach ($this->f->explodeNewline($ignoreDoProcess) as $agentToIgnore) {
            if (stripos($httpUserAgent, trim($agentToIgnore)) !== false) {
                $ua = $this->currentUserAgent();
                $this->logger->debugMessage("Ignoring user agent (process ok): " .
                        esc_html($ua) . " for URL: " . esc_html($urlRequest));
                return 'User agent (process ok): ' . $agentToIgnore;
            }
        }
        return null;
    }

    private function currentUserAgent(): string {
        return RequestInput::server()->literal('HTTP_USER_AGENT') ?? '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_RequestIgnoreNormalizer::class);
}
