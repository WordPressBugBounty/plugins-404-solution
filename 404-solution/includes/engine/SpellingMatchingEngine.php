<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * Matching engine that delegates to SpellChecker::getPermalinkUsingSpelling().
 *
 * Uses Levenshtein distance / N-gram filtering to find the closest matching
 * published page. Expensive, so shouldRun() filters out URL shapes that are
 * unlikely to be useful typo corrections.
 */
class ABJ404_Solution_SpellingMatchingEngine implements ABJ404_Solution_MatchingEngine {

    private const FOREGROUND_BUDGET_SECONDS = 0.25;

    /** @var ABJ404_Solution_SpellChecker */
    private $spellChecker;

    /**
     * @param ABJ404_Solution_SpellChecker $spellChecker
     */
    public function __construct(ABJ404_Solution_SpellChecker $spellChecker) {
        $this->spellChecker = $spellChecker;
    }

    /**
     * The label stored in the redirect row's `engine` column for anything this
     * engine scored. Static because SpellChecker records a rejected match under
     * the same name (see ABJ404_Solution_NearMissRecorder) before this engine
     * ever sees the result, and the two must not drift apart: an automatic
     * redirect and a captured near miss produced by the same code have to read
     * the same in the admin Engine column.
     *
     * @return string
     */
    public static function engineName(): string {
        return __('spell check', '404-solution');
    }

    /** @return string */
    public function getName(): string {
        return self::engineName();
    }

    /** @param ABJ404_Solution_MatchRequest $request */
    public function shouldRun(ABJ404_Solution_MatchRequest $request): bool {
        $urlSlugOnly = $request->getUrlSlugOnly();

        if ($urlSlugOnly === '') {
            return false;
        }

        // Drop only empty segments: a bare array_filter() would also drop a segment that is just "0".
        $segments = array_values(array_filter(explode('/', $urlSlugOnly), static fn(string $segment): bool => $segment !== ''));
        if (count($segments) === 0) {
            return false;
        }

        $lastSegment = (string)end($segments);

        if (strlen($lastSegment) > 80) {
            return false;
        }
        if (substr_count($lastSegment, '-') >= 6) {
            return false;
        }
        if (preg_match('/\d{4,}/', $lastSegment)) {
            return false;
        }
        if (!preg_match('/[a-zA-Z]/', $lastSegment)) {
            return false;
        }

        return true;
    }

    /** @param ABJ404_Solution_MatchRequest $request */
    public function match(ABJ404_Solution_MatchRequest $request): ?ABJ404_Solution_MatchResult {
        $parentBudget = ABJ404_Solution_MatchingTimeBudget::current();
        $spellingBudget = $parentBudget !== null && is_callable(array($parentBudget, 'limitedFromNow'))
            ? $parentBudget->limitedFromNow(self::FOREGROUND_BUDGET_SECONDS) : null;
        if ($spellingBudget !== null) {
            ABJ404_Solution_MatchingTimeBudget::setCurrent($spellingBudget);
        }
        try {
            $permalink = $this->spellChecker->getPermalinkUsingSpelling(
                $request->getUrlSlugOnly(),
                $request->getRequestedURL(),
                $request->getOptions()
            );
        } finally {
            if ($parentBudget !== null) {
                ABJ404_Solution_MatchingTimeBudget::setCurrent($parentBudget);
            }
        }

        // A scan the budget stopped early produced a partial answer: drop it, and say so. A scan that finished is
        // kept however late it finished: the clock is not asked here, only the budget's record of being refused.
        if ($spellingBudget !== null && $spellingBudget->isExhausted()) {
            ABJ404_Solution_ServiceLocator::get('logging')->debugMessage(
                'Spelling engine: the time budget cut the scan short (' . $spellingBudget->describe() . '), discarding its result'
            );
            return null;
        }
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
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_SpellingMatchingEngine::class);
}
