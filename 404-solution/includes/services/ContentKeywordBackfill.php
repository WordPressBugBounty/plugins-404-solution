<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

require_once __DIR__ . '/../spelling/ContentKeywordExtractor.php';

/**
 * Fills the permalink cache's missing content keywords in bounded batches.
 * Reads and writes through the supplied keyword repository and leaves cache
 * rebuild scheduling and locking to its caller.
 */
final class ABJ404_Solution_ContentKeywordBackfill {
    /**
     * Maximum content-keyword batches a single run will process, independent of
     * the wall-clock budget. Guarantees termination even when the budget clock
     * does not advance (a frozen/injected clock) or when the keyword write is
     * silently not sticking, so the same rows keep coming back forever. At
     * populateContentKeywords()'s default batch size of 500 posts this is
     * 10,000 posts per run, well above what any realistic budget affords.
     */
    const MAX_KEYWORD_BATCHES_PER_RUN = 20;

    /**
     * Populate content keywords in batches while wall-clock budget remains.
     *
     * Starts a batch only while budget remains. The set-based cache work runs
     * before this method and can consume the entire caller budget by itself;
     * starting a 500-post PHP batch after that point would make the deadline a
     * decorative hint instead of a real request bound.
     *
     * Both early exits (budget spent, batch cap reached) mean "we stopped
     * before finding out", which is NOT the same question as "is there more to
     * do" -- so they ask, rather than assume. Assuming is production report 296
     * (urbanseed.info): a frontend 404 calls this with a one-second budget, the
     * set-based work above spends it before batch zero, and a site whose 73
     * published posts all had keywords already re-armed the cron chain on every
     * single 404. Fifty duplicate-event refusals a day for a pass with nothing
     * in it.
     *
     * @param float $deadline Epoch seconds (microsecond precision) after which
     *   no further batch may start.
     * @param mixed $repository Existing keyword read/write provider.
     * @param callable():int $populate Virtual entry for one keyword batch.
     * @return bool|null True when work remains, false when converged, null on a failed read or write.
     */
    public static function populateWithinBudget($repository, float $deadline, callable $populate): ?bool {
        $clock = ABJ404_Solution_ServiceLocator::clock();
        for ($batch = 0; $batch < self::MAX_KEYWORD_BATCHES_PER_RUN; $batch++) {
            if ($clock->nowFloat() >= $deadline) {
                $remaining = self::keywordWorkRemains($repository);
                return self::operationSucceeded($repository) ? $remaining : null;
            }
            $updated = $populate();
            if (!self::operationSucceeded($repository)) { return null; }
            if ($updated === 0) {
                // Nothing left needing keywords: the corpus is converged, so
                // there is nothing to reschedule.
                return false;
            }
        }
        $remaining = self::keywordWorkRemains($repository);
        return self::operationSucceeded($repository) ? $remaining : null;
    }

    /** @param mixed $repository */
    public static function operationSucceeded($repository): bool {
        return is_object($repository)
            && method_exists($repository, 'lastKeywordOperationSucceeded')
            && $repository->lastKeywordOperationSucceeded() === true;
    }

    /**
     * Whether any published post still lacks content keywords.
     *
     * Deliberately a one-row existence probe rather than a batch: it runs
     * precisely when the caller's budget is already spent (or its batch
     * allowance used up), so fetching 500 post bodies to answer a yes/no
     * question would turn the deadline back into the decorative hint that
     * bounding this pass exists to prevent.
     *
     * The caller checks the repository's operation outcome separately so an
     * unreadable query cannot be mistaken for a completed rebuild.
     * @param mixed $repository
     * @phpstan-impure
     */
    private static function keywordWorkRemains($repository): bool {
        return self::getPostsNeedingContentKeywords($repository, 1) !== array();
    }

    /**
     * Populate content_keywords for permalink cache rows that have NULL.
     *
     * Reads post_content, strips HTML/shortcodes, filters stop words,
     * keeps top keywords by frequency. Runs in batches to stay within
     * PHP time limits.
     *
     * @param mixed $repository
     * @param int $batchSize Maximum posts to process per call.
     * @return int Number of rows updated.
     * @phpstan-impure
     */
    public static function populate($repository, int $batchSize): int {
        $rows = self::getPostsNeedingContentKeywords($repository, $batchSize);

        if (!self::operationSucceeded($repository) || empty($rows)) {
            return 0;
        }

        $idToKeywords = array();
        foreach ($rows as $row) {
            if (!is_object($row)) {
                continue;
            }
            $id = isset($row->id) ? (int)$row->id : 0;
            if ($id <= 0) {
                continue;
            }
            $content = isset($row->post_content) && is_string($row->post_content) ? $row->post_content : '';
            $idToKeywords[$id] = ABJ404_Solution_ContentKeywordExtractor::extract($content);
        }

        if (empty($idToKeywords)) {
            return 0;
        }

        self::bulkUpdateContentKeywords($repository, $idToKeywords);

        return count($idToKeywords);
    }

    /**
     * @param mixed $repository
     * @param int $batchSize
     * @return array<int, mixed>
     */
    private static function getPostsNeedingContentKeywords($repository, int $batchSize): array {
        if (!is_object($repository) || !method_exists($repository, 'getPostsNeedingContentKeywords')) {
            return array();
        }
        $rows = call_user_func(array($repository, 'getPostsNeedingContentKeywords'), $batchSize);
        return is_array($rows) ? $rows : array();
    }

    /** One-row progress witness used only by the post-response consumer.
     * @param mixed $repository
     */
    public static function firstPendingKeywordId($repository): ?int {
        $rows = self::getPostsNeedingContentKeywords($repository, 1);
        $row = $rows[0] ?? null;
        return is_object($row) ? ABJ404_Solution_ExactInteger::read($row->id ?? null, 1) : null;
    }

    /**
     * @param mixed $repository
     * @param array<int, string> $idToKeywords
     * @return void
     */
    private static function bulkUpdateContentKeywords($repository, array $idToKeywords): void {
        if (!is_object($repository) || !method_exists($repository, 'bulkUpdateContentKeywords')) {
            return;
        }
        call_user_func(array($repository, 'bulkUpdateContentKeywords'), $idToKeywords);
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ContentKeywordBackfill::class);
}
