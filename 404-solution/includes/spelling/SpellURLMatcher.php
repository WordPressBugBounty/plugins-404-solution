<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * URL-level matching: regex-based matching, slug matching, image detection,
 * permalink lookup, cache retrieval, and URL utility helpers.
 *
 * Extracted from SpellCheckerTrait_URLMatching as a standalone class with
 * explicit dependency injection.
 */
class ABJ404_Solution_SpellURLMatcher {

	private const PREPARED_REGEX_PATTERN_CACHE_MAX_COUNT = 250;

	/** @var ABJ404_Solution_Functions */
	private $f;

	/** @var ABJ404_Solution_Logging */
	private $logger;

	/** @var ABJ404_Solution_ContentRepository */
	private $contentRepository;

	/** @var string|int|null */
	private $custom404PageID;

	/** @var array<string, string> */
	private array $preparedRegexPatternCache = array();

	/** @var ABJ404_Solution_RegexDestinationSubstitutor */
	private $destinationSubstitutor;

	/** @var ABJ404_Solution_RegexRuleCandidates */
	private $regexCandidates;

	/**
	 * @param ABJ404_Solution_Functions $functions
	 * @param ABJ404_Solution_Logging $logger
	 * @param ABJ404_Solution_ContentRepository $contentRepository
	 * @param mixed $viewReadService
	 * @param string|int|null $custom404PageID
	 */
	public function __construct($functions, $logger, $contentRepository, $viewReadService, $custom404PageID) {
		$this->f = $functions;
		$this->logger = $logger;
		$this->contentRepository = $contentRepository;
		$this->custom404PageID = $custom404PageID;
		$this->destinationSubstitutor = new ABJ404_Solution_RegexDestinationSubstitutor();
		$this->regexCandidates = new ABJ404_Solution_RegexRuleCandidates($viewReadService, $functions, $logger);
	}

	/**
	 * Find a match using the user-defined regex patterns.
	 *
	 * Candidate rules are already limited to those inside their Active From / Active Until window
	 * (the regex reads in ViewQueryBuilder apply the same predicate as the exact-path lookup).
	 * A rule whose pattern matches is then offered to $isServable when given: a caller that
	 * answers a live visitor passes the per-visitor checks (destination health and conditions),
	 * and a rule it refuses is skipped so a later rule can still match, exactly as a rule whose
	 * captures would change the destination's origin is. Callers that only trace where a URL
	 * leads (the chain walker) pass none.
	 *
	 * @param string $requestedURL
	 * @param array<string, mixed>|null $options
	 * @param (callable(array<string, mixed>): bool)|null $isServable Called with the matched rule's row.
	 * @return array<string, mixed>|null
	 */
	function getPermalinkUsingRegEx(string $requestedURL, $options = null, ?callable $isServable = null) {
		try {
			if (!is_array($options)) {
					$options = ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions(true);
			}
			$isDebug = $this->logger->isDebug();

			$regexURLsRows = $this->regexCandidates->forRequest($requestedURL, is_array($options) ? $options : array(), $isDebug);

			// A request's subjects depend only on a rule's query mode, so they are worked out
			// once per mode, not once per rule (routingKey() runs a WordPress filter).
			$subjectsByMode = array();
			foreach ($regexURLsRows as $row) {
				$regexURL = $row['url'];

				if ($isDebug) {
					ABJ404_Solution_ServiceLocator::get('request_context')->debug_info = 'Applying custom regex "' . $regexURL . '" to URL: ' .
						$requestedURL;
				}
				$regexURLStr = is_string($regexURL) ? $regexURL : '';
				$queryMode = ABJ404_Solution_QueryStringHelper::storedQueryMode($row);
				$matchURL = $this->subjectMatchedBy($regexURLStr, $queryMode, $requestedURL, $subjectsByMode);
				if ($isDebug) {
					ABJ404_Solution_ServiceLocator::get('request_context')->debug_info = 'Cleared after regex.';
				}
				if ($matchURL === null || ($isServable !== null && !$isServable($row))) {
					continue;
				}

				$permalink = $this->permalinkForRule($row, $queryMode, $options);
				$originalPermalink = $isDebug ? $permalink : null;

				$permalink = $this->applyCapturedGroupsToDestination($permalink, $regexURLStr, $matchURL, $isDebug);
				if ($permalink === null) {
					continue;
				}

				if ($isDebug) {
					$this->logger->debugMessage("Found matching regex. Original permalink" .
						json_encode($originalPermalink) . ", final: " .
						json_encode($permalink));
				}

				return $permalink;
			}

			return null;
		} catch (ABJ404_Solution_ViewQueryFailureException $error) {
			// The executor already logged the query error. Retain it for callers
			// that must distinguish an unreadable rule set from a successful miss.
			return array('last_error' => $error->getMessage());
		}
	}

