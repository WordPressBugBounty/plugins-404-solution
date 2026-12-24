<?php

use ABJ404_Solution_Vendor\Forethought\WpPluginShared\Input\RequestInput;

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/AjaxServiceResolver.php';
require_once __DIR__ . '/AjaxSearchFeedback.php';
require_once __DIR__ . '/Ajax_UpdateOptions.php';
require_once __DIR__ . '/Ajax_LoadGscSection.php';
require_once __DIR__ . '/Ajax_ViewLogs.php';
require_once __DIR__ . '/Ajax_RedirectDestinationAutocomplete.php';

/**
 * Legacy AJAX facade kept for backward compatibility with existing callbacks
 * and tests. Endpoint behavior lives in focused ABJ404_Solution_Ajax_* adapters.
 */
class ABJ404_Solution_Ajax_Php {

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


	/** @return self */
	public static function getInstance() {
		if (self::$instance == null) {
			self::$instance = new ABJ404_Solution_Ajax_Php();
		}

		return self::$instance;
	}

	/** Rate limiting helper to prevent abuse of AJAX endpoints.
	 * @param string $action The action being rate limited
	 * @param int $max_requests Maximum requests allowed per time window
	 * @param int $time_window Time window in seconds (default 60)
	 * @return bool True if rate limit exceeded, false otherwise
	 */
	static function consumeRateLimit($action, $max_requests = 100, $time_window = 60) {
		$user_id = function_exists('get_current_user_id') ? get_current_user_id() : 0;
		if ($user_id) {
			$identifier = 'user_' . $user_id;
		} else {
			$remote = RequestInput::server()->line('REMOTE_ADDR') ?? 'unknown';
			$identifier = 'ip_' . md5($remote);
		}

		$usePersistentCache = ABJ404_Solution_RateLimitOperationTracer::selectBackend(
			static function (): bool {
				return function_exists('wp_using_ext_object_cache')
					&& wp_using_ext_object_cache()
					&& function_exists('wp_cache_add')
					&& function_exists('wp_cache_incr');
			}
		);
		if ($usePersistentCache) {
			return self::consumeRateLimitAtomic($action, $identifier, $max_requests, $time_window);
		}

		return self::consumeRateLimitDbFallback($action, $identifier, $max_requests, $time_window);
	}

	/**
	 * Reserve one count in a fixed window when the site uses the database.
	 * An unavailable counter leaves the request able to proceed.
	 *
	 * @param string $action
	 * @param string $identifier
	 * @param int $max_requests
	 * @param int $time_window
	 * @return bool True if rate limit exceeded, false otherwise
	 */
	private static function consumeRateLimitDbFallback($action, $identifier, $max_requests, $time_window) {
		$key = 'abj404_rate_limit_' . $action . '_' . $identifier;
		$count = ABJ404_Solution_ExpiringKeyStore::increment($key, $time_window);
		return $count !== null && $count > $max_requests;
	}

	/**
	 * Atomic rate-limit counter for sites with a persistent object cache
	 * (Redis/Memcached). wp_cache_add() + wp_cache_incr() are true
	 * compare-and-swap / atomic-increment primitives at the cache backend
	 * level, so concurrent requests each get a distinct, correctly
	 * incremented count -- unlike a get_transient()/set_transient() pair.
	 *
	 * @param string $action
	 * @param string $identifier
	 * @param int $max_requests
	 * @param int $time_window
	 * @return bool True if rate limit exceeded, false otherwise
	 */
	private static function consumeRateLimitAtomic($action, $identifier, $max_requests, $time_window) {
		$key = $action . '_' . $identifier;
		$group = 'abj404_ratelimit';

		// No-op if another concurrent request already created the key; either
		// way, the key is guaranteed to exist by the time incr() runs below.
		ABJ404_Solution_RateLimitOperationTracer::cacheCommand(
			'cache_add_initial',
			$key,
			$group,
			static fn() => wp_cache_add($key, 0, $group, $time_window)
		);
		$count = ABJ404_Solution_RateLimitOperationTracer::cacheCommand(
			'cache_increment',
			$key,
			$group,
			static fn() => wp_cache_incr($key, 1, $group)
		);

		if ($count === false) {
			// The key expired/was evicted between add() and incr(). Start a
			// fresh window rather than blocking the request.
			ABJ404_Solution_RateLimitOperationTracer::cacheCommand(
				'cache_add_fallback',
				$key,
				$group,
				static fn() => wp_cache_add($key, 1, $group, $time_window)
			);
			$count = 1;
		}

		return $count > $max_requests;
	}

	/**
	 * Legacy alias for callers that still use the old read-like name.
	 *
	 * @param string $action The action being rate limited
	 * @param int $max_requests Maximum requests allowed per time window
	 * @param int $time_window Time window in seconds
	 * @return bool True if rate limit exceeded, false otherwise
	 */
	static function checkRateLimit($action, $max_requests = 100, $time_window = 60) {
		return self::consumeRateLimit($action, $max_requests, $time_window);
	}

