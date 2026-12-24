<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Optional dependency bundle for
 * {@see ABJ404_Solution_NGramRebuilder::__construct()}.
 *
 * Replaces a 6-positional-parameter constructor (criterion 220 Interface
 * Size). Every field is nullable; the consumer keeps its per-field
 * `?? ABJ404_Solution_ServiceLocator::get(...)` resolution and the post-resolution type guard. The
 * dbCore field is legitimately null at the NGramFilter call site.
 */
// allow-no-test-found: pure dependency-bundle DTO (nullable public fields, constructor-only assignment, no behavior); fields consumed by ABJ404_Solution_NGramRebuilder, driven through the spell-check n-gram prefilter path in SpellCheckerNGramPrefilterTest and SpellCheckerPrefilteringTest.
class ABJ404_Solution_NGramRebuilderDependencies {

    /** @var ABJ404_Solution_DatabaseCore|null */
    public $dbCore;

    /** @var ABJ404_Solution_Logging|null */
    public $logging;

    /** @var ABJ404_Solution_Functions|null */
    public $functions;

    /** @var ABJ404_Solution_NGramExtractor|null */
    public $extractor;

    /** @var ABJ404_Solution_NGramCacheRepository|null */
    public $repo;

    /** @var ABJ404_Solution_NGramCoveragePolicy|null */
    public $coveragePolicy;

    /**
     * @param ABJ404_Solution_DatabaseCore|null $dbCore
     * @param ABJ404_Solution_Logging|null $logging
     * @param ABJ404_Solution_Functions|null $functions
     * @param ABJ404_Solution_NGramExtractor|null $extractor
     * @param ABJ404_Solution_NGramCacheRepository|null $repo
     * @param ABJ404_Solution_NGramCoveragePolicy|null $coveragePolicy
     */
    public function __construct($dbCore = null, $logging = null, $functions = null,
            $extractor = null, $repo = null, $coveragePolicy = null) {
        $this->dbCore = $dbCore;
        $this->logging = $logging;
        $this->functions = $functions;
        $this->extractor = $extractor;
        $this->repo = $repo;
        $this->coveragePolicy = $coveragePolicy;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_NGramRebuilderDependencies::class);
}