	/**
	 * The part of the request a rule's regex matches: the first of the request's subjects
	 * (see RegexRuleSubjects::forRequest()) the pattern matches, or null when it matches none.
	 *
	 * @param string $regexURLStr The rule's pattern as stored.
	 * @param string|null $queryMode The rule's stored query mode (null is the default mode).
	 * @param string $requestedURL
	 * @param array<string, array<int, string>> $subjectsByMode Per-request memo of subjects, one entry per mode.
	 * @return string|null
	 */
	private function subjectMatchedBy(
		string $regexURLStr, ?string $queryMode, string $requestedURL, array &$subjectsByMode
	): ?string {
		// A stored mode of '' is an unknown value, never the default: keep their keys apart.
		$modeKey = $queryMode === null ? 'default' : 'mode:' . $queryMode;
		if (!isset($subjectsByMode[$modeKey])) {
			$subjectsByMode[$modeKey] = ABJ404_Solution_RegexRuleSubjects::forRequest(
				ABJ404_Solution_ServiceLocator::get('query_string_helper'), $requestedURL, $queryMode);
		}
		$preparedURL = $this->getPreparedRegexPattern($regexURLStr);
		foreach ($subjectsByMode[$modeKey] as $subject) {
			if (@$this->f->regexMatch($preparedURL, $subject)) {
				return $subject;
			}
		}
		return null;
	}

	/**
	 * The permalink a stored regex rule points at, before its captured groups are filled in.
	 *
	 * @param array<string, mixed> $row The stored rule.
	 * @param string|null $queryMode The rule's stored query mode.
	 * @param array<string, mixed>|null $options The matching options passed through to the permalink resolver.
	 * @return array<string, mixed>
	 */
	private function permalinkForRule(array $row, ?string $queryMode, ?array $options): array {
		$rowType = ABJ404_Solution_ExactInteger::readOr($row['type'] ?? null, PHP_INT_MIN, 0);
		$rowDest = isset($row['final_dest']) && is_scalar($row['final_dest']) ? (string)$row['final_dest'] : '';
		if ($rowType === (int)ABJ404_TYPE_EXTERNAL) {
			$permalink = array(
				'id' => 0,
				'type' => ABJ404_TYPE_EXTERNAL,
				'link' => $rowDest,
				'title' => '',
				'score' => 100,
			);
		} else {
			$idAndType = $rowDest . '|' . $row['type'];
			$permalink = ABJ404_Solution_PermalinkResolver::permalinkInfoToArray($idAndType, 0,
				null, $options);
		}
		$permalink['query_mode'] = $queryMode;
		$permalink['rule_id'] = ABJ404_Solution_ExactInteger::readOr($row['id'] ?? null, 1, 0);
		$permalink['matching_regex'] = $row['url'];
		$permalink['code'] = ABJ404_Solution_ExactInteger::readOr($row['code'] ?? null, PHP_INT_MIN, 0);
		return $permalink;
	}

