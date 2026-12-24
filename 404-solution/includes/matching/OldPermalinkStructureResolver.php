<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Resolves a 404 request against previously used WordPress permalink
 * structures without building a full old-URL map.
 *
 * Orchestrates three collaborators: ABJ404_Solution_OldPermalinkCandidateStructureProvider
 * (which structures to try), ABJ404_Solution_PermalinkStructureCompiler
 * (structure -> regex), and ABJ404_Solution_OldPermalinkPostResolver (regex
 * match -> validated post).
 */
class ABJ404_Solution_OldPermalinkStructureResolver {

    /** @var ABJ404_Solution_PermalinkStructureCompiler */
    private $compiler;

    /** @var ABJ404_Solution_OldPermalinkCandidateStructureProvider */
    private $candidateProvider;

    /** @var ABJ404_Solution_OldPermalinkPostResolver */
    private $postResolver;

    /** @var ABJ404_Solution_Logging */
    private $logger;

    /**
     * @param ABJ404_Solution_OldPermalinkStructureStore $structureStore
     * @param ABJ404_Solution_ContentRepositoryInterface $contentRepository
     * @param ABJ404_Solution_Logging $logger
     */
    public function __construct(
        ABJ404_Solution_OldPermalinkStructureStore $structureStore,
        ABJ404_Solution_ContentRepositoryInterface $contentRepository,
        ABJ404_Solution_Logging $logger
    ) {
        $this->compiler = new ABJ404_Solution_PermalinkStructureCompiler();
        $this->candidateProvider = new ABJ404_Solution_OldPermalinkCandidateStructureProvider($structureStore, $this->compiler);
        $this->postResolver = new ABJ404_Solution_OldPermalinkPostResolver($contentRepository, $logger);
        $this->logger = $logger;
    }

    /**
     * @param ABJ404_Solution_MatchRequest $request
     * @return array{id: string, type: string, link: string, title: string, score: float}|null
     */
    public function resolve(ABJ404_Solution_MatchRequest $request): ?array {
        $path = $this->normalizeRequestPath($request->getRequestedURL());
        if ($path === '') {
            return null;
        }

        foreach ($this->candidateProvider->candidatesFor($path) as $candidate) {
            $compiled = $this->compiler->compile($candidate['structure']);
            if ($compiled === null) {
                $this->logger->debugMessage('Old permalink structure skipped: ' . $candidate['structure']);
                continue;
            }

            $matches = array();
            $matched = @preg_match($compiled['regex'], $path, $matches);
            if ($matched !== 1) {
                continue;
            }

            $postId = $this->postResolver->resolve($matches, $candidate, $request->getOptions());
            if ($postId === null) {
                continue;
            }

            $link = function_exists('get_permalink') ? get_permalink($postId) : '';
            if (!is_string($link) || $link === '') {
                return null;
            }

            if ($this->normalizeRequestPath($link) === $path) {
                $this->logger->debugMessage('Old permalink structure matched canonical URL; skipping self redirect.');
                return null;
            }

            return array(
                'id' => (string)$postId,
                'type' => (string)ABJ404_TYPE_POST,
                'link' => $link,
                'title' => function_exists('get_the_title') ? (string)get_the_title($postId) : '',
                'score' => 100.0,
            );
        }

        return null;
    }

    /**
     * @param string $requestedURL
     * @return string
     */
    private function normalizeRequestPath(string $requestedURL): string {
        $path = parse_url($requestedURL, PHP_URL_PATH);
        if (!is_string($path)) {
            $path = $requestedURL;
        }
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }
        $path = '/' . trim($path, '/');
        return $path === '/' ? '/' : $path . '/';
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_OldPermalinkStructureResolver::class);
}