	/** Update plugin options via AJAX.
	 * @return void
	 */
	static function updateOptions() {
		ABJ404_Solution_Ajax_UpdateOptions::updateOptions();
	}

	/** Load the Google Search Console options section asynchronously.
	 * @return void
	 */
	static function loadGscSection() {
		ABJ404_Solution_Ajax_LoadGscSection::loadGscSection();
	}

    /** Find logs to display.
     * @return void
     */
    static function echoViewLogsFor() {
        ABJ404_Solution_Ajax_ViewLogs::echoViewLogsFor();
    }

    /** Find pages to redirect to that match a search term, then echo the results in a json format.
     * @return void
     */
    static function echoRedirectToPages() {
        ABJ404_Solution_Ajax_RedirectDestinationAutocomplete::echoRedirectToPages();
    }

    /** Add a message about whether there are too many results or none at all.
     * @param array<int, array<string, string>> $suggestions
     * @param string $term
     * @return array<int, array<string, string>>
     */
    function provideSearchFeedback($suggestions, $term) {
        return (new ABJ404_Solution_Ajax_SearchFeedback())->provideSearchFeedback($suggestions, $term);
    }

    /** Remove any results from the list that don't match the search term.
     * @param array<int, array<string, string>> $pagesToFilter
     * @param string $searchTerm
     * @return array<int, array<string, string>>
     */
    function filterPages($pagesToFilter, $searchTerm) {
        return (new ABJ404_Solution_Ajax_SearchFeedback())->filterPages($pagesToFilter, $searchTerm);
    }

    /** Create a "Home Page" destination.
     * @param bool $includeDefault404Page
     * @param bool $includeSpecial
     * @return array<int, array<string, string>>
     */
    function getDefaultRedirectDestinations($includeDefault404Page, $includeSpecial) {
        return ABJ404_Solution_Ajax_RedirectDestinationAutocomplete::getDefaultRedirectDestinations(
            $includeDefault404Page,
            $includeSpecial
        );
    }

    /** Prepare categories for json output.
     * @param array<int, object{taxonomy: string, name: string, term_id: int|string}> $rows
     * @return array<int, array<string, string>>
     */
    function formatCategoryDestinations($rows) {
        return ABJ404_Solution_Ajax_RedirectDestinationAutocomplete::formatCategoryDestinations($rows);
    }

    /** Prepare tags for json output.
     * @param array<int, object{name: string, term_id: int|string}> $rows
     * @return array<int, array<string, string>>
     */
    function formatTagDestinations($rows) {
        return ABJ404_Solution_Ajax_RedirectDestinationAutocomplete::formatTagDestinations($rows);
    }

    /** Prepare custom categories for json output.
     * @param array<string, array<int, object{name: string, term_id: int|string}>> $customCategoriesMap
     * @return array<int, array<string, string>>
     */
    function formatCustomCategoryDestinations($customCategoriesMap) {
        return ABJ404_Solution_Ajax_RedirectDestinationAutocomplete::formatCustomCategoryDestinations($customCategoriesMap);
    }

    /** Prepare pages and posts for json output.
     * @param array<int, object{post_title: string, post_type: string, id: int|string, depth: int|string}> $rows
     * @return array<int, array<string, string>>
     */
    function formatRedirectDestinations($rows) {
        return ABJ404_Solution_Ajax_RedirectDestinationAutocomplete::formatRedirectDestinations($rows);
    }

    /** Prepare log results for json output.
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, string>>
     */
    function formatLogResults($rows) {
        return ABJ404_Solution_Ajax_ViewLogs::formatLogResults($rows);
    }

	/**
	 * Consistent JSON response helper for endpoints that previously echoed JSON and exited.
	 *
	 * @param mixed $payload
	 * @param int $status
	 * @return void
	 */
	public static function sendJson($payload, $status = 200) {
		// Core terminates the request even if it cannot encode the body.
		$encoded = ABJ404_Solution_JsonResponseEncoder::encode($payload);
		if (function_exists('wp_send_json')) {
			$response = $encoded->isDegraded() ? json_decode($encoded->json()) : $payload;
			wp_send_json($response, $status);
		}

		if (!headers_sent()) {
			header('Content-type: application/json; charset=UTF-8');
			if (function_exists('status_header')) {
				status_header($status);
			} elseif (function_exists('http_response_code')) {
				http_response_code($status);
			}
		}
		ABJ404_Solution_AjaxUpdateWindow::printBody($encoded);
		if (!apply_filters('abj404_should_exit', true, array('source' => 'ajaxPhp_sendJson'))) {
			return;
		}
		exit;
	}
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_Ajax_Php::class);
}