	/**
	 * Fill a matched regex rule's `$N` destination with the groups captured from the
	 * requested URL. Null means captured text would have chosen the redirect's origin
	 * (scheme, userinfo, host or port), so the rule must be treated as not matching.
	 *
	 * @param array<string, mixed> $permalink The matched rule's permalink array.
	 * @param string $regexURLStr The rule's regex, used for the capture groups.
	 * @param string $requestedURL
	 * @param bool $isDebug
	 * @return array<string, mixed>|null The permalink with its link filled in, or null when the rule is skipped.
	 */
	private function applyCapturedGroupsToDestination(
		array $permalink, string $regexURLStr, string $requestedURL, bool $isDebug
	): ?array {
		$permLinkStr = isset($permalink['link']) && is_string($permalink['link']) ? $permalink['link'] : '';
		$hasCaptureGroup = ($this->f->strpos($regexURLStr, '(') !== false);
		$hasReplacementToken = ($this->f->strpos($permLinkStr, '$') !== false);
		if (!($hasCaptureGroup && $hasReplacementToken)) {
			return $permalink;
		}

		$captures = array();
		@$this->f->regexMatch($regexURLStr, $requestedURL, $captures);
		$captures = ABJ404_Solution_RegexRuleSubjects::captures(is_array($captures) ? $captures : array(), $requestedURL);

		$substitutedLink = $this->destinationSubstitutor->substitute($permLinkStr, $captures);
		if ($substitutedLink === null) {
			// A rule saved before the save-time check can put $N inside the origin;
			// then ordinary captures are refused, and the line names the fix.
			$reason = $this->destinationSubstitutor->keepsTokensOutsideTheOrigin($permLinkStr)
				? 'captured text would change the redirect origin (scheme, userinfo, host or port)'
				: 'its destination "' . $permLinkStr . '" puts a capture token inside the scheme, ' .
					'userinfo, host or port, so captured text is refused. Edit the rule to write the ' .
					'host literally and use $N only in the path, query or fragment';
			// Keep the requested URL debug-only like the other matcher lines.
			$this->logger->debugMessage(
				'Regex redirect rule skipped: the substituted destination of regex "' .
				$regexURLStr . '" was rejected because ' . $reason .
				($isDebug ? '. Requested URL: ' . $requestedURL : '')
			);
			return null;
		}
		$permalink['link'] = $substitutedLink;
		return $permalink;
	}

	/**
	 * @param string $regexURL
	 * @return string
	 */
	private function getPreparedRegexPattern($regexURL) {
		if (isset($this->preparedRegexPatternCache[$regexURL])) {
			return $this->preparedRegexPatternCache[$regexURL];
		}

		$prepared = $this->f->str_replace('/', '\/', $regexURL);
		if (count($this->preparedRegexPatternCache) < self::PREPARED_REGEX_PATTERN_CACHE_MAX_COUNT) {
			$this->preparedRegexPatternCache[$regexURL] = $prepared;
		}
		return $prepared;
	}

    /** Find a match using an exact slug match.
	 * @param string $requestedURL
	 * @return array<string, mixed>|null
	 */
	function getPermalinkUsingSlug(string $requestedURL) {

		// Drop only empty segments: a bare array_filter() would also drop a segment that is just "0".
		$exploded = array_filter(explode('/', $requestedURL), static fn(string $segment): bool => $segment !== '');
		if (count($exploded) === 0) {
			return null;
		}
		$postSlug = end($exploded);
		$postsBySlugRows = $this->contentRepository->getPublishedPagesAndPostsIDs(array('slug' => $postSlug));
		if (count($postsBySlugRows) == 1) {
			$post = reset($postsBySlugRows);
			$postId = (is_object($post) && property_exists($post, 'id')) ? $post->id : null;
			if ($postId === null) {
				return null;
			}
			$permalink = array();
			$permalink['id'] = $postId;
			$permalink['type'] = ABJ404_TYPE_POST;
			$permalink['score'] = 100;
			$permalink['title'] = get_the_title($postId);
			$permalink['link'] = get_permalink($postId);

			return $permalink;

		} else if (count($postsBySlugRows) > 1) {
            $this->logger->debugMessage("More than one post found with the slug, so no redirect was " .
                    "created. Slug: " . $postSlug);
		} else {
			$this->logger->debugMessage("No posts or pages matching slug: " . esc_html($postSlug));
		}

		return null;
	}

