<?php


if (!defined('ABSPATH')) {
    exit;
}

/* Static functions that can be used from anywhere.  */
class ABJ_404_Solution_Functions {

    /** @var self|null */
    private static $instance = null;
    /**
     * Test seam: install or clear the cached singleton instance without
     * private-field reflection. Pass null to reset between tests; pass a
     * configured instance (or double) to install it. Mirrors the setInstance()
     * contract on DataAccess / PluginLogic (M105 singleton-reset seam).
     *
     * @param self|null $instance
     * @return void
     */
    public static function setInstance($instance) {
        self::$instance = $instance;
    }


    /** @var ABJ_404_Solution_Logging|null */
    protected $injectedLogging = null;

    /** @var ABJ_404_Solution_RequestContext|null */
    protected $injectedRequestContext = null;

    /** @var ABJ_404_Solution_MbStringAdapter */
    protected $mbAdapter;

    /** @var ABJ_404_Solution_RegexHelper */
    protected $regexHelper;

    /**
     * Collaborators are passed in by the DI container's 'functions' factory
     * (see bootstrap.php). Nulls are tolerated for early-boot and direct
     * test instantiation; logging() and requestContext() lazy-resolve in
     * that case as a singular bootstrap-only fallback. The mbstring
     * adapter and regex helper default to the platform-appropriate
     * implementation so tests and early-boot callers do not have to wire
     * them up explicitly.
     *
     * @param ABJ_404_Solution_Logging|null          $logging
     * @param ABJ_404_Solution_RequestContext|null   $requestContext
     * @param ABJ_404_Solution_MbStringAdapter|null  $mbAdapter
     * @param ABJ_404_Solution_RegexHelper|null      $regexHelper
     */
    public function __construct($logging = null, $requestContext = null, $mbAdapter = null, $regexHelper = null) {
        $this->injectedLogging        = $logging;
        $this->injectedRequestContext = $requestContext;
        $this->mbAdapter              = $mbAdapter !== null
            ? $mbAdapter
            : (extension_loaded('mbstring')
                ? ABJ_404_Solution_MbStringAdapterMb::getInstance()
                : ABJ_404_Solution_MbStringAdapterPreg::getInstance());
        $this->regexHelper            = $regexHelper !== null
            ? $regexHelper
            : (extension_loaded('mbstring')
                ? ABJ_404_Solution_RegexHelperMb::getInstance()
                : ABJ_404_Solution_RegexHelperPreg::getInstance());
    }

    /** @return self */
    public static function getInstance() {
        if (self::$instance !== null) {
            return self::$instance;
        }

        // If the DI container is initialized, prefer it.
        if (class_exists('ABJ_404_Solution_ServiceContainer')) {
            $service = ABJ_404_Solution_ServiceContainer::safeGet('functions');
            if ($service instanceof self) {
                self::$instance = $service;
                return self::$instance;
            }
        }

        self::$instance = new self();
        return self::$instance;
    }

    /**
     * Returns the polymorphic mbstring/preg adapter. Useful for callers
     * that only need the string primitives and want to depend on a smaller
     * interface than ABJ_404_Solution_Functions.
     *
     * @return ABJ_404_Solution_MbStringAdapter
     */
    public function getMbStringAdapter() {
        return $this->mbAdapter;
    }

    /**
     * Returns the polymorphic regex helper. Useful for callers that only
     * need the regex primitives and want to depend on a smaller interface
     * than ABJ_404_Solution_Functions.
     *
     * @return ABJ_404_Solution_RegexHelper
     */
    public function getRegexHelper() {
        return $this->regexHelper;
    }

    /**
     * Returns the injected Logging service, falling back to the locator
     * when constructed outside the DI container (early boot / tests).
     * Production paths go through DI via the bootstrap factory.
     *
     * @return ABJ_404_Solution_Logging
     */
    protected function logging() {
        if ($this->injectedLogging !== null) {
            return $this->injectedLogging;
        }
        return ABJ_404_Solution_ServiceLocator::get('logging');
    }

    /**
     * Returns the injected RequestContext, falling back to the locator
     * when constructed outside the DI container (early boot / tests).
     *
     * @return ABJ_404_Solution_RequestContext
     */
    protected function requestContext() {
        if ($this->injectedRequestContext !== null) {
            return $this->injectedRequestContext;
        }
        return ABJ_404_Solution_ServiceLocator::get('request_context');
    }

    /** Uses explode() to return an array.
     * @param string $string
     * @return array<int, string>
     */
    function explodeNewline(string $string): array {
        $normalized = str_replace("\r\n", "\n", $string);
        $normalized = str_replace('\n', "\n", $normalized);
        $result = array_filter(explode("\n", $this->strtolower($normalized)),
            array($this, 'removeEmptyCustom'));

        return $result;
    }

