<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Candidate filtering, scoring, and matching on posts/tags/categories
 * for the spell-checking subsystem.
 *
 * Extracted from SpellCheckerTrait_CandidateFiltering as a standalone class
 * with explicit dependency injection.
 */
class ABJ404_Solution_SpellCandidateFilter {

	/** @var ABJ404_Solution_Functions */
	private $f;

	/** @var ABJ404_Solution_Logging */
	private $logger;

	/** @var ABJ404_Solution_ContentRepository */
	private $contentRepository;

	/** @var ABJ404_Solution_SpellURLMatcher */
	private $urlMatcher;

	/** @var ABJ404_Solution_SpellLevenshteinEngine */
	private $levenshteinEngine;

	/** @var ABJ404_Solution_SpellPostListeners */
	private $postListeners;

	/** @var ABJ404_Solution_SpellSuggestionExclusionPolicy */
	private $exclusionPolicy;

	/** @var ABJ404_Solution_SpellSuggestionScorer */
	private $suggestionScorer;

	/** @var array<int, string> */
	private array $separatingCharacters;

	/**
	 * @param ABJ404_Solution_Functions $functions
	 * @param ABJ404_Solution_PluginLogic $logic
	 * @param ABJ404_Solution_Logging $logger
	 * @param ABJ404_Solution_ContentRepository $contentRepository
	 * @param ABJ404_Solution_SpellURLMatcher $urlMatcher
	 * @param ABJ404_Solution_SpellLevenshteinEngine $levenshteinEngine
	 * @param ABJ404_Solution_SpellPostListeners $postListeners
	 * @param string|int|null $custom404PageID
	 * @param array<int, string> $separatingCharacters
	 * @param array<int, string> $separatingCharactersForImages
	 */
	public function __construct(
		$functions, $logic, $logger, $contentRepository,
		$urlMatcher, $levenshteinEngine, $postListeners,
		$custom404PageID, array $separatingCharacters, array $separatingCharactersForImages
	) {
		$this->f = $functions;
		$this->logger = $logger;
		$this->contentRepository = $contentRepository;
		$this->urlMatcher = $urlMatcher;
		$this->levenshteinEngine = $levenshteinEngine;
		$this->postListeners = $postListeners;
		$this->separatingCharacters = $separatingCharacters;
		$this->exclusionPolicy = new ABJ404_Solution_SpellSuggestionExclusionPolicy(
			$functions, $logic, $logger, $urlMatcher, $custom404PageID
		);
		// Build the term candidate source around THIS scorer's own
		// $contentRepository (its full-scan fallback target), pulling only the
		// n-gram collaborators from the container. Resolving a fully
		// container-wired source instead would bind the fallback to the
		// container's content_repository, which can differ from the repository
		// this scorer was constructed with (e.g. test doubles).
		$ngramFilterResolved = self::resolveOptionalService('ngram_filter');
		$publishedTermsProviderResolved = self::resolveOptionalService('published_terms_provider');
		$termCoveragePolicyResolved = self::resolveOptionalService('term_ngram_coverage_policy');
		$termCandidateSource = new ABJ404_Solution_TermCandidateSource(
			$contentRepository,
			$ngramFilterResolved instanceof ABJ404_Solution_NGramFilter ? $ngramFilterResolved : null,
			$publishedTermsProviderResolved instanceof ABJ404_Solution_PublishedTermsProvider ? $publishedTermsProviderResolved : null,
			$termCoveragePolicyResolved instanceof ABJ404_Solution_TermNGramCoveragePolicy ? $termCoveragePolicyResolved : null
		);
		$this->suggestionScorer = new ABJ404_Solution_SpellSuggestionScorer(
			$functions, $logic, $logger, $contentRepository, $urlMatcher, $levenshteinEngine,
			$separatingCharacters, $separatingCharactersForImages,
			$termCandidateSource
		);
	}

	/**
	 * Silent container lookup for an optional collaborator. Returns the
	 * registered service or null when the container or service is absent
	 * (e.g. unit tests that construct SpellCandidateFilter without bootstrap).
	 * The scorer degrades to the full taxonomy scan when these are null.
	 *
	 * @param string $serviceName
	 * @return mixed
	 */
	private static function resolveOptionalService(string $serviceName) {
		if (!class_exists('ABJ404_Solution_ServiceContainer')) {
			return null;
		}
		$container = ABJ404_Solution_ServiceContainer::getInstance();
		if (!$container->has($serviceName)) {
			return null;
		}
		return $container->get($serviceName);
	}

