<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Fans out a match request to the registered matching engines in order, picks
 * the first non-null match that survives the exclusion policy, and emits a
 * trace step per engine outcome (skipped / no-match / excluded / matched /
 * error).
 *
 * The engine list itself comes from the `abj404_matching_engines` filter via
 * `apply_filters` (resolved upstream); this class only iterates whatever it
 * was given. Profile-based engine filtering (ABJ404_Solution_EngineProfileResolver)
 * runs inside run().
 */
class ABJ404_Solution_MatchingEngineOrchestrator {

    /** @var array<int, mixed> Engines may contain non-engine items (filter abuse-tolerant). */
    private $matchingEngines;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /** @var ABJ404_Solution_RedirectExclusionPolicy */
    private $exclusionPolicy;

    /**
     * @param array<int, mixed> $matchingEngines
     * @param ABJ404_Solution_Logging $logger
     * @param ABJ404_Solution_RedirectExclusionPolicy $exclusionPolicy
     */
    function __construct(array $matchingEngines, $logger, ABJ404_Solution_RedirectExclusionPolicy $exclusionPolicy) {
        $this->matchingEngines = $matchingEngines;
        $this->logger = $logger;
        $this->exclusionPolicy = $exclusionPolicy;
    }

    /**
     * @param ABJ404_Solution_MatchRequest $request
     * @param ABJ404_Solution_FrontendPipelineTrace $trace
     * @return ABJ404_Solution_MatchResult|null
     */
    function run(ABJ404_Solution_MatchRequest $request, ABJ404_Solution_FrontendPipelineTrace $trace): ?ABJ404_Solution_MatchResult {
        ABJ404_Solution_RequestPhaseTimeline::stamp('abj404:engines');
        $budget = ABJ404_Solution_MatchingTimeBudget::fromEnvironment();
        ABJ404_Solution_MatchingTimeBudget::setCurrent($budget);

        try {
            $enginesToRun = ABJ404_Solution_EngineProfileResolver::getInstance()
                ->resolve($request->getRequestedURL(), $this->matchingEngines);

            foreach ($enginesToRun as $engine) {
                if ($budget->isExhausted() || !$budget->hasTimeFor(1.0)) {
                    $this->logger->debugMessage('Time budget exhausted (' . $budget->describe() . '), skipping remaining engines');
                    $trace->add('Time budget', 'Exhausted', $budget->describe());
                    break;
                }

                if (!($engine instanceof ABJ404_Solution_MatchingEngine)) {
                    $this->logger->warn('Matching engine is not an instance of ABJ404_Solution_MatchingEngine: ' .
                        (is_object($engine) ? get_class($engine) : gettype($engine)));
                    continue;
                }

                try {
                    if (!$engine->shouldRun($request)) {
                        $this->logger->debugMessage('Engine skipped: ' . $engine->getName());
                        $trace->add('Engine: ' . $engine->getName(), 'Skipped', 'not applicable');
                        continue;
                    }

                    $result = $engine->match($request);

                    if ($budget->isExhausted()) {
                        $this->logger->debugMessage('Time budget exhausted mid-engine (' . $engine->getName() . '), discarding result');
                        $trace->add('Engine: ' . $engine->getName(), 'Skipped', 'time budget exhausted mid-engine');
                        continue;
                    }

                    if ($result === null) {
                        $this->logger->debugMessage('Engine returned no match: ' . $engine->getName());
                        $trace->add('Engine: ' . $engine->getName(), 'No match');
                        continue;
                    }

                    if ($result->getLink() === '') {
                        $this->logger->debugMessage('Engine returned empty link, skipping: ' . $engine->getName());
                        $trace->add('Engine: ' . $engine->getName(), 'No match', 'empty link');
                        continue;
                    }

                    if ($this->exclusionPolicy->isExcluded($result, $request->getOptions())) {
                        $this->logger->debugMessage('Match excluded: ' . $engine->getName() . ' id=' . $result->getId());
                        $trace->add('Engine: ' . $engine->getName(), 'Excluded', 'post #' . $result->getId());
                        continue;
                    }

                    $this->logger->debugMessage('Engine matched: ' . $engine->getName());
                    $trace->add(
                        'Engine: ' . $engine->getName(),
                        'Matched',
                        'score ' . $result->getScore() . ' -> ' . $result->getLink()
                    );
                    return $result;
                } catch (\Throwable $e) {
                    $this->logger->warn('Matching engine error (' . $engine->getName() . '): ' . $e->getMessage());
                    $trace->add('Engine: ' . $engine->getName(), 'Error', $e->getMessage());
                    continue;
                }
            }

            $trace->add('Suggestion engines', 'No match found');
            return null;
        } finally {
            ABJ404_Solution_MatchingTimeBudget::clearCurrent();
        }
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_MatchingEngineOrchestrator::class);
}