	/**
	 * @param string $requestedURL
	 * @return bool
	 */
	function requestIsForAnImage(string $requestedURL): bool {
        $imageExtensions = array(".jpg", ".jpeg", ".gif", ".png", ".tif", ".tiff", ".bmp", ".pdf",
            ".jif", ".jif", ".jp2", ".jpx", ".j2k", ".j2c", ".pcd");

		$returnVal = false;

		foreach ($imageExtensions as $extension) {
			if ($this->f->endsWithCaseInsensitive($requestedURL, $extension)) {
				$returnVal = true;
				break;
			}
		}

		return $returnVal;
	}

	/**
	 * @param array<int, object> $rowsAsObject
	 * @return array<int, array<string, mixed>>
	 */
	function getOnlyIDandTermID(array $rowsAsObject): array {
		$rows = array();
		$objectRow = array_pop($rowsAsObject);
		while ($objectRow != null) {
            $rows[] = array(
                'id' => property_exists($objectRow, 'id') == true ? $objectRow->id : null,
                'term_id' => property_exists($objectRow, 'term_id') == true ? $objectRow->term_id : null,
            	'url' => property_exists($objectRow, 'url') == true ? $objectRow->url : null
                );
            $objectRow = array_pop($rowsAsObject);
		}

		return $rows;
	}

	/**
	 * The candidate list already computed for this URL and scope: the copy this request holds, else the
	 * stored one. A list computed for another scope is never returned (categories the caller does not want
	 * would be offered, or a "no match" computed without them would hide a match).
	 *
	 * @param string $requestedURL
	 * @param ABJ404_Solution_SpellingMatchScope|null $scope Through 4.4.2 this took the URL alone, and a request that runs
	 *     while the plugin updates can still hold that release's caller. With no scope nothing is known to match, and the
	 *     caller computes the list itself.
	 * @return array<int|string, mixed>
	 */
	function getFromPermalinkCache(string $requestedURL, ?ABJ404_Solution_SpellingMatchScope $scope = null): array {
		if ($scope === null) {
			return array();
		}
        $ctx = ABJ404_Solution_ServiceLocator::get('request_context');
        if (!empty($ctx->permalinks_found) && $ctx->permalinks_found_scope === $scope->key()) {
			$permalinks = json_decode($ctx->permalinks_found, true);
			if (is_array($permalinks)) {
				return $permalinks;
			}
		}

		$returnValue = $this->contentRepository->getSpellingPermalinksFromCache($requestedURL, $scope);
		if (is_array($returnValue) && !empty($returnValue)) {
			return $returnValue;
		}

		return array();
	}

	/**
	 * @param int $id
	 * @param string $rowType
	 * @return string|null
	 * @throws Exception
	 */
	function getPermalink($id, $rowType) {
		if ($rowType == 'pages') {
			$link = $this->contentRepository->getPermalinkFromCache($id);

			if ($link === null || trim((string)$link) === '') {
				$linkResult = get_the_permalink($id);
				$link = ($linkResult !== false) ? $linkResult : null;
			}
			return ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($link);

		} else if ($rowType == 'tags') {
			return ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString(get_tag_link($id));

		} else if ($rowType == 'categories') {
			return ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString(get_category_link($id));

		} else if ($rowType == 'image') {
			$src = wp_get_attachment_image_src($id, "attached-image");
			if ($src == false || !is_array($src)) {
				return null;
			}
			return ABJ404_Solution_ServiceLocator::get('sanitizer')->normalizeUrlString($src[0]);

		} else {
			throw new \Exception("Unknown row type ..."); // allow-raw-error: assertion, should never reach user
		}
	}

    /** Turns "/abc/defg" into "defg"
	 * @param string $url
	 * @return string
	 */
	function getLastURLPart($url) {
		$parts = explode("/", $url);
		$lastPart = '';
		for ($i = count($parts) - 1; $i >= 0; $i--) {
			$lastPart = $parts[$i];
			if (trim($lastPart) != "") {
				break;
			}
		}

		if (trim($lastPart) == "") {
			return $url;
		}

		return $lastPart;
	}

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SpellURLMatcher::class);
}