    /**
     * Like {@see explodeNewline()} but tolerates comma-separated input.
     * Use for textarea-backed settings whose values are slug-like tokens
     * (post type names, taxonomy slugs) that cannot legitimately contain
     * commas. A site owner who types "post,page,product" instead of one
     * per line should not silently break the suggestion engine (i321).
     *
     * Do NOT use for free-form values where commas are valid content
     * (User-Agent strings, regex patterns, paths). Those callers must
     * keep {@see explodeNewline()}.
     *
     * @param string $string
     * @return array<int, string>
     */
    function explodeNewlineOrComma(string $string): array {
        $normalized = str_replace("\r\n", "\n", $string);
        $normalized = str_replace('\n', "\n", $normalized);
        $normalized = str_replace(',', "\n", $normalized);
        $result = array_filter(
            array_map('trim', explode("\n", $this->strtolower($normalized))),
            array($this, 'removeEmptyCustom')
        );
        return $result;
    }
    
    /**
     * str_replace() for the plugin. A scalar needle is the native call. An array of needles is ONE single
     * pass over the haystack ({@see strtr()}), where native str_replace() runs the needles one after another
     * and so searches the text an earlier needle inserted for every later needle: a value is inserted
     * verbatim, whatever it contains. The reason (KD-596) and the full rules are on
     * {@see ABJ_404_Solution_TemplateRenderer::substituteInOnePass()}.
     *
     * @param string|array<int, string> $needle
     * @param string|array<int, mixed>|null $replacement
     * @param string $haystack
     * @return string
     */
    function str_replace($needle, $replacement, string $haystack): string {
    	if ($replacement === null) {
    		$replacement = '';
    	}
    	if (is_array($needle)) {
    		return ABJ_404_Solution_TemplateRenderer::substituteInOnePass($needle, $replacement, $haystack);
    	}
    	/** @var string $result */
    	$result = str_replace($needle, $replacement, $haystack);
    	return $result;
    }

    /**
     * @param string $needle
     * @param string $replacement
     * @param string $haystack
     * @return string
     */
    function single_str_replace(string $needle, string $replacement, string $haystack): string {
    	if ($haystack == "" || $this->strlen($haystack) == 0) {
    		return "";
    		
    	} else if ($needle === '' || $this->strpos($haystack, $needle) === false) {
    		return $haystack;
    	}

    	$splitResult = explode($needle, $haystack);
    	$implodeResult = implode($replacement, $splitResult);
    	
    	return $implodeResult;
    }
    
    /** Hash the last octet of an IP address. 
     * @param string $ip
     * @return string
     */
    function md5lastOctet($ip) {
    	if (trim($ip) == "") {
    		return $ip;
    	}
    	$partsToStrip = 1;
    	$separatorChar = ".";
    	
    	// split into parts
    	$parts = explode(".", $ip);
    	if (count($parts) == 1) {
    		$parts = explode(":", $ip);
    		// if exploding on : worked then assume we have an IPv6.
    		if (count($parts) > 1) {
    			$partsToStrip = max(count($parts) - 3, 1);
    			$separatorChar = ":";
    		}
    	}
    	$firstPart = implode($separatorChar, array_slice($parts, 0, count($parts) - $partsToStrip));
    	$partToHash = $parts[count($parts) - $partsToStrip];
        $lastPart = $separatorChar . self::legacyIpHashPrefix($partToHash);
    	
    	return $firstPart . $lastPart;
    }

    /** Keep the same pseudonym as older log rows for distinct visitor counts. */
    private static function legacyIpHashPrefix(string $value): string {
        $digest = md5($value);
        $number = 0;
        foreach (str_split($digest) as $digit) {
            // PHP promotes to float at integer overflow, as base_convert did.
            $number = $number * 16 + hexdec($digit);
        }
        if (is_int($number)) {
            return substr(base_convert($digest, 16, 32), 0, 12);
        }

        $digits = '0123456789abcdefghijklmnopqrstuv';
        $base32 = '';
        do {
            $base32 = $digits[(int)fmod($number, 32)] . $base32;
            $number /= 32;
        } while ($number >= 1);
        return strlen($base32) > 12 ? substr($base32, 0, 12) : $base32;
    }

    // =========================================================================
    // mbstring / preg primitives - delegated to ABJ_404_Solution_MbStringAdapter
    // =========================================================================

    /** @return int */
    function ord(string $char): int {
        return $this->mbAdapter->ord($char);
    }

