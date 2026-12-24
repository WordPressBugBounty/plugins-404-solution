<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/PublishedContentLookupInterface.php';
require_once __DIR__ . '/OldSlugLookupInterface.php';

/**
 * Aggregate type for the content-area repository.
 *
 * Bundles the published-content lookup and old-slug lookup sub-interfaces and
 * declares the permalink-cache and spelling-cache contracts directly. The
 * permalink/spelling declarations used to live in their own segment interfaces
 * (PermalinkCacheRepositoryInterface / SpellingCacheRepositoryInterface), but no
 * caller ever narrowed to a single segment, so they were folded back here to
 * remove unrealized-ISP indirection. New code should depend on the smallest
 * sub-interface it actually uses; this composite is preserved so existing typed
 * callers (e.g. DataAccess delegate, the ContentRepository constructor)
 * continue to compile.
 */
interface ABJ404_Solution_ContentRepositoryInterface extends
    ABJ404_Solution_PublishedContentLookupInterface,
    ABJ404_Solution_OldSlugLookupInterface {

    /**
     * Read immediate children for one bounded taxonomy frontier.
     *
     * @param array{taxonomy:string,parents:array<int,mixed>,limit:mixed} $request
     * @return array{state:'read',ids:array<int,int>}|array{state:'failed',error:string}
     */
    public function readTermChildIds(array $request): array;

    /**
     * @param array{type:string,after_id:int,limit:int} $request
     * @return array{state:string,rows:array<int,object>}
     */
    public function readMaintenanceTermPage(array $request): array;

    /**
     * @param array{type:string,limit:int} $request
     * @return array{state:string,rows:array<int,object>}
     */
    public function readMaintenanceTermOrphans(array $request): array;

    // --- Permalink cache table: read, write, repopulate, truncate. The cache
    // exists because resolving a post ID -> permalink is too expensive to do
    // per-request on large sites, so a denormalized table keeps the answer ready.

    /** @return string Empty when the permalink cache was emptied; otherwise the database's own error text. */
    public function truncatePermalinkCacheTable(): string;

    /** @param int $post_id @return void */
    public function removeFromPermalinkCache(int $post_id): void;

    /**
     * @param int|string $id
     * @return string|null
     */
    public function getPermalinkFromCache($id);

    /**
     * @param array<int, int> $ids
     * @return array<int, object>
     */
    public function getPermalinksByIds(array $ids);

    /**
     * @param int|string $id
     * @return array<string, mixed>|null
     */
    public function getPermalinkEtcFromCache($id);

    /** @return array<string, mixed> */
    public function updatePermalinkCache();

    /** @return array<string, mixed> */
    public function updatePermalinkCacheParentPages();

    /** @return int */
    public function getPermalinkCacheCount(): int;

    // --- Spelling cache: stores the result of an expensive Levenshtein scan
    // keyed on the requested URL, with explicit invalidation.

    /**
     * @param string $requestedURLRaw
     * @param mixed $returnValue
     * @param ABJ404_Solution_SpellingMatchScope $scope The kinds of content the match looked at; a result is only an answer for its own scope.
     * @return void
     */
    public function storeSpellingPermalinksToCache(string $requestedURLRaw, $returnValue,
            ABJ404_Solution_SpellingMatchScope $scope): void;

    /**
     * @param string $requestedURLRaw
     * @param ABJ404_Solution_SpellingMatchScope $scope Only the result stored for this scope is returned.
     * @return mixed
     */
    public function getSpellingPermalinksFromCache(string $requestedURLRaw, ABJ404_Solution_SpellingMatchScope $scope);

    /** @return string Empty when the spelling cache was emptied; otherwise the database's own error text. */
    public function deleteSpellingCache(): string;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ContentRepositoryInterface::class);
}
