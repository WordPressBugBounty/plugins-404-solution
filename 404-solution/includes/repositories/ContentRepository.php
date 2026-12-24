<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/ContentRepositoryInterface.php';
require_once __DIR__ . '/PublishedContentRepository.php';
require_once __DIR__ . '/PublishedTermsProvider.php';
require_once __DIR__ . '/PermalinkCacheRepository.php';
require_once __DIR__ . '/SpellingCacheRepository.php';
require_once __DIR__ . '/OldSlugRepository.php';

/**
 * Stable facade for published-content, cache, and old-slug repository operations.
 *
 * The legacy public contract remains here so existing callers can keep one
 * injection point while the data-access responsibilities live in focused
 * repositories.
 */
class ABJ404_Solution_ContentRepository implements ABJ404_Solution_ContentRepositoryInterface {

    /** @var ABJ404_Solution_PublishedContentRepository */
    private $publishedContentRepository;

    /** @var ABJ404_Solution_PublishedTermsProvider */
    private $publishedTermsProvider;

    /** @var ABJ404_Solution_PermalinkCacheRepository */
    private $permalinkCacheRepository;

    /** @var ABJ404_Solution_SpellingCacheRepository */
    private $spellingCacheRepository;

    /** @var ABJ404_Solution_OldSlugRepository */
    private $oldSlugRepository;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param ABJ404_Solution_Functions|null $functions
     * @param ABJ404_Solution_Logging|null $logging
     * @param mixed $optionsProvider Object exposing getOptions(): array. Defaults to options_repository service.
     * @param ABJ404_Solution_DatabaseErrorClassifier|null $errorClassifier
     * @param ABJ404_Solution_DatabaseCollationHelper|null $collationHelper
     * @param ABJ404_Solution_PublishedContentRepository|null $publishedContentRepository
     * @param ABJ404_Solution_PermalinkCacheRepository|null $permalinkCacheRepository
     * @param ABJ404_Solution_SpellingCacheRepository|null $spellingCacheRepository
     * @param ABJ404_Solution_OldSlugRepository|null $oldSlugRepository
     * @param ABJ404_Solution_PublishedTermsProvider|null $publishedTermsProvider
     */
    public function __construct(
        ABJ404_Solution_DatabaseCore $dbCore,
        $functions = null,
        $logging = null,
        $optionsProvider = null,
        $errorClassifier = null,
        $collationHelper = null,
        $publishedContentRepository = null,
        $permalinkCacheRepository = null,
        $spellingCacheRepository = null,
        $oldSlugRepository = null,
        $publishedTermsProvider = null
    ) {
        $f = $functions !== null ? $functions : ABJ404_Solution_ServiceLocator::get('functions');
        $logger = $logging !== null ? $logging : ABJ404_Solution_ServiceLocator::get('logging');
        $resolvedErrorClassifier = $errorClassifier !== null ? $errorClassifier : $dbCore->errorClassifier();
        $resolvedCollationHelper = $collationHelper !== null ? $collationHelper : $dbCore->collationHelper();

        $this->publishedContentRepository = $publishedContentRepository !== null
            ? $publishedContentRepository
            : new ABJ404_Solution_PublishedContentRepository(
                $dbCore,
                $f,
                $logger,
                $optionsProvider,
                $resolvedErrorClassifier,
                $resolvedCollationHelper
            );
        $this->publishedTermsProvider = $publishedTermsProvider !== null
            ? $publishedTermsProvider
            : new ABJ404_Solution_PublishedTermsProvider(
                $dbCore,
                $logger,
                $resolvedErrorClassifier,
                null,
                $f,
                $optionsProvider
            );
        $this->permalinkCacheRepository = $permalinkCacheRepository !== null
            ? $permalinkCacheRepository
            : new ABJ404_Solution_PermalinkCacheRepository($dbCore);
        $this->spellingCacheRepository = $spellingCacheRepository !== null
            ? $spellingCacheRepository
            : new ABJ404_Solution_SpellingCacheRepository($dbCore, $f);
        $this->oldSlugRepository = $oldSlugRepository !== null
            ? $oldSlugRepository
            : new ABJ404_Solution_OldSlugRepository($dbCore, $f);
    }

    /** @inheritDoc */
    public function getPublishedPagesAndPostsIDs(array $criteria = array()) {
        return $this->publishedContentRepository->getPublishedPagesAndPostsIDs($criteria);
    }