    /** @return string */
    function strtolower(string $string): string {
        return $this->mbAdapter->strtolower($string);
    }

    /** @return int */
    function strlen(string $string): int {
        return $this->mbAdapter->strlen($string);
    }

    /** @return int|false */
    function strpos(string $haystack, string $needle, int $offset = 0) {
        return $this->mbAdapter->strpos($haystack, $needle, $offset);
    }

    /** @return string */
    function substr(?string $str, int $start, ?int $length = null): string {
        return $this->mbAdapter->substr($str, $start, $length);
    }

    /**
     * @param string|null $string
     * @return string
     */
    function sanitizeInvalidUTF8(?string $string): string {
        return $this->mbAdapter->sanitizeInvalidUTF8($string);
    }

    // =========================================================================
    // Regex primitives - delegated to ABJ_404_Solution_RegexHelper
    // =========================================================================

    /**
     * @param string $pattern
     * @param string $string
     * @param array<int, string>|null $regs
     * @return bool|int
     */
    function regexMatch(string $pattern, string $string, ?array &$regs = null) {
        return $this->regexHelper->regexMatch($pattern, $string, $regs);
    }

    /**
     * @param string $pattern
     * @param string $string
     * @param array<int, string>|null $regs
     * @return bool|int
     */
    function regexMatchi(string $pattern, string $string, ?array &$regs = null) {
        return $this->regexHelper->regexMatchi($pattern, $string, $regs);
    }

    /**
     * @param string $pattern
     * @param string $replacement
     * @param string $string
     * @return string|null
     */
    function regexReplace($pattern, $replacement, $string) {
        return $this->regexHelper->regexReplace($pattern, $replacement, $string);
    }

    /**  Used with array_filter()
     * @param string $value
     * @return boolean
     */
    function removeEmptyCustom($value) {
        if ($value == null) {
            return false;
        }
        return trim($value) !== '';
    }
    
    /**
     * @return float|string
     */
    function getExecutionTime() {
        $startTime = $this->requestContext()->process_start_time;
        if ($startTime !== null) {
            $elapsedTime = ABJ_404_Solution_ServiceLocator::clock()->nowFloat() - $startTime;
            
            return $elapsedTime;
        }
        
        return '';
    }
    
    /**
     * Expand the plugin's known constants (`{ABJ404_STATUS_AUTO}`, `{PLUGIN_NAME}`, `{ABJ404_VERSION}`, ...)
     * in a TEMPLATE. Never translates anything, which makes it the token pass that is safe to run over SQL
     * text. Call it on the template BEFORE any user-controlled value is bound into it; the ordering rules are
     * on {@see ABJ_404_Solution_TemplateRenderer::expandKnownConstants()}.
     *
     * @param string $text The template. Not data.
     * @return string The template with every known constant token replaced.
     */
    public function replaceKnownConstants(string $text): string {
        return ABJ_404_Solution_TemplateRenderer::expandKnownConstants($text);
    }

    /**
     * Render an HTML template: expand constants, translate every `{msgid}` token, and substitute the caller's
     * values, in that order and in a single pass over the values, so a value is never rescanned for tokens.
     * Escape each value for its context before putting it in `$vars`; a value that carries its own `{msgid}`
     * tokens must be rendered by its own call first. The full contract and the reason for the order
     * are on {@see ABJ_404_Solution_TemplateRenderer::render()}.
     *
     * @param string               $template Template text. Never data.
     * @param array<string, mixed> $vars     Map of slot token (usually `'{name}'`) to value.
     *                                       Values are cast to string; empty keys are ignored.
     * @return string The rendered markup.
     */
    public function renderTemplate(string $template, array $vars = array()): string {
        return ABJ_404_Solution_TemplateRenderer::render($template, $vars, function (string $message): void {
            $this->logging()->warn($message);
        });
    }

    
    /**
     * @param string $haystack
     * @param string $needle
     * @return bool
     */
    function endsWithCaseInsensitive(string $haystack, string $needle): bool {
        $length = $this->strlen($needle);
        if ($this->strlen($haystack) < $length) {
            return false;
        }

        $lowerNeedle = $this->strtolower($needle);
        $lowerHay = $this->strtolower($haystack);

        return ($this->substr($lowerHay, -$length) == $lowerNeedle);
    }
    
    /**
     * @param string $haystack
     * @param string $needle
     * @return bool
     */
    function endsWithCaseSensitive(string $haystack, string $needle): bool {
    	$length = $this->strlen($needle);
    	if ($this->strlen($haystack) < $length) {
    		return false;
    	}

    	return ($this->substr($haystack, -$length) == $needle);
    }

}
