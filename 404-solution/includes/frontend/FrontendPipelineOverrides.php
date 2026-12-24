<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Collaborators a caller may substitute for the site's own when it builds the front-end pipeline.
 *
 * {@see ABJ404_Solution_FrontendPipelineDependencies} takes the ten collaborators of its released shape
 * positionally and in that order: a request that is running while the plugin updates can still hold the previous
 * release's connector or dependencies class, and each speaks that shape to the other. Every collaborator added
 * after those ten is named here instead, so a caller says which one it substitutes, the type of each slot refuses
 * a swap, and a caller that wants only the second never writes a bare null for the first.
 *
 * An unset collaborator is the site's own: the pipeline resolves it as it always has.
 */
final class ABJ404_Solution_FrontendPipelineOverrides {

    /** @var ABJ404_Solution_RedirectDeadDestinationChecker|null */
    private $deadDestinationChecker = null;

    /** @var ABJ404_Solution_CanonicalPaginationUrlResolver|null */
    private $canonicalUrlResolver = null;

    /** @var ABJ404_Solution_FrontendPipelineTrace|null */
    private $trace = null;

    private function __construct() {
    }

    /** @return self No substitution: every collaborator is the site's own. */
    public static function none(): self {
        return new self();
    }

    /**
     * @param ABJ404_Solution_RedirectDeadDestinationChecker|null $checker The checker the candidate evaluator
     *     asks; null asks the site's own.
     * @return self A copy with that checker.
     */
    public function withDeadDestinationChecker(?ABJ404_Solution_RedirectDeadDestinationChecker $checker): self {
        $copy = clone $this;
        $copy->deadDestinationChecker = $checker;
        return $copy;
    }

    /**
     * @param ABJ404_Solution_CanonicalPaginationUrlResolver|null $resolver The resolver the canonical pagination
     *     redirect asks; null answers for the request the plugin is in.
     * @return self A copy with that resolver.
     */
    public function withCanonicalUrlResolver(?ABJ404_Solution_CanonicalPaginationUrlResolver $resolver): self {
        $copy = clone $this;
        $copy->canonicalUrlResolver = $resolver;
        return $copy;
    }

    /**
     * @param ABJ404_Solution_FrontendPipelineTrace|null $trace The trace the walk records on; null is the plain
     *     trace every visit uses. The forecast passes {@see ABJ404_Solution_ForecastTrace} to read the walk back.
     * @return self A copy with that trace.
     */
    public function withTrace(?ABJ404_Solution_FrontendPipelineTrace $trace): self {
        $copy = clone $this;
        $copy->trace = $trace;
        return $copy;
    }

    /** @return ABJ404_Solution_RedirectDeadDestinationChecker|null */
    public function deadDestinationChecker(): ?ABJ404_Solution_RedirectDeadDestinationChecker {
        return $this->deadDestinationChecker;
    }

    /** @return ABJ404_Solution_CanonicalPaginationUrlResolver|null */
    public function canonicalUrlResolver(): ?ABJ404_Solution_CanonicalPaginationUrlResolver {
        return $this->canonicalUrlResolver;
    }

    /** @return ABJ404_Solution_FrontendPipelineTrace|null */
    public function trace(): ?ABJ404_Solution_FrontendPipelineTrace {
        return $this->trace;
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_FrontendPipelineOverrides::class);
}