    /**
     * Get the next raw post ID boundary before applying candidate filters.
     *
     * @return array{throughId:int,isLast:bool}|null Null when the read failed.
     */
    public function readPostIdWindow(int $afterId, int $limit): ?array {
        return $this->publishedContentRepository->readPostIdWindow($afterId, $limit);
    }

    /**
     * Read eligible post candidates within a bounded ID interval.
     *
     * @param array{afterId:int,throughId:int} $window
     * @return array<int, object>|null Null when the read failed.
     */
    public function readPublishedPostWindow(array $window, int $permalinkLength): ?array {
        return $this->publishedContentRepository->readPublishedPostWindow($window, $permalinkLength);
    }

    public function lastTermReadSucceeded(): bool {
        return $this->publishedTermsProvider->lastTermReadSucceeded();
    }

    /** @inheritDoc */
    public function getPublishedTags($slug = null, $limit = null) {
        return $this->publishedTermsProvider->getPublishedTags($slug, $limit);
    }

    /**
     * @param array{type:string,after_id:int,limit:int} $request
     * @return array{state:string,rows:array<int,object>}
     */
    public function readMaintenanceTermPage(array $request): array {
        return $this->publishedTermsProvider->readMaintenanceTermPage($request);
    }

    /**
     * @param array{type:string,limit:int} $request
     * @return array{state:string,rows:array<int,object>}
     */
    public function readMaintenanceTermOrphans(array $request): array {
        return $this->publishedTermsProvider->readMaintenanceTermOrphans($request);
    }

    /** @inheritDoc */
    public function readTermChildIds(array $request): array {
        return $this->publishedTermsProvider->readTermChildIds($request);
    }

    /** @inheritDoc */
    public function addURLToTermsRows($rows) {
        return $this->publishedTermsProvider->addURLToTermsRows($rows);
    }

    /** @inheritDoc */
    public function getPublishedCategories($term_id = null, $slug = null, $limit = null) {
        return $this->publishedTermsProvider->getPublishedCategories($term_id, $slug, $limit);
    }

    /** @inheritDoc */
    public function truncatePermalinkCacheTable(): string {
        return $this->permalinkCacheRepository->truncatePermalinkCacheTable();
    }

    /** @inheritDoc */
    public function removeFromPermalinkCache(int $post_id): void {
        $this->permalinkCacheRepository->removeFromPermalinkCache($post_id);
    }

    /** @inheritDoc */
    public function getPermalinkFromCache($id) {
        return $this->permalinkCacheRepository->getPermalinkFromCache($id);
    }

    /** @inheritDoc */
    public function getPermalinksByIds(array $ids) {
        return $this->permalinkCacheRepository->getPermalinksByIds($ids);
    }

    /** @inheritDoc */
    public function getPermalinkEtcFromCache($id) {
        return $this->permalinkCacheRepository->getPermalinkEtcFromCache($id);
    }

    /** @inheritDoc */
    public function updatePermalinkCache() {
        return $this->permalinkCacheRepository->updatePermalinkCache();
    }

    /** @inheritDoc */
    public function updatePermalinkCacheParentPages() {
        return $this->permalinkCacheRepository->updatePermalinkCacheParentPages();
    }

    /** @inheritDoc */
    public function getPermalinkCacheCount(): int {
        return $this->permalinkCacheRepository->getPermalinkCacheCount();
    }

    /** @inheritDoc */
    public function storeSpellingPermalinksToCache(string $requestedURLRaw, $returnValue,
            ?ABJ404_Solution_SpellingMatchScope $scope = null): void {
        $this->spellingCacheRepository->storeSpellingPermalinksToCache($requestedURLRaw, $returnValue, $scope);
    }

    /** @inheritDoc */
    public function getSpellingPermalinksFromCache(string $requestedURLRaw, ?ABJ404_Solution_SpellingMatchScope $scope = null) {
        return $this->spellingCacheRepository->getSpellingPermalinksFromCache($requestedURLRaw, $scope);
    }

    /** @inheritDoc */
    public function deleteSpellingCache(): string {
        return $this->spellingCacheRepository->deleteSpellingCache();
    }

    /** @inheritDoc */
    public function getOldSlug($post_id) {
        return $this->oldSlugRepository->getOldSlug($post_id);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ContentRepository::class);
}