    /**
	 * The candidate list for a requested URL, for the categories and tags the caller wants considered.
	 * The result is stored and remembered under that scope: it answers only a reader asking for the same one.
	 *
	 * @param string $requestedURLRaw
	 * @param string $includeCats
	 * @param string $includeTags
	 * @return array<int, mixed>
	 */
	function findMatchingPosts(string $requestedURLRaw, string $includeCats = '1', string $includeTags = '1') {

		$scope = ABJ404_Solution_SpellingMatchScope::fromFlags($includeCats, $includeTags);

		$entryBudget = ABJ404_Solution_MatchingTimeBudget::current();
		if ($entryBudget !== null && !$entryBudget->hasTimeFor(0.0)) {
			$this->logger->debugMessage("Spell candidates: time budget already exhausted, returning no candidates");
			return array(array(), 'pages');
		}

		$options = ABJ404_Solution_ServiceLocator::get('options_repository')->getOptions();
		$excludePagesCount = 0;
		$excludePagesRaw = isset($options['excludePages[]']) && is_string($options['excludePages[]']) ? $options['excludePages[]'] : '';
		if (trim($excludePagesRaw) !== '') {
			$jsonResult = json_decode($excludePagesRaw);
			if (!is_array($jsonResult)) {
				$jsonResult = array($jsonResult);
			}
			$excludePagesCount = count($jsonResult);
		}
		$suggestMaxRaw = isset($options['suggest_max']) && is_scalar($options['suggest_max']) ? $options['suggest_max'] : 5;
		$maxCacheCount = absint($suggestMaxRaw) + $excludePagesCount;

		$requestedURLSpaces = $this->f->str_replace($this->separatingCharacters, " ", $requestedURLRaw);
		$requestedURLCleaned = $this->urlMatcher->getLastURLPart($requestedURLSpaces);
		$fullURLspacesCleaned = $this->f->str_replace('/', " ", $requestedURLSpaces);
		if ($fullURLspacesCleaned == $requestedURLCleaned) {
			$fullURLspacesCleaned = '';
		}

		$this->postListeners->initializePublishedPostsProvider();
		$this->levenshteinEngine->setPublishedPostsProvider(
			$this->postListeners->getPublishedPostsProvider()
		);

		$rowType = 'pages';
		$permalinks = array();
		$permalinks = $this->matchOnPosts($permalinks, $requestedURLRaw, $requestedURLCleaned,
				$fullURLspacesCleaned, $rowType);

		if ($scope->includesTags()) {
			$permalinks = $this->matchOnTags($permalinks, $requestedURLCleaned, $fullURLspacesCleaned, 'tags');
		}

		if ($scope->includesCategories()) {
			$permalinks = $this->matchOnCats($permalinks, $requestedURLCleaned, $fullURLspacesCleaned, 'categories');
		}

		$permalinks = $this->removeExcludedPages($options, $permalinks);

		arsort($permalinks);

		$permalinks = $this->removeExcludedPagesWithRegex($options, $permalinks, $maxCacheCount);

		$permalinks = array_splice($permalinks, 0, $maxCacheCount);

		$returnValue = array($permalinks,$rowType);
		$storeBudget = ABJ404_Solution_MatchingTimeBudget::current();
		if ($storeBudget !== null && $storeBudget->isExhausted()) {
			$this->logger->debugMessage("Spell candidates: time budget exhausted mid-merge, discarding partial packet");
			return array(array(), 'pages');
		}
		$this->contentRepository->storeSpellingPermalinksToCache($requestedURLRaw, $returnValue, $scope);
		$ctx = ABJ404_Solution_ServiceLocator::get('request_context');
		$ctx->permalinks_found = (string)json_encode($returnValue);
		$ctx->permalinks_found_scope = $scope->key();
		$ctx->permalinks_kept = (string)json_encode($permalinks);

		return $returnValue;
	}

	/**
	 * @param array<string, mixed> $options
	 * @param array<string, string> $permalinks
	 * @return array<string, string>
	 */
	function removeExcludedPages(array $options, array $permalinks): array {
		return $this->exclusionPolicy->removeExcludedPages($options, $permalinks);
	}

	/**
     * @param array<string, mixed> $options
     * @param array<string, string> $permalinks
     * @param int $maxCacheCount
     * @return array<string, string>
     */
    function removeExcludedPagesWithRegex(array $options, array $permalinks, int $maxCacheCount): array {
		return $this->exclusionPolicy->removeExcludedPagesWithRegex($options, $permalinks, $maxCacheCount);
    }

    /**
     * @param mixed $typeConstant
     * @return string|null
     */
    public function mapTypeConstantToString($typeConstant) {
        return $this->exclusionPolicy->mapTypeConstantToString($typeConstant);
    }

	/**
	 * @param array<string, string> $permalinks
	 * @param string $requestedURLCleaned
	 * @param string $fullURLspacesCleaned
	 * @param string $rowType
	 * @return array<string, string>
	 */
	function matchOnCats(array $permalinks, string $requestedURLCleaned, string $fullURLspacesCleaned, string $rowType): array {
		return $this->suggestionScorer->matchOnCats($permalinks, $requestedURLCleaned, $fullURLspacesCleaned);
	}

	/**
	 * @param array<string, string> $permalinks
	 * @param string $requestedURLCleaned
	 * @param string $fullURLspacesCleaned
	 * @param string $rowType
	 * @return array<string, string>
	 */
	function matchOnTags(array $permalinks, string $requestedURLCleaned, string $fullURLspacesCleaned, string $rowType): array {
		return $this->suggestionScorer->matchOnTags($permalinks, $requestedURLCleaned, $fullURLspacesCleaned);
	}

	/**
	 * @param array<string, string> $permalinks
	 * @param string $requestedURLRaw
	 * @param string $requestedURLCleaned
	 * @param string $fullURLspacesCleaned
	 * @param string $rowType
	 * @return array<string, string>
	 */
	function matchOnPosts(array $permalinks, string $requestedURLRaw, string $requestedURLCleaned, string $fullURLspacesCleaned, string $rowType): array {
		return $this->suggestionScorer->matchOnPosts($permalinks, $requestedURLRaw, $requestedURLCleaned, $fullURLspacesCleaned, $rowType);
	}

}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SpellCandidateFilter::class);
}
