<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Matching engine that delegates to SpellChecker::getPermalinkUsingSlug().
 *
 * Performs an exact slug lookup against published posts/pages.
 * This is a fast DB query, so shouldRun() only skips when the slug is empty.
 */
class ABJ404_Solution_SlugMatchingEngine implements ABJ404_Solution_MatchingEngine {

    /** @var ABJ404_Solution_SpellChecker */
    private $spellChecker;

    /**
     * @param ABJ404_Solution_SpellChecker $spellChecker
     */
    public function __construct(ABJ404_Solution_SpellChecker $spellChecker) {
        $this->spellChecker = $spellChecker;
    }

    /** @return string */
    public function getName(): string {
        return __('exact slug', '404-solution');
    }

    /** @param ABJ404_Solution_MatchRequest $request */
    public function shouldRun(ABJ404_Solution_MatchRequest $request): bool {
        $slug = $request->getUrlSlugOnly();
        return $slug !== '';
    }

    /** @param ABJ404_Solution_MatchRequest $request */
    public function match(ABJ404_Solution_MatchRequest $request): ?ABJ404_Solution_MatchResult {
        $permalink = $this->spellChecker->getPermalinkUsingSlug($request->getUrlSlugOnly());

        if (empty($permalink)) {
            return null;
        }

        $id = isset($permalink['id']) && is_scalar($permalink['id']) ? (string)$permalink['id'] : '';
        $type = isset($permalink['type']) && is_scalar($permalink['type']) ? (string)$permalink['type'] : '';
        $link = isset($permalink['link']) && is_string($permalink['link']) ? $permalink['link'] : '';
        $title = isset($permalink['title']) && is_string($permalink['title']) ? $permalink['title'] : '';
        $score = isset($permalink['score']) && is_scalar($permalink['score']) ? (float)$permalink['score'] : 0.0;

        return new ABJ404_Solution_MatchResult($id, $type, $link, $title, $score, $this->getName());
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SlugMatchingEngine::class);
}
