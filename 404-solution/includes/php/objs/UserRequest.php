<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__, 2) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/** Stores a message and its importance. */
class ABJ404_Solution_UserRequest {
    
    /** @var self|null */
    private static $instance = null;

    /** @var string|null */
    private $requestURIWithoutCommentsPage = null;
    
    /** @var string */
    private $requestURI = null;
    
    /** @var array<string, int|string>|null */
    private $urlParts = null;
    
    /** @var string */
    private $queryString = null;
    
    /** @var string */
    private $commentPagePart = null;
    
    /**
     * Replace the singleton instance. Used by integration tests that need
     * a pre-populated UserRequest (or a programmable test double) so the
     * pipeline reads stable path / slug / query-string values without
     * relying on `$_SERVER['REQUEST_URI']` being set during the test run.
     *
     * @param self|null $instance
     * @return void
     */
    public static function setInstance($instance) {
        self::$instance = $instance;
    }

    /**
     * Run $work while the request being answered is the one for $address, read exactly as a visit to it would
     * be: REQUEST_URI carries the address, and the first getInstance() inside $work parses it the way the front
     * end parses a visitor's request (doubled slashes collapsed, home directory removed, query sorted, comment
     * page split off). The request that was being answered is put back afterwards, also when $work throws.
     *
     * For the tools that report what a visit to an address would get (the REST test route, `wp abj404 test`),
     * which are not themselves a visit to that address.
     *
     * @template T
     * @param string $address A path with an optional query ("/old-page/?utm=1"), or a full address on this site.
     * @param callable(): T $work
     * @return T
     */
    public static function whileAnswering(string $address, callable $work) {
        $saved = self::$instance;
        self::$instance = null;
        try {
            return RequestInput::withRoute(array(), self::asRequestUri($address), $work);
        } finally {
            self::$instance = $saved;
        }
    }

