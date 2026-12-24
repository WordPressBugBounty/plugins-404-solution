<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Empties the n-gram cache table and makes everything that was computed from its old rows stale.
 *
 * Two callers empty this table: the synchronous rebuild (NGramCacheSyncRebuilder) before it refills it, and
 * `wp abj404 flush-cache` (WPCLICommands). Each used to carry its own TRUNCATE, and the copies disagreed about the
 * part that is easy to forget: the CLI copy never invalidated the coverage caches, so for up to a day after a
 * flush the plugin kept answering "the n-gram cache covers 97% of pages" over a table with no rows. Keeping the
 * statement, the refusal handling and the invalidation in this one class means a caller cannot empty the table
 * without doing the rest.
 *
 * What this class does NOT own: the records that say the cache was built (the "initialized" flag and the rebuild
 * cursors). Those belong to ABJ404_Solution_NGramRebuildProgressState::markEmpty(), because a rebuild that is about
 * to refill the table writes them itself, and only a caller whose table stays empty has to void them.
 *
 * Lock ownership: like the table's other writers, this class assumes the caller holds the shared 'ngram_rebuild'
 * lock when a rebuild or a batch insert could run at the same time (the synchronous rebuilder's orchestrator does).
 * The CLI flush has never taken it; a flush that overlaps a batch insert leaves a cache that the next rebuild tick
 * fills, which is what a partly built cache already is.
 *
 * Why a class of its own, constructed by the rebuilder with `new`, rather than a new method on an existing class:
 * a request that is still running while the plugin updates holds the previous release's classes. A method added to
 * a released class that another class then calls is undefined on the old copy, and the rebuilder's released
 * constructor (dbCore, rebuilder, coveragePolicy, logger) keeps working only if its arguments are enough to build
 * this class. A new class has no old copy to disagree with.
 */
class ABJ404_Solution_NGramCacheEmptier {

    /** @var ABJ404_Solution_DatabaseCore */
    private $dbCore;

    /** @var Closure The coverage policy's invalidateCoverageCaches(), bound once the policy has been checked. */
    private $invalidateCoverageCaches;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_DatabaseCore $dbCore
     * @param mixed $coveragePolicy Object exposing invalidateCoverageCaches(). Checked here, before any table is
     *     touched: the upgrade facade may hand over a legacy facade that only has that one method, so it is judged
     *     by what it can do, not by its class.
     * @param ABJ404_Solution_Logging $logger
     */
    public function __construct($dbCore, $coveragePolicy, $logger) {
        if (!is_object($coveragePolicy) || !method_exists($coveragePolicy, 'invalidateCoverageCaches')) {
            throw new RuntimeException('NGramCacheEmptier requires a coverage policy with invalidateCoverageCaches().');
        }
        $this->dbCore = $dbCore;
        $this->invalidateCoverageCaches = Closure::fromCallable(array($coveragePolicy, 'invalidateCoverageCaches'));
        $this->logger = $logger;
    }

    /**
     * TRUNCATE the n-gram cache table and, once the database has confirmed it, invalidate the coverage caches
     * (the ratio transient and the version that keys every cached coverage answer) so SpellChecker never sees
     * numbers that describe rows which are gone.
     *
     * A refusal leaves the table, and so the coverage caches, exactly as they were. An infrastructure error (a
     * missing table, a full disk, a read-only replica) is handed to the shared classifier, which already knows
     * whether the plugin should surface it; only an error it does not recognise is logged here.
     *
     * @return string Empty when the table was emptied; otherwise the database's own error text.
     */
    public function emptyCache(): string {
        // skip_repair: TRUNCATE itself is the recovery path during a rebuild, so a missing table must not send
        // this statement into the missing-table repairer, which would recurse into the rebuild.
        $error = ABJ404_Solution_DatabaseMutationResultValidator::errorOf(
            $this->dbCore->queryAndGetResults('TRUNCATE TABLE `{wp_abj404_ngram_cache}`', array('skip_repair' => true)),
            'The n-gram cache truncate did not confirm success.'
        );
        if ($error !== '') {
            if (!$this->dbCore->errorClassifier()->classifyAndHandleInfrastructureError($error)) {
                $this->logger->errorMessage("Failed to truncate N-gram cache table: " . $error);
            }
            return $error;
        }

        $invalidateCoverageCaches = $this->invalidateCoverageCaches;
        $invalidateCoverageCaches();
        return '';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramCacheEmptier::class);
}