    /**
     * The address as a server reports a request for it: a path and query string with no fragment, so a full
     * address is reduced to those two parts, and the home directory is not removed (the parser does that).
     */
    private static function asRequestUri(string $address): string {
        $address = trim($address);
        $fragmentAt = strpos($address, '#');
        if ($fragmentAt !== false) {
            $address = substr($address, 0, $fragmentAt);
        }
        if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $address) === 1) {
            $parts = parse_url($address);
            if (is_array($parts)) {
                $path = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';
                $address = $path . (isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '');
            }
        }
        return ($address === '' || $address[0] !== '/') ? '/' . $address : $address;
    }

    /** @return self|null */
    public static function getInstance() {
        if (self::$instance == null) {
            if (!self::initialize()) {
                $abj404logging = ABJ404_Solution_ServiceLocator::get('logging');
                $abj404logging->errorMessage('Issue initializing ' . __CLASS__, 
                        new Exception('Issue initializing ' . __CLASS__));
            }
        }
        
        return self::$instance;
    }
    
    /** @return bool */
    public static function initialize(): bool {
        global $wp_rewrite;
        
        $abj404logging = ABJ404_Solution_ServiceLocator::get('logging');
        $f = ABJ404_Solution_ServiceLocator::get('functions');
        $abj404logic = ABJ404_Solution_ServiceLocator::get('plugin_logic');
        $sanitizer = ABJ404_Solution_ServiceLocator::get('sanitizer');

        $requestUri = RequestInput::server()->literal('REQUEST_URI') ?? '';
        $urlToParse = $sanitizer->normalizeUrlString($requestUri);
      	
        // if the user somehow requested an invalid URL that's too long then fix it.
        if ($f->strlen($urlToParse) > ABJ404_MAX_URL_LENGTH) {
        	$matches = null;
        	$f->regexMatch("image (.+);base64,", $urlToParse, $matches);
        	if ($matches != null && $f->strlen($matches[0]) > 0) {
        		$instrPattern = $matches[0];
        		$truncateHere = $f->strpos($urlToParse, $instrPattern);
        		$truncatedRequest = $f->substr($urlToParse, 0, ($truncateHere !== false ? $truncateHere : null));
        		$urlToParse = $truncatedRequest;
        	}
        	
        	if ($f->strlen($urlToParse) > ABJ404_MAX_URL_LENGTH) {
        		// just truncate it to something reasonable.
        		$urlToParse = $f->substr($urlToParse, 0, ABJ404_MAX_URL_LENGTH);
        	}
        }
        
        // hanlde the case where '///?gf_page=upload' is returned as the request URI.
        $containsHost = $f->strpos($urlToParse, "://");
        
        if (($containsHost === false) || ($containsHost >= 7) || (!is_array(parse_url(esc_url($urlToParse))))) {
            // we have something like //login.php and it needs to be http://host.com/login.php
        	while ($f->strpos($urlToParse, "//") !== false) {
        		$urlToParse = $f->str_replace('//', '/', $urlToParse);
        	}
        	$urlToParse = ltrim($abj404logic->urlNormalization()->removeHomeDirectory($urlToParse), '/');
            $urlToParse = get_site_url() . '/' . $urlToParse;
        }
        
        $urlParts = parse_url($urlToParse);
        if (!is_array($urlParts)) {
            $abj404logging->errorMessage('parse_url returned a non-array value. REQUEST_URI: "' .
                    $sanitizer->normalizeUrlString($requestUri) . '", parse_url result: "' . json_encode($urlParts) . '", ' .
                    'urlToParse result: ' . $urlToParse);
            return false;
        }
        // make things work with foreign languages while avoiding XSS issues.
        foreach ($urlParts as $key => $value) {
            if ($key === 'query') {
                // For query strings, preserve reserved characters while removing invalid bytes.
                parse_str($value, $queryArray);
                $safeQueryArray = $sanitizer->sanitizeUrlComponent($queryArray);
                $urlParts[$key] = http_build_query(is_array($safeQueryArray) ? $safeQueryArray : $queryArray);
            } else {
                // Sanitize path/host/etc. without stripping reserved URL characters.
                $urlParts[$key] = $sanitizer->sanitizeUrlComponent($value);
            }
        }

        // remove a pointless trailing /amp
        $urlPath = isset($urlParts['path']) && is_string($urlParts['path']) ? $urlParts['path'] : '';
        if ($urlPath !== '' &&
        	($f->endsWithCaseInsensitive($urlPath, '/amp') ||
        	 $f->endsWithCaseInsensitive($urlPath, '/amp/')
        	)
        	&& $f->strlen($urlPath) >= 6) {
        	$urlParts['path'] = $f->substr($urlPath, 0, $f->strlen($urlPath) - 4);
        }
        
        // remove any "/comment-page-???/" if there is one.
        /* tested with:
         * http://localhost:8888/404solution-site/2019/02/hello-world2/comment-page-2/#comment-26
         * http://localhost:8888/404solution-site/2019/02/hello-world2/comment-page-2/
         * http://localhost:8888/404solution-site/2019/02/hello-world2/comment-page-2
         * http://localhost:8888/404solution-site/2019/02/hello-world2/comment-page-2/?quer=true
         */
        // Fix for PHP 8.2: Handle URLs with no path component (e.g., http://example.com)
        $urlWithoutCommentPage = (isset($urlParts['path']) && is_string($urlParts['path'])) ? $urlParts['path'] : '/';
        $commentPagePart = '';
        $results = array();
        if (isset($wp_rewrite) && isset($wp_rewrite->comments_pagination_base)) {
        	$safeBase = preg_quote($wp_rewrite->comments_pagination_base);
        	$commentregex = '(.*)\/(' . $safeBase . '-[0-9]{1,})(\/|\z)?(.*)';
        	$f->regexMatch($commentregex, $urlWithoutCommentPage, $results);
        	
        	if (!empty($results)) {
        		$urlWithoutCommentPage = $results[1];
        		$commentPagePart = $results[2];
        		$commentPagePart = ($commentPagePart == '') ? '' : $commentPagePart . '/';
        	}
        }
        
        $queryPart = $urlParts['query'] ?? null;
        $queryString = is_string($queryPart) ? $queryPart : '';
        
        /** @var array<string, int|string> $urlPartsSafe */
        $urlPartsSafe = $urlParts;
        self::$instance = new ABJ404_Solution_UserRequest(new ABJ404_Solution_UserRequestParts(
                $urlToParse, $urlPartsSafe, $urlWithoutCommentPage, $commentPagePart, $queryString));

        return true;
    }
    
    /**
     * @param ABJ404_Solution_UserRequestParts $parts
     */
    private function __construct(ABJ404_Solution_UserRequestParts $parts) {
        $this->requestURI = $parts->requestURI;
        $this->urlParts = $parts->urlParts;
        $this->requestURIWithoutCommentsPage = $parts->urlWithoutCommentPage;
        $this->commentPagePart = $parts->commentPagePart;

        $this->queryString = $parts->queryString;
    }
 
    /** @return string|null */
    function getRequestURI() {
        return $this->requestURI;
    }
    
    /** @return string|null */
    function getRequestURIWithoutCommentsPage() {
        return $this->requestURIWithoutCommentsPage;
    }

    /**  http://s.com/404solution-site/hello-world/comment-page-2/#comment-26?query_info=true becomes
     * /404solution-site/hello-world/comment-page-2/
     * @return string
     */
    function getPath() {
    	if ($this->urlParts === null || !array_key_exists('path', $this->urlParts)) {
    		// this happens for a request with no path. like http://example.com
    		return '';
    	}

        return (string)($this->urlParts['path']);
    }
    
    /** @return string */
    function getPathWithSortedQueryString(): string {
        $requestedURL = $this->getPath();
        /** @var array<string, string> $urlPartsForSort */
        $urlPartsForSort = $this->getUrlParts() ?? array();
        $urlParts = ABJ404_Solution_ServiceLocator::get('query_string_helper')->sortQueryString($urlPartsForSort);
        if ($urlParts != null && trim($urlParts) != '') {
        	$requestedURL .= '?' . $urlParts;
        }
        
        // otherwise various queries break.
        $requestedURL = ABJ404_Solution_ServiceLocator::get('url_encoder')->urlencodeEmojis($requestedURL);

        return $requestedURL;
    }
    
    /**  http://s.com/404solution-site/hello-world/comment-page-2/#comment-26?query_info=true becomes
     * /hello-world/comment-page-2/
     * @return string
     */
    function getOnlyTheSlug() {
        $abj404logic = ABJ404_Solution_ServiceLocator::get('plugin_logic');
        $path = $this->getRequestURIWithoutCommentsPage();
        return $abj404logic->urlNormalization()->removeHomeDirectory($path);
    }

    /** @return array<string, int|string>|null */
    function getUrlParts() {
        return $this->urlParts;
    }

    /** @return string|null */
    function getQueryString() {
        return $this->queryString;
    }

    /** @return string|null */
    function getCommentPagePart() {
        return $this->commentPagePart;
    }

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_UserRequest::class);
}
